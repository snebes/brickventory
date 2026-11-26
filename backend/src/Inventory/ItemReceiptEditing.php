<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Entity\Inventory\ItemReceipt;
use App\Entity\Inventory\Location;
use App\Entity\Inventory\Product;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class ItemReceiptEditing
{
    public function __construct(private ManagerRegistry $registry, private InventoryStockLedger $ledger)
    {
    }

    public static function token(ItemReceipt $receipt): string
    {
        return hash('sha256', json_encode([$receipt->id, $receipt->details['revision'] ?? 0, PurchaseOrderEditing::token($receipt->purchaseOrder)], JSON_THROW_ON_ERROR));
    }

    public function edit(int $id, array $data): ItemReceipt
    {
        for ($attempt = 1;; ++$attempt) {
            $em = $this->registry->getManager();
            if (!$em->isOpen()) {
                $em = $this->registry->resetManager();
            }
            try {
                return $em->wrapInTransaction(function () use ($em, $id, $data) {
                    $receipt = $em->find(ItemReceipt::class, $id) ?? throw new NotFoundHttpException('Item receipt not found.');
                    $po = $receipt->purchaseOrder;
                    // Keep the lock order consistent with new receipts and PO edits.
                    $em->refresh($po, LockMode::PESSIMISTIC_WRITE);
                    $em->refresh($receipt, LockMode::PESSIMISTIC_WRITE);
                    if (!array_is_list($data['items'])) {
                        throw new UnprocessableEntityHttpException('Receipt items must be a list.');
                    }
                    $quantities = [];
                    foreach ($data['items'] as $item) {
                        if (isset($quantities[$item['id']])) {
                            throw new UnprocessableEntityHttpException('Duplicate receipt line.');
                        }
                        $quantities[$item['id']] = $item['quantity_to_receive'];
                    }
                    ksort($quantities);
                    $hash = hash('sha256', json_encode([$quantities, $data['confirm_over_receipt']], JSON_THROW_ON_ERROR));
                    foreach ($receipt->details['edit_history'] ?? [] as $entry) {
                        if (($entry['request_id'] ?? null) !== $data['request_id']) {
                            continue;
                        }
                        if (!hash_equals($entry['request_hash'], $hash)) {
                            throw new ConflictHttpException('This correction request was already used with different quantities.');
                        }

                        return $receipt;
                    }
                    if (!hash_equals(self::token($receipt), $data['edit_token'])) {
                        throw new ConflictHttpException('The receipt or purchase order changed. Reload before saving your correction.');
                    }
                    $before = $receipt->items;
                    $known = array_fill_keys(array_column($before, 'id'), true);
                    if (array_diff_key($quantities, $known)) {
                        throw new UnprocessableEntityHttpException('Only existing receipt lines can be edited; receive additional items from the purchase order.');
                    }
                    $poItems = $po->items;
                    $indexes = array_flip(array_column($poItems, 'id'));
                    $after = $movements = [];
                    $changed = false;
                    foreach ($before as $line) {
                        $lineId = $line['id'];
                        $oldQuantity = $line['quantity_to_receive'];
                        $newQuantity = $quantities[$lineId] ?? 0;
                        $delta = $newQuantity - $oldQuantity;
                        if (0 !== $delta) {
                            $changed = true;
                            if (!isset($indexes[$lineId])) {
                                throw new ConflictHttpException('The original PO line is unavailable; this receipt cannot be safely corrected.');
                            }
                            $index = $indexes[$lineId];
                            $poLine = $poItems[$index];
                            if ($poLine['received_quantity'] < $oldQuantity) {
                                throw new ConflictHttpException('The PO received quantity is inconsistent with this receipt.');
                            }
                            $received = $poLine['received_quantity'] + $delta;
                            if ($received < 0) {
                                throw new ConflictHttpException('The PO received quantity is inconsistent with this receipt.');
                            }
                            if ($delta > 0 && !empty($poLine['closed'])) {
                                throw new UnprocessableEntityHttpException('Reopen the PO line before increasing its receipt.');
                            }
                            if ($delta > 0 && $received > $poLine['quantity'] && !$data['confirm_over_receipt']) {
                                throw new UnprocessableEntityHttpException('Explicitly confirm the over-receipt before saving these quantities.');
                            }
                            $productId = $line['product_variant_id'] ?? $line['product_id'] ?? $poLine['product_variant_id'] ?? $poLine['product_id'];
                            if ($productId !== ($poLine['product_variant_id'] ?? $poLine['product_id'])) {
                                throw new ConflictHttpException('The receipt item no longer matches its PO line.');
                            }
                            $product = $em->find(Product::class, $productId) ?? throw new ConflictHttpException('The original receipt product is unavailable.');
                            $location = isset($line['receiving_location_id']) ? $em->find(Location::class, $line['receiving_location_id']) : null;
                            if (!$location) {
                                throw new ConflictHttpException('The original receipt location is unavailable; stock cannot be safely reversed.');
                            }
                            $em->lock($product, LockMode::PESSIMISTIC_WRITE);
                            $movement = $this->ledger->move($product, $location, $delta, 'receipt_adjustment', $po->number, 'Correction of '.$receipt->number.' line '.$lineId);
                            $movement->itemReceipt = $receipt;
                            $movement->setReceiptLineKey($lineId);
                            $movements[] = $movement->id;
                            $line['correction_movement_ids'][] = $movement->id;
                            $poItems[$index]['received_quantity'] = $received;
                            // Undoing receipt completion reopens this line, including a previously closed remainder.
                            if ($delta < 0) {
                                unset($poItems[$index]['closed']);
                            }
                        }
                        if ($newQuantity > 0) {
                            $line['quantity_to_receive'] = $newQuantity;
                            $after[] = $line;
                        }
                    }
                    if (!$changed) {
                        return $receipt;
                    }
                    $now = (new \DateTimeImmutable())->format(DATE_ATOM);
                    $receipt->items = $after;
                    $receipt->details['revision'] = ($receipt->details['revision'] ?? 0) + 1;
                    $receipt->details['updated_at'] = $now;
                    $receipt->details['voided'] = !$after;
                    $receipt->details['edit_history'][] = ['created_at' => $now, 'request_id' => $data['request_id'], 'request_hash' => $hash, 'before' => $before, 'after' => $after, 'movement_ids' => $movements, 'over_receipt_confirmed' => $data['confirm_over_receipt']];
                    $po->items = $poItems;
                    $po->status = PurchaseOrderLifecycle::status($poItems);
                    $mirrored = false;
                    foreach ($po->details['receipts'] ?? [] as $index => $entry) {
                        $legacy = 'IR-LEGACY-'.$po->id.'-'.($index + 1) === $receipt->number;
                        if (($entry['receipt_id'] ?? null) !== $receipt->id && !$legacy) {
                            continue;
                        }
                        $po->details['receipts'][$index] = array_replace($entry, ['receipt_id' => $receipt->id, 'receipt_number' => $receipt->number, 'items' => $after, 'updated_at' => $now, 'voided' => !$after]);
                        $mirrored = true;
                        break;
                    }
                    if (!$mirrored) {
                        $po->details['receipts'][] = ['receipt_id' => $receipt->id, 'receipt_number' => $receipt->number, 'items' => $after, 'created_at' => $receipt->createdAt->format(DATE_ATOM), 'updated_at' => $now, 'voided' => !$after];
                    }
                    $po->details['lifecycle_history'][] = ['action' => 'receipt_edited', 'receipt_id' => $receipt->id, 'receipt_number' => $receipt->number, 'created_at' => $now];

                    return $receipt;
                });
            } catch (RetryableException $error) {
                if ($attempt >= 3) {
                    throw $error;
                }
                $this->registry->resetManager();
                usleep(random_int(1000, 10000));
            }
        }
    }
}
