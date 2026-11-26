<?php

declare(strict_types=1);

namespace App\Doctrine;

use App\Entity\Inventory\Document;
use App\Entity\Inventory\ItemReceipt;
use App\Entity\Inventory\ItemReceiptLine;
use App\Entity\Inventory\ItemReceiptRevision;
use App\Entity\Inventory\Location;
use App\Entity\Inventory\Movement;
use App\Entity\Inventory\Product;
use App\Entity\Inventory\PurchaseOrder;
use App\Entity\Inventory\PurchaseOrderEvent;
use App\Entity\Inventory\PurchaseOrderLine;
use App\Entity\Inventory\Warehouse;
use App\Inventory\DecimalAmount;
use App\Inventory\DocumentTotals;
use Brick\Math\BigDecimal;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Query;

/** Adapts the existing document API to relational PO storage. No stock is posted here. */
#[AsDoctrineListener(event: Events::postLoad)]
#[AsDoctrineListener(event: Events::preFlush)]
#[AsDoctrineListener(event: Events::onClear)]
final class PurchaseOrderStorage
{
    private \WeakMap $states;
    private \WeakMap $headers;
    private \WeakMap $lineMaps;
    private \WeakMap $receiptMaps;

    public function __construct(private DocumentTotals $totals)
    {
        $this->states = new \WeakMap();
        $this->headers = new \WeakMap();
        $this->lineMaps = new \WeakMap();
        $this->receiptMaps = new \WeakMap();
    }

    public function onClear(): void
    {
        // Cached entities reference their document owners; release them for long-running workers.
        $this->states = new \WeakMap();
        $this->headers = new \WeakMap();
        $this->lineMaps = new \WeakMap();
        $this->receiptMaps = new \WeakMap();
    }

    public function postLoad(PostLoadEventArgs $args): void
    {
        $record = $args->getObject();
        $em = $args->getObjectManager();
        if ($record instanceof Document) {
            if ('orders' === $record->kind) {
                return;
            }
            $record->loadLegacyState();
            if ('purchase-orders' === $record->kind) {
                $header = $this->header($record, $em, true);
                if ($header) {
                    $this->loadPurchaseOrder($record, $header, $em);
                }
            }
        } elseif ($record instanceof ItemReceipt) {
            $record->purchaseOrder = $record->purchaseOrderRecord->document;
            $record->loadLegacyState();
            if (0 === $record->storageVersion) {
                $this->states[$record] = $this->fingerprint($record);

                return;
            }
            $record->items = [];
            foreach ($this->rows($em, ItemReceiptLine::class, ['receipt' => $record], true) as $line) {
                if ($line->quantity > 0 && !$line->removedAt) {
                    $record->items[] = $this->receiptSnapshot($line);
                }
            }
            $record->details = $record->snapshotDetails;
            if ($record->warehouse) {
                $record->details['warehouse_id'] = $record->warehouse->id;
            }
            if (null !== $record->currencyCode) {
                $record->details['currency'] = $record->currencyCode;
            }
            if ($record->version) {
                $record->details['revision'] = $record->version;
            }
            if ($record->updatedAt) {
                $record->details['updated_at'] = $record->updatedAt->format(DATE_ATOM);
            }
            if ('voided' === $record->postingStatus) {
                $record->details['voided'] = true;
            }
            $history = $this->rows($em, ItemReceiptRevision::class, ['receipt' => $record], true);
            if ($history) {
                $record->details['edit_history'] = array_map(static fn ($revision) => $revision->payload, $history);
            }
        } else {
            return;
        }
        $this->states[$record] = $this->fingerprint($record);
    }

    private function rows(EntityManagerInterface $em, string $class, array $criteria, bool $refresh = false): array
    {
        $qb = $em->getRepository($class)->createQueryBuilder('r');
        foreach ($criteria as $key => $value) {
            $qb->andWhere('r.'.$key.' = :'.$key)->setParameter($key, $value);
        }
        $query = $qb->orderBy('r.id', 'ASC')->getQuery();
        if ($refresh) {
            $query->setHint(Query::HINT_REFRESH, true);
        }
        if ($em->getConnection()->isTransactionActive()) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        return $query->getResult();
    }

