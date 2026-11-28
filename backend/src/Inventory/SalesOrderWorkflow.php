<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Entity\Inventory\Document;
use App\Entity\Inventory\Location;
use App\Entity\Inventory\Product;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class SalesOrderWorkflow
{
    public function __construct(private InventoryStockLedger $ledger, private DocumentTotals $totals, private \App\Doctrine\SalesOrderStorage $storage)
    {
    }

    public static function token(Document $order): string
    {
        return hash('sha256', 'so:'.$order->id.':'.$order->salesOrderVersion());
    }

    public static function status(array $items): string
    {
        $open = array_filter($items, static fn ($l) => empty($l['closed']) && $l['quantity'] > ($l['shipped_quantity'] ?? 0));
        if (!$open) {
            return array_filter($items, static fn ($l) => $l['quantity'] > ($l['shipped_quantity'] ?? 0)) ? 'closed' : 'fulfilled';
        }

        return array_sum(array_column($items, 'shipped_quantity')) > 0 ? 'partially_fulfilled' : 'pending_fulfillment';
    }

    public static function history(Document $order, string $action, array $payload = []): void
    {
        $order->details['sales_history'][] = $payload + ['action' => $action, 'created_at' => (new \DateTimeImmutable())->format(DATE_ATOM)];
    }

    public function edit(Document $order, array $data, callable $normalize, EntityManagerInterface $em): void
    {
        if (!isset($data['edit_token']) || !hash_equals(self::token($order), $data['edit_token'])) {
            throw new ConflictHttpException('This sales order changed. Reload before saving; your input has been kept.');
        }
        if (in_array($order->status, ['closed', 'cancelled'], true)) {
            throw new UnprocessableEntityHttpException('Reopen the order before editing.');
        }
        if (!empty($order->details['shipments'])) {
            foreach (['customer_name', 'customer_address', 'customer_email', 'location_id', 'currency'] as $key) {
                if (array_key_exists($key, $data) && $data[$key] !== ($order->details[$key] ?? '')) {
                    throw new UnprocessableEntityHttpException('Customer details, currency and ship-from bin cannot change after fulfillment records exist.');
                }
            }
        }
        if (!isset($data['items'])) {
            return;
        }
        if (!$data['items'] || !array_is_list($data['items'])) {
            throw new UnprocessableEntityHttpException('At least one order line is required.');
        }
        $old = array_column($order->items, null, 'id');
        $seen = [];
        $after = [];
        $next = max($order->details['next_line_id'] ?? 1, max([0, ...array_keys($old)]) + 1);
        foreach ($data['items'] as $input) {
            if (!is_array($input) || array_diff(array_keys($input), ['id', 'product_id', 'quantity', 'unit_price', 'unit_cost', 'tax', 'discount_type', 'discount_value', 'supplier_sku'])) {
                throw new UnprocessableEntityHttpException('Unexpected sales order line fields.');
            }
            $id = $input['id'] ?? null;
            if (null !== $id && (!is_int($id) || !isset($old[$id]) || isset($seen[$id]))) {
                throw new UnprocessableEntityHttpException('Unknown or duplicate order line.');
            }
            $before = null !== $id ? $old[$id] : null;
            unset($input['id']);
            $locked = $before && (max($before['picked_quantity'] ?? 0, $before['shipped_quantity'] ?? 0) > 0 || !empty($before['closed']));
            if ($locked) {
                foreach ($input as $key => $value) {
                    if (in_array($key, ['quantity', 'unit_price', 'unit_cost'], true) && empty($before['closed'])) {
                        continue;
                    }
                    $stored = 'unit_cost' === $key ? $before['unit_price'] : ($before[$key] ?? null);
                    if (in_array($key, ['unit_price', 'unit_cost', 'tax', 'discount_value'], true)) {
                        $value = $this->totals->money($value);
                        $stored = $this->totals->money($stored ?? '0');
                    }
                    if ($stored !== $value) {
                        throw new UnprocessableEntityHttpException('Allocated or fulfilled lines keep their item; closed lines must be reopened.');
                    }
                }
                $quantity = $input['quantity'] ?? $before['quantity'];
                if (!is_int($quantity) || $quantity < max(1, $before['picked_quantity'] ?? 0, $before['shipped_quantity'] ?? 0) || $quantity > 1000000000) {
                    throw new UnprocessableEntityHttpException('Quantity must cover all picked and shipped units.');
                }
                if (isset($input['unit_price'],$input['unit_cost']) && $this->totals->money($input['unit_price']) !== $this->totals->money($input['unit_cost'])) {
                    throw new UnprocessableEntityHttpException('Provide one consistent rate.');
                }
                $line = array_replace($before, ['quantity' => $quantity, 'unit_price' => $this->totals->money($input['unit_price'] ?? $input['unit_cost'] ?? $before['unit_price'])]);
            } else {
                // Legacy stock credits are restored if their item/quantity is changed; new order edits never post stock.
                $candidate = array_intersect_key($before ?? [], array_flip(['product_id', 'quantity', 'unit_price', 'tax', 'discount_type', 'discount_value', 'supplier_sku']));
                $candidate = array_replace($candidate, $input);
                if (isset($input['unit_cost']) && !isset($input['unit_price'])) {
                    unset($candidate['unit_price']);
                }
                $line = $normalize($candidate);
                if ($before) {
                    $credit = $before['legacy_unshipped_quantity'] ?? 0;
                    $sameIdentity = $line['product_id'] === $before['product_id'];
                    if ($sameIdentity) {
                        $line += array_intersect_key($before, array_flip(['batch', 'serials', 'expires_at']));
                    }
                    $keepCredit = $sameIdentity ? min($credit, max(0, $line['quantity'] - ($before['shipped_quantity'] ?? 0))) : 0;
                    if ($credit > $keepCredit) {
                        $this->restoreLegacy($order, $before, $credit - $keepCredit, $em);
                    }
                    foreach (['shipped_quantity', 'historical_restocked_quantity', 'shipped_serials'] as $field) {
                        if (isset($before[$field])) {
                            $line[$field] = $before[$field];
                        }
                    }
                }
                $line['legacy_unshipped_quantity'] = $before ? ($keepCredit ?? 0) : 0;
            }
            if ($before && $line['product_id'] === $before['product_id']) {
                $line['released_quantity'] = min(
                    $before['released_quantity'] ?? 0,
                    max(0, $line['quantity'] - ($line['picked_quantity'] ?? 0) - ($line['legacy_unshipped_quantity'] ?? 0)),
                );
            }
            $line['id'] = $id ?? $next++;
            if (null !== $id) {
                $seen[$id] = true;
            }$after[] = $line;
        }
        foreach ($old as $id => $line) {
            if (!isset($seen[$id])) {
                if (max($line['picked_quantity'] ?? 0, $line['shipped_quantity'] ?? 0) > 0 || !empty($line['closed'])) {
                    throw new UnprocessableEntityHttpException('Picked, shipped or closed lines cannot be removed.');
                }
                if (($line['legacy_unshipped_quantity'] ?? 0) > 0) {
                    $this->restoreLegacy($order, $line, $line['legacy_unshipped_quantity'], $em);
                }
            }
        }
        $order->items = $after;
        $order->details['next_line_id'] = $next;
        $order->status = self::status($after);
    }

    public function closeOrCancel(Document $order, string $action, array $data, EntityManagerInterface $em): void
    {
        if ('reopen' === $action) {
            if ('closed' !== $order->status) {
                throw new UnprocessableEntityHttpException('Only closed orders can be reopened.');
            }
            foreach ($order->items as &$line) {
                unset($line['closed']);
            }unset($line);
        } else {
            if ('cancelled' === $order->status) {
                return;
            }
            if ('cancel' === $action && array_sum(array_column($order->items, 'shipped_quantity')) > 0) {
                throw new UnprocessableEntityHttpException('Shipped orders cannot be cancelled. Correct the fulfillment first.');
            }
            $ids = isset($data['items']) ? array_column($data['items'], 'id') : array_column($order->items, 'id');
            if (!$ids || count($ids) !== count(array_unique($ids)) || array_diff($ids, array_column($order->items, 'id'))) {
                throw new UnprocessableEntityHttpException('Choose valid unique order lines.');
            }
            foreach ($ids as $id) {
                if (!is_int($id)) {
                    throw new UnprocessableEntityHttpException('Invalid order line key.');
                }
            }
            foreach ($order->items as &$line) {
                if (in_array($line['id'], $ids, true)) {
                    if (($line['picked_quantity'] ?? 0) > ($line['shipped_quantity'] ?? 0)) {
                        throw new UnprocessableEntityHttpException('Void picked or packed fulfillments before closing their lines.');
                    }
                    if (($line['legacy_unshipped_quantity'] ?? 0) > 0) {
                        $this->restoreLegacy($order, $line, $line['legacy_unshipped_quantity'], $em);
                        $line['legacy_unshipped_quantity'] = 0;
                    }
                    $line['closed'] = true;
                }
            }unset($line);
        }
        $order->status = 'cancel' === $action ? 'cancelled' : self::status($order->items);
        self::history($order, $action, ['reason' => $data['reason'] ?? '']);
    }

    private function restoreLegacy(Document $order, array $line, int $quantity, EntityManagerInterface $em): void
    {
        $movement = $this->ledger->move($em->getReference(Product::class, $line['product_id']), $em->getReference(Location::class, $order->details['location_id']), $quantity, 'return', $order->number, 'Release legacy preissued order units');
        $movement->salesOrderLine = $this->storage->line($order, $line['id'], $em);
        self::history($order, 'legacy_stock_released', ['line_id' => $line['id'], 'quantity' => $quantity, 'movement_id' => $movement->id]);
    }
}
