<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Entity\Inventory\Document;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class PurchaseOrderEditing
{
    private const FIELDS = ['product_id', 'quantity', 'unit_price', 'unit_cost', 'tax', 'discount_type', 'discount_value', 'supplier_sku'];

    public static function token(Document $po): string
    {
        if (null !== $po->purchaseOrderVersion()) {
            return hash('sha256', 'po:'.$po->id.':'.$po->purchaseOrderVersion());
        }

        return hash('sha256', json_encode(self::canonical([$po->supplier?->id, $po->vendorNumber, $po->status, $po->items, $po->details]), JSON_THROW_ON_ERROR));
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }

    public static function edit(Document $po, array $data, callable $normalize): void
    {
        if (!isset($data['edit_token']) || !hash_equals(self::token($po), $data['edit_token'])) {
            throw new ConflictHttpException('This purchase order changed. Reload the latest version before saving; your unsaved edits have been kept.');
        }
        if (!in_array($po->status, ['pending_receipt', 'partially_received', 'received'], true)) {
            throw new UnprocessableEntityHttpException('Only open purchase orders can be edited.');
        }
        $received = array_sum(array_column($po->items, 'received_quantity')) > 0 || !empty($po->details['receipts']);
        $money = new DocumentTotals();
        if ($received) {
            if (isset($data['supplier_id']) && $data['supplier_id'] !== $po->supplier?->id) {
                throw new UnprocessableEntityHttpException('Vendor cannot change after receiving.');
            }
            if (isset($data['currency']) && $data['currency'] !== ($po->details['currency'] ?? '')) {
                throw new UnprocessableEntityHttpException('Currency cannot change after receiving.');
            }
            foreach (['tax', 'shipping'] as $key) {
                if (isset($data[$key]) && $money->money($data[$key]) !== $money->money($po->details[$key] ?? '0')) {
                    throw new UnprocessableEntityHttpException('Tax and shipping cannot change after receiving.');
                }
            }
        }
        if (!isset($data['items'])) {
            return;
        }
        if (!$data['items'] || !array_is_list($data['items'])) {
            throw new UnprocessableEntityHttpException('Provide at least one purchase-order line.');
        }
        $old = array_column(ProductIdentity::flatten($po->items), null, 'id');
        $seen = [];
        $items = [];
        $next = max($po->details['next_line_id'] ?? 1, max(array_keys($old)) + 1);
        foreach ($data['items'] as $input) {
            if (!is_array($input) || array_diff(array_keys($input), ['id', ...self::FIELDS])) {
                throw new UnprocessableEntityHttpException('Unexpected purchase-order line fields.');
            }
            $id = $input['id'] ?? null;
            if (null !== $id && (!is_int($id) || !isset($old[$id]) || isset($seen[$id]))) {
                throw new UnprocessableEntityHttpException('Unknown or duplicate purchase-order line ID.');
            }
            if (array_key_exists('id', $input) && null === $id) {
                throw new UnprocessableEntityHttpException('Invalid purchase-order line ID.');
            }
            unset($input['id']);
            $before = null !== $id ? $old[$id] : null;
            if ($before && ($before['received_quantity'] > 0 || !empty($before['closed']))) {
                foreach ($input as $key => $value) {
                    if ('quantity' === $key || (empty($before['closed']) && in_array($key, ['unit_price', 'unit_cost'], true))) {
                        continue;
                    }
                    $stored = 'unit_cost' === $key ? $before['unit_price'] : ($before[$key] ?? null);
                    if (in_array($key, ['unit_price', 'unit_cost', 'tax', 'discount_value'], true)) {
                        $value = $money->money($value);
                    }
                    if ($value !== $stored) {
                        throw new UnprocessableEntityHttpException('Received line identity cannot change; closed lines must be reopened first.');
                    }
                }
                $quantity = $input['quantity'] ?? $before['quantity'];
                if (!is_int($quantity) || $quantity < max(1, $before['received_quantity']) || $quantity > 1000000000) {
                    throw new UnprocessableEntityHttpException('Ordered quantity must cover all received units.');
                }
                if (!empty($before['closed']) && $quantity !== $before['quantity']) {
                    throw new UnprocessableEntityHttpException('Closed lines cannot be changed. Reopen the purchase order first.');
                }
                if (isset($input['unit_price'], $input['unit_cost']) && $money->money($input['unit_price']) !== $money->money($input['unit_cost'])) {
                    throw new UnprocessableEntityHttpException('Provide a single consistent rate.');
                }
                $rate = $money->money($input['unit_price'] ?? $input['unit_cost'] ?? $before['unit_price']);
                $line = array_replace($before, ['quantity' => $quantity, 'unit_price' => $rate]);
            } else {
                $candidate = array_replace(array_intersect_key($before ?? [], array_flip(self::FIELDS)), $input);
                if (isset($input['unit_cost']) && !isset($input['unit_price'])) {
                    unset($candidate['unit_price']);
                }
                $line = $normalize($candidate);
                if ($before && $line['product_id'] === $before['product_id']) {
                    $line += array_intersect_key($before, array_flip(['batch', 'serials', 'expires_at']));
                }
            }
            $line['id'] = $id ?? $next++;
            if (null !== $id) {
                $seen[$id] = true;
            }
            $items[] = $line;
        }
        foreach ($old as $id => $line) {
            if (!isset($seen[$id]) && ($line['received_quantity'] > 0 || !empty($line['closed']))) {
                throw new UnprocessableEntityHttpException('Received or closed lines cannot be removed.');
            }
        }
        $po->items = $items;
        $po->details['next_line_id'] = $next;
        $po->status = PurchaseOrderLifecycle::status($items);
    }
}