    private function header(Document $po, EntityManagerInterface $em, bool $refresh = false): ?PurchaseOrder
    {
        if (!$refresh && isset($this->headers[$po])) {
            return $this->headers[$po];
        }
        if (!$po->id) {
            return null;
        }
        $query = $em->createQuery('SELECT h FROM App\Entity\Inventory\PurchaseOrder h WHERE h.document = :document')->setParameter('document', $po);
        if ($refresh) {
            $query->setHint(Query::HINT_REFRESH, true);
        }
        if ($em->getConnection()->isTransactionActive()) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }
        $header = $query->getOneOrNullResult();
        if ($header) {
            $this->headers[$po] = $header;
        }

        return $header;
    }

    private function loadPurchaseOrder(Document $po, PurchaseOrder $header, EntityManagerInterface $em): void
    {
        $po->supplier = $header->vendor;
        $po->vendorNumber = $header->vendorNumber;
        $po->vendorNumberKey = $header->vendorNumberKey;
        $po->setPurchaseOrderVersion($header->version);
        $details = $header->extraDetails;
        $keys = $details['_fields'] ?? [];
        unset($details['_fields']);
        $values = ['warehouse_id' => $header->warehouse?->id, 'receiving_bin_id' => $header->receivingBin?->id, 'order_date' => $header->orderDate?->format('Y-m-d'), 'expected_date' => $header->expectedReceiptDate?->format('Y-m-d'), 'currency' => $header->currencyCode, 'payment_terms' => $header->paymentTerms, 'notes' => $header->memo, 'tax' => $this->money($header->taxAmount), 'shipping' => $this->money($header->shippingAmount), 'discount_type' => $header->discountType, 'discount_value' => $this->money($header->discountValue), 'next_line_id' => $header->nextLineKey];
        foreach ($keys as $key) {
            if (array_key_exists($key, $values)) {
                $details[$key] = $values[$key];
            }
        }
        $po->items = [];
        $lines = $this->rows($em, PurchaseOrderLine::class, ['purchaseOrder' => $header], true);
        usort($lines, static fn ($a, $b) => [$a->position, $a->id] <=> [$b->position, $b->id]);
        foreach ($lines as $line) {
            if ($line->removedAt) {
                continue;
            }
            $item = $line->trackingDetails + ['id' => $line->lineKey, 'product_id' => $line->product->id, 'quantity' => $line->quantity, 'received_quantity' => $line->receivedQuantity, 'unit_price' => $this->money($line->rate), 'tax' => $this->money($line->taxAmount), 'discount_type' => $line->discountType, 'discount_value' => $this->money($line->discountValue), 'supplier_sku' => $line->vendorSkuSnapshot, 'sku' => $line->skuSnapshot, 'name' => $line->nameSnapshot];
            if ($line->isClosed) {
                $item['closed'] = true;
            }
            $po->items[] = $item;
        }
        $this->lineMaps[$po] = array_column($lines, null, 'lineKey');
        foreach ($this->rows($em, PurchaseOrderEvent::class, ['purchaseOrder' => $header], true) as $event) {
            $details[$event->category][] = $event->payload;
        }
        // Compatibility only: the canonical rows live in inv_item_receipt_line.
        $db = $em->getConnection();
        $suffix = $db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform && $db->isTransactionActive() ? ' FOR UPDATE' : '';
        $receipts = $db->fetchAllAssociative('SELECT * FROM inv_item_receipt WHERE purchase_order_id = ? ORDER BY id'.$suffix, [$po->id]);
        if ($receipts) {
            $all = $db->fetchAllAssociative('SELECT l.*, p.line_key FROM inv_item_receipt_line l JOIN inv_purchase_order_line p ON p.id = l.purchase_order_line_id WHERE l.purchase_order_id = ? ORDER BY l.receipt_id, l.position, l.id'.$suffix, [$po->id]);
            $grouped = [];
            foreach ($all as $row) {
                if ($row['quantity'] <= 0 || $row['removed_at']) {
                    continue;
                }
                $snapshot = json_decode($row['snapshot'], true, flags: JSON_THROW_ON_ERROR);
                $order = $snapshot['_field_order'] ?? [];
                unset($snapshot['_field_order']);
                $grouped[$row['receipt_id']][] = array_replace(array_fill_keys($order, null), $snapshot + ['id' => (int) $row['line_key'], 'quantity_to_receive' => (int) $row['quantity'], 'product_id' => (int) $row['product_id'], 'receiving_location_id' => (int) $row['receiving_location_id'], 'unit_cost' => null === $row['unit_cost'] ? null : $this->money($row['unit_cost'])]);
            }
            foreach ($receipts as $receipt) {
                $details['receipts'][] = ['items' => $grouped[$receipt['id']] ?? [], 'created_at' => (new \DateTimeImmutable($receipt['created_at']))->format(DATE_ATOM), 'receipt_id' => (int) $receipt['id'], 'receipt_number' => $receipt['number'], 'received_date' => $receipt['received_date'], 'reference' => $receipt['reference'], 'notes' => $receipt['notes']] + ('voided' === $receipt['posting_status'] ? ['voided' => true] : []);
            }
        }
        $po->details = $details;
    }

    public function preFlush(PreFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $records = [];
        foreach ($em->getUnitOfWork()->getIdentityMap() as $entities) {
            foreach ($entities as $entity) {
                $records[spl_object_id($entity)] = $entity;
            }
        }
        foreach ($em->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            $records[spl_object_id($entity)] = $entity;
        }
        foreach ($records as $record) {
            if ($record instanceof Document && !$em->getUnitOfWork()->isScheduledForDelete($record)) {
                if ('purchase-orders' === $record->kind) {
                    if (($this->states[$record] ?? null) !== $this->fingerprint($record)) {
                        $this->savePurchaseOrder($record, $em);
                    }
                } elseif ('orders' !== $record->kind) {
                    $record->saveLegacyState();
                }
            }
        }
        foreach ($records as $record) {
            if ($record instanceof ItemReceipt && ($this->states[$record] ?? null) !== $this->fingerprint($record)) {
                $this->saveReceipt($record, $em);
            }
        }
        foreach ($records as $record) {
            if ($record instanceof Movement && $record->itemReceipt && !$record->itemReceiptLine) {
                $map = $this->receiptMaps[$record->itemReceipt] ?? [];
                if (isset($map[$record->getReceiptLineKey()])) {
                    $record->itemReceiptLine = $map[$record->getReceiptLineKey()];
                    continue;
                }
                foreach ($map as $line) {
                    $ids = [...($line->snapshot['correction_movement_ids'] ?? []), $line->snapshot['movement_id'] ?? null];
                    if ($record->id && in_array($record->id, $ids, true)) {
                        $record->itemReceiptLine = $line;
                        break;
                    }
                }
            }
        }
    }

    public function savePurchaseOrder(Document $po, EntityManagerInterface $em): void
    {
        if (!$po->supplier || !$po->vendorNumber) {
            throw new \RuntimeException('A normalized purchase order requires its vendor and Vendor #.');
        }
        $header = $this->header($po, $em);
        $new = !$header;
        if (!$header) {
            $header = new PurchaseOrder();
            $header->document = $po;
            $this->headers[$po] = $header;
            $em->persist($header);
        }
        $header->vendor = $po->supplier;
        $header->vendorNumber = $po->vendorNumber;
        $header->vendorNumberKey = $po->vendorNumberKey;
        $header->warehouse = !empty($po->details['warehouse_id']) ? $em->getReference(Warehouse::class, $po->details['warehouse_id']) : (!empty($po->details['location_id']) ? $em->find(Location::class, $po->details['location_id'])?->warehouse : null);
        $header->receivingBin = isset($po->details['receiving_bin_id']) ? $em->getReference(Location::class, $po->details['receiving_bin_id']) : null;
        $header->orderDate = !empty($po->details['order_date']) ? new \DateTimeImmutable($po->details['order_date']) : $po->createdAt->setTime(0, 0);
        $header->expectedReceiptDate = !empty($po->details['expected_date']) ? new \DateTimeImmutable($po->details['expected_date']) : null;
        $header->currencyCode = $po->details['currency'] ?? null;
        $header->paymentTerms = $po->details['payment_terms'] ?? '';
        $header->memo = $po->details['notes'] ?? '';
        $header->taxAmount = $po->details['tax'] ?? '0';
        $header->shippingAmount = $po->details['shipping'] ?? '0';
        $header->discountType = $po->details['discount_type'] ?? 'fixed';
        $header->discountValue = $po->details['discount_value'] ?? '0';
        $total = $this->totals->calculate($po->items, $po->details);
        foreach (['subtotal' => 'subtotal', 'discountTotal' => 'discount', 'taxTotal' => 'tax', 'total' => 'total'] as $prop => $key) {
            $header->$prop = $total[$key];
        }
        $core = ['warehouse_id', 'receiving_bin_id', 'order_date', 'expected_date', 'currency', 'payment_terms', 'notes', 'tax', 'shipping', 'discount_type', 'discount_value', 'next_line_id'];
        $header->extraDetails = array_diff_key($po->details, array_flip([...$core, 'receipts', 'lifecycle_history', 'email_history', 'system_history', 'receipt_history', 'location_history']));
        $header->extraDetails['_fields'] = array_values(array_intersect(array_keys($po->details), $core));
        $header->nextLineKey = max($po->details['next_line_id'] ?? 1, max([0, ...array_column($po->items, 'id')]) + 1);
        if (!$new) {
            ++$header->version;
        }
        $header->updatedAt = new \DateTimeImmutable();
        $po->setPurchaseOrderVersion($header->version);
        $existing = $this->lineMaps[$po] ?? ($new ? [] : array_column($this->rows($em, PurchaseOrderLine::class, ['purchaseOrder' => $header]), null, 'lineKey'));
        $seen = [];
        $changes = [];
        foreach ($po->items as $position => $item) {
            $key = $item['id'];
            $seen[$key] = true;
            $line = $existing[$key] ?? new PurchaseOrderLine();
            if (isset($existing[$key]) && ($line->quantity !== $item['quantity'] || $this->money($line->rate) !== $this->money($item['unit_price']))) {
                $changes[] = ['line_id' => $key, 'before' => ['quantity' => $line->quantity, 'rate' => $this->money($line->rate)], 'after' => ['quantity' => $item['quantity'], 'rate' => $this->money($item['unit_price'])]];
            }
            $line->purchaseOrder = $header;
            $line->lineKey = $key;
            $line->position = $position;
            $productId = $item['product_variant_id'] ?? $item['product_id'];
            $identityChanged = !isset($existing[$key]) || $line->product->id !== $productId;
            $line->product = $em->getReference(Product::class, $productId);
            $line->quantity = $item['quantity'];
            $line->receivedQuantity = $item['received_quantity'] ?? 0;
            $line->rate = $item['unit_price'];
            $line->taxAmount = $item['tax'] ?? '0';
            $line->discountType = $item['discount_type'] ?? 'fixed';
            $line->discountValue = $item['discount_value'] ?? '0';
            $line->amount = DecimalAmount::value(BigDecimal::of($line->rate)->multipliedBy($line->quantity));
            $line->vendorSkuSnapshot = $item['supplier_sku'] ?? '';
            if ($identityChanged) {
                $line->skuSnapshot = $line->product->sku;
                $line->nameSnapshot = $line->product->name;
            }
            $line->description = $item['description'] ?? $line->description;
            $line->isClosed = !empty($item['closed']);
            $line->removedAt = null;
            $line->expectedReceiptDate = !empty($item['expected_receipt_date']) ? new \DateTimeImmutable($item['expected_receipt_date']) : null;
            $line->trackingDetails = array_diff_key($item, array_flip(['id', 'product_id', 'product_variant_id', 'quantity', 'received_quantity', 'unit_price', 'tax', 'discount_type', 'discount_value', 'supplier_sku', 'closed', 'sku', 'name']));
            $po->items[$position]['sku'] = $line->skuSnapshot;
            $po->items[$position]['name'] = $line->nameSnapshot;
            $em->persist($line);
            $existing[$key] = $line;
        }
        foreach ($existing as $key => $line) {
            if (!isset($seen[$key]) && !$line->removedAt) {
                $line->removedAt = new \DateTimeImmutable();
            }
        }
        $this->lineMaps[$po] = $existing;
        if ($new || $changes) {
            $event = new PurchaseOrderEvent();
            $event->purchaseOrder = $header;
            $event->category = 'system_history';
            $event->sequence = $header->version;
            $event->eventType = $new ? 'created' : 'items_edited';
            $event->createdAt = $header->updatedAt;
            $event->payload = ['action' => $event->eventType, 'created_at' => $event->createdAt->format(DATE_ATOM), 'changes' => $changes];
            $em->persist($event);
        }
        foreach (['lifecycle_history', 'email_history', 'location_history'] as $category) {
            $events = $new ? [] : $this->rows($em, PurchaseOrderEvent::class, ['purchaseOrder' => $header, 'category' => $category]);
            $bySequence = array_column($events, null, 'sequence');
            foreach ($po->details[$category] ?? [] as $index => $payload) {
                if (isset($bySequence[$index])) {
                    continue;
                }
                $event = new PurchaseOrderEvent();
                $event->purchaseOrder = $header;
                $event->category = $category;
                $event->sequence = $index;
                $event->receipt = isset($payload['receipt_id']) ? $em->getReference(ItemReceipt::class, $payload['receipt_id']) : null;
                $event->eventType = $payload['action'] ?? 'email';
                $event->createdAt = isset($payload['created_at']) ? new \DateTimeImmutable($payload['created_at']) : null;
                $event->payload = $payload;
                $em->persist($event);
            }
        }
        $receiptEvents = $new ? [] : $this->rows($em, PurchaseOrderEvent::class, ['purchaseOrder' => $header, 'category' => 'receipt_history']);
        $knownReceipts = array_column($receiptEvents, null, 'sequence');
        foreach ($po->details['receipts'] ?? [] as $entry) {
            $receiptId = $entry['receipt_id'] ?? null;
            if (!$receiptId || isset($knownReceipts[$receiptId])) {
                continue;
            }
            $event = new PurchaseOrderEvent();
            $event->purchaseOrder = $header;
            $event->receipt = $em->getReference(ItemReceipt::class, $receiptId);
            $event->category = 'receipt_history';
            $event->sequence = $receiptId;
            $event->eventType = 'receipt_created';
            $event->createdAt = isset($entry['created_at']) ? new \DateTimeImmutable($entry['created_at']) : null;
            $event->payload = ['action' => 'receipt_created', 'receipt_id' => $receiptId, 'receipt_number' => $entry['receipt_number'] ?? null, 'created_at' => $entry['created_at'] ?? null];
            $em->persist($event);
        }
        $this->states[$po] = $this->fingerprint($po);
    }

    public function saveReceipt(ItemReceipt $receipt, EntityManagerInterface $em): void
    {
        $po = $receipt->purchaseOrder;
        $header = $this->header($po, $em);
        if (!$header) {
            $this->savePurchaseOrder($po, $em);
            $header = $this->headers[$po];
        }
        $receipt->purchaseOrderRecord = $header;
        $receipt->storageVersion = 1;
        $receipt->warehouse = !empty($receipt->details['warehouse_id']) ? $em->getReference(Warehouse::class, $receipt->details['warehouse_id']) : null;
        $receipt->currencyCode = $receipt->details['currency'] ?? null;
        $receipt->postingStatus = !empty($receipt->details['voided']) ? 'voided' : 'posted';
        $receipt->version = $receipt->details['revision'] ?? 0;
        $receipt->updatedAt = isset($receipt->details['updated_at']) ? new \DateTimeImmutable($receipt->details['updated_at']) : null;
        $receipt->snapshotDetails = array_diff_key($receipt->details, array_flip(['warehouse_id', 'currency', 'voided', 'revision', 'updated_at', 'edit_history']));
        $lines = $this->receiptMaps[$receipt] ?? ($receipt->id ? $this->rows($em, ItemReceiptLine::class, ['receipt' => $receipt]) : []);
        $bySource = [];
        foreach ($lines as $line) {
            $bySource[$line->purchaseOrderLine->lineKey] = $line;
        }
        $poLines = $this->lineMaps[$po] ?? array_column($this->rows($em, PurchaseOrderLine::class, ['purchaseOrder' => $header]), null, 'lineKey');
        $seen = [];
        $next = max([0, ...array_map(static fn ($l) => $l->receiptLineKey, $lines)]) + 1;
        foreach ($receipt->items as $position => $item) {
            $key = $item['id'];
            $seen[$key] = true;
            if (!isset($poLines[$key])) {
                throw new \RuntimeException('Receipt references an unavailable PO line '.$key.'. Reconcile before migration.');
            }
            $line = $bySource[$key] ?? new ItemReceiptLine();
            if (!isset($bySource[$key])) {
                $line->receiptLineKey = $next++;
            }
            $line->receipt = $receipt;
            $line->purchaseOrder = $header;
            $line->purchaseOrderLine = $poLines[$key];
            $line->product = $em->getReference(Product::class, $item['product_id'] ?? $poLines[$key]->product->id);
            $line->receivingLocation = $em->getReference(Location::class, $item['receiving_location_id']);
            $line->position = $position;
            $line->quantity = $item['quantity_to_receive'];
            $line->unitCost = $item['unit_cost'] ?? null;
            $line->removedAt = null;
            $line->snapshot = array_diff_key($item, array_flip(['id', 'quantity_to_receive', 'product_id', 'receiving_location_id', 'unit_cost']));
            $line->snapshot['_field_order'] = array_keys($item);
            $em->persist($line);
            $bySource[$key] = $line;
        }
        foreach ($bySource as $key => $line) {
            if (!isset($seen[$key])) {
                $line->quantity = 0;
                $line->removedAt ??= new \DateTimeImmutable();
            }
        }
        $this->receiptMaps[$receipt] = $bySource;
        $revisions = $receipt->id ? $this->rows($em, ItemReceiptRevision::class, ['receipt' => $receipt]) : [];
        $known = array_column($revisions, null, 'revision');
        foreach ($receipt->details['edit_history'] ?? [] as $index => $payload) {
            if (isset($known[$index + 1])) {
                continue;
            }
            $revision = new ItemReceiptRevision();
            $revision->receipt = $receipt;
            $revision->revision = $index + 1;
            $revision->createdAt = isset($payload['created_at']) ? new \DateTimeImmutable($payload['created_at']) : null;
            $revision->requestId = $payload['request_id'] ?? null;
            $revision->requestHash = $payload['request_hash'] ?? null;
            $revision->payload = $payload;
            $em->persist($revision);
        }
        $this->states[$receipt] = $this->fingerprint($receipt);
    }

    public function removeUnpostedPurchaseOrder(Document $po, EntityManagerInterface $em): void
    {
        $header = $this->header($po, $em);
        if (!$header) {
            return;
        }
        foreach ([PurchaseOrderLine::class, PurchaseOrderEvent::class] as $class) {
            foreach ($this->rows($em, $class, ['purchaseOrder' => $header]) as $row) {
                $em->remove($row);
            }
        }
        $em->remove($header);
    }

    private function receiptSnapshot(ItemReceiptLine $line): array
    {
        $snapshot = $line->snapshot;
        $order = $snapshot['_field_order'] ?? [];
        unset($snapshot['_field_order']);

        return array_replace(array_fill_keys($order, null), $snapshot + ['id' => $line->purchaseOrderLine->lineKey, 'quantity_to_receive' => $line->quantity, 'product_id' => $line->product->id, 'receiving_location_id' => $line->receivingLocation->id, 'unit_cost' => null === $line->unitCost ? null : $this->money($line->unitCost)]);
    }

    private function money(string|int|float $value): string
    {
        return DecimalAmount::value(BigDecimal::of((string) $value));
    }

    private function fingerprint(Document|ItemReceipt $record): string
    {
        return hash('sha256', serialize([$record->items, $record->details, $record instanceof Document ? [$record->status, $record->supplier?->id, $record->vendorNumber] : [$record->number, $record->reference, $record->notes, $record->receivedDate]]));
    }
}
