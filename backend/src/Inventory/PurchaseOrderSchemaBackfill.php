<?php

declare(strict_types=1);

namespace App\Inventory;

use Doctrine\DBAL\Connection;

/** Frozen legacy-data adapter for the normalized purchase-order migration. Never posts stock. */
final readonly class PurchaseOrderSchemaBackfill
{
    public function __construct(private Connection $db, private DocumentTotals $totals)
    {
    }

    public function inspect(): array
    {
        $issues = [];
        $count = 0;
        foreach ($this->documents() as $po) {
            ++$count;
            try {
                $this->source($po);
            } catch (\Throwable $error) {
                $issues[] = ['purchase_order_id' => (int) $po['id'], 'error' => $error->getMessage()];
            }
        }

        return ['purchase_orders' => $count, 'issues' => $issues];
    }

    private function documents(): \Generator
    {
        $after = 0;
        $manager = $this->db->createSchemaManager();
        $expanded = $manager->tablesExist(['inv_purchase_order']) && isset($manager->listTableColumns('inv_item_receipt')['storage_version']);
        do {
            $rows = $this->db->fetchAllAssociative("SELECT d.* FROM inv_document d WHERE d.kind = 'purchase-orders' AND d.id > ?".($expanded ? ' AND (NOT EXISTS (SELECT 1 FROM inv_purchase_order p WHERE p.document_id = d.id) OR EXISTS (SELECT 1 FROM inv_item_receipt r WHERE r.purchase_order_id = d.id AND r.storage_version = 0))' : '').' ORDER BY d.id LIMIT 100', [$after]);
            foreach ($rows as $po) {
                $after = (int) $po['id'];
                yield $po;
            }
        } while (100 === count($rows));
    }

    private function source(array $po): array
    {
        $details = $this->json($po['details']);
        $items = $this->json($po['items']);
        if (!array_is_list($items)) {
            throw new \RuntimeException('PO lines are not a list.');
        }
        if (!$po['supplier_id'] || !$this->db->fetchOne('SELECT id FROM inv_supplier WHERE id = ?', [$po['supplier_id']])) {
            throw new \RuntimeException('Vendor is missing.');
        }
        PurchaseOrderVendorNumber::normalize($po['vendor_number']);
        foreach (['order_date', 'expected_date'] as $key) {
            if (!empty($details[$key])) {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $details[$key]);
                if (!$date || $date->format('Y-m-d') !== $details[$key]) {
                    throw new \RuntimeException('Invalid '.$key.'.');
                }
            }
        }
        if (!empty($details['warehouse_id']) && !$this->db->fetchOne('SELECT id FROM inv_warehouse WHERE id = ?', [$details['warehouse_id']])) {
            throw new \RuntimeException('Warehouse is missing.');
        }
        if (isset($details['currency']) && !preg_match('/^[A-Z]{3}$/D', $details['currency'])) {
            throw new \RuntimeException('Currency needs reconciliation.');
        }
        $lines = [];
        foreach ($items as $item) {
            if (!isset($item['id']) || !is_int($item['id']) || $item['id'] < 1 || isset($lines[$item['id']])) {
                throw new \RuntimeException('Invalid or duplicate PO line key.');
            }
            if (!is_int($item['quantity']) || $item['quantity'] < 1 || !is_int($item['received_quantity']) || $item['received_quantity'] < 0) {
                throw new \RuntimeException('Invalid PO quantity.');
            }
            $lines[$item['id']] = $item;
        }
        $receipts = $this->db->fetchAllAssociative('SELECT * FROM inv_item_receipt WHERE purchase_order_id = ? ORDER BY id', [$po['id']]);
        $received = [];
        foreach ($receipts as &$receipt) {
            $receipt['current'] = $this->json($receipt['items']);
            $receipt['metadata'] = $this->json($receipt['details']);
            $all = $receipt['current'];
            foreach ($receipt['metadata']['edit_history'] ?? [] as $revision) {
                $all = [...$all, ...($revision['before'] ?? []), ...($revision['after'] ?? [])];
            }
            $receipt['historical'] = [];
            foreach ($all as $item) {
                if (!isset($item['id']) || !is_int($item['id']) || $item['id'] < 1) {
                    throw new \RuntimeException('Invalid receipt source line key.');
                }
                $key = $item['id'];
                $receipt['historical'][$key] ??= $item;
                if (!isset($lines[$key])) {
                    if (!isset($item['product_id'], $item['ordered_quantity'], $item['unit_cost'])) {
                        throw new \RuntimeException('Removed PO line '.$key.' cannot be reconstructed from its receipt audit snapshots.');
                    }
                    $lines[$key] = ['id' => $key, 'product_id' => $item['product_id'], 'quantity' => $item['ordered_quantity'], 'received_quantity' => 0, 'unit_price' => $item['unit_cost'], '_removed' => true];
                }
                $product = $item['product_variant_id'] ?? $item['product_id'] ?? $lines[$key]['product_variant_id'] ?? $lines[$key]['product_id'];
                if ($product !== ($lines[$key]['product_variant_id'] ?? $lines[$key]['product_id'])) {
                    throw new \RuntimeException('Receipt product disagrees with its PO line.');
                }
                if (empty($item['receiving_location_id']) || !$this->db->fetchOne('SELECT id FROM inv_location WHERE id = ?', [$item['receiving_location_id']])) {
                    throw new \RuntimeException('Original receipt location is unavailable.');
                }
                if (null !== ($item['unit_cost'] ?? null)) {
                    DecimalAmount::input($item['unit_cost']);
                }
            }
            $seen = [];
            foreach ($receipt['current'] as $item) {
                if (isset($seen[$item['id']]) || !is_int($item['quantity_to_receive']) || $item['quantity_to_receive'] < 1) {
                    throw new \RuntimeException('Invalid or duplicate receipt line quantity.');
                }
                $seen[$item['id']] = true;
                $received[$item['id']] = ($received[$item['id']] ?? 0) + $item['quantity_to_receive'];
            }
        }
        unset($receipt);
        $products = [];
        $ids = array_unique(array_map(static fn ($line) => $line['product_variant_id'] ?? $line['product_id'], $lines));
        foreach (array_chunk(array_values($ids), 500) as $batch) {
            foreach ($this->db->fetchAllAssociative('SELECT id, sku, name FROM inv_product WHERE id IN (?)', [$batch], [\Doctrine\DBAL\ArrayParameterType::INTEGER]) as $product) {
                $products[(int) $product['id']] = $product;
            }
        }
        foreach ($lines as $key => $item) {
            if (!isset($products[$item['product_variant_id'] ?? $item['product_id']])) {
                throw new \RuntimeException('PO product is missing.');
            }
            if ($item['received_quantity'] !== ($received[$key] ?? 0)) {
                throw new \RuntimeException('Received quantity differs from receipt records on line '.$key.'.');
            }
            DecimalAmount::input($item['unit_price']);
        }
        $totals = $this->totals->calculate($items, $details);

        return compact('details', 'items', 'lines', 'receipts', 'products', 'totals');
    }

    public function apply(?callable $progress = null): int
    {
        $report = $this->inspect();
        if ($report['issues']) {
            throw new \RuntimeException('Reconcile legacy purchase orders before backfill: '.json_encode($report['issues'], JSON_THROW_ON_ERROR));
        }
        $count = 0;
        foreach ($this->documents() as $po) {
            $this->db->transactional(function () use ($po) {
                $data = $this->source($po);
                ['details' => $details, 'items' => $items, 'lines' => $lines, 'receipts' => $receipts, 'products' => $products, 'totals' => $totals] = $data;
                $poId = (int) $po['id'];
                $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
                if (!$this->db->fetchOne('SELECT document_id FROM inv_purchase_order WHERE document_id = ?', [$poId])) {
                    $warehouse = $details['warehouse_id'] ?? (!empty($details['location_id']) ? $this->db->fetchOne('SELECT warehouse_id FROM inv_location WHERE id = ?', [$details['location_id']]) : null);
                    $core = ['warehouse_id', 'order_date', 'expected_date', 'currency', 'payment_terms', 'notes', 'tax', 'shipping', 'discount_type', 'discount_value', 'next_line_id'];
                    $extra = array_diff_key($details, array_flip([...$core, 'receipts', 'lifecycle_history', 'email_history', 'system_history']));
                    $extra['_fields'] = array_values(array_intersect(array_keys($details), $core));
                    $this->insert('inv_purchase_order', ['document_id' => $poId, 'vendor_id' => $po['supplier_id'], 'vendor_number' => $po['vendor_number'], 'vendor_number_key' => PurchaseOrderVendorNumber::key($po['vendor_number']), 'warehouse_id' => $warehouse ?: null, 'order_date' => $details['order_date'] ?? substr($po['created_at'], 0, 10), 'expected_receipt_date' => $details['expected_date'] ?? null, 'currency_code' => $details['currency'] ?? null, 'payment_terms' => $details['payment_terms'] ?? '', 'memo' => $details['notes'] ?? '', 'tax_amount' => $details['tax'] ?? '0', 'shipping_amount' => $details['shipping'] ?? '0', 'discount_type' => $details['discount_type'] ?? 'fixed', 'discount_value' => $details['discount_value'] ?? '0', 'subtotal' => $totals['subtotal'], 'discount_total' => $totals['discount'], 'tax_total' => $totals['tax'], 'total' => $totals['total'], 'next_line_key' => max($details['next_line_id'] ?? 1, max([0, ...array_keys($lines)]) + 1), 'version' => 1, 'updated_at' => null, 'extra_details' => $this->encode($extra)]);
                    foreach (array_values($lines) as $position => $item) {
                        $product = $products[$item['product_variant_id'] ?? $item['product_id']];
                        $tracking = array_diff_key($item, array_flip(['id', 'product_id', 'product_variant_id', 'quantity', 'received_quantity', 'unit_price', 'tax', 'discount_type', 'discount_value', 'supplier_sku', 'closed', '_removed', 'sku', 'name']));
                        $this->insert('inv_purchase_order_line', ['purchase_order_id' => $poId, 'product_id' => $product['id'], 'line_key' => $item['id'], 'position' => $position, 'vendor_sku_snapshot' => $item['supplier_sku'] ?? '', 'sku_snapshot' => $item['sku'] ?? $product['sku'], 'name_snapshot' => $item['name'] ?? $product['name'], 'description' => $item['description'] ?? '', 'quantity' => $item['quantity'], 'received_quantity' => $item['received_quantity'], 'rate' => $item['unit_price'], 'tax_amount' => $item['tax'] ?? '0', 'discount_type' => $item['discount_type'] ?? 'fixed', 'discount_value' => $item['discount_value'] ?? '0', 'amount' => DecimalAmount::value(\Brick\Math\BigDecimal::of($item['unit_price'])->multipliedBy($item['quantity'])), 'is_closed' => !empty($item['closed']) ? 1 : 0, 'expected_receipt_date' => $item['expected_receipt_date'] ?? null, 'removed_at' => !empty($item['_removed']) ? $now : null, 'tracking_details' => $this->encode($tracking)]);
                    }
                    foreach (['lifecycle_history', 'email_history', 'system_history'] as $category) {
                        foreach ($details[$category] ?? [] as $index => $event) {
                            $this->insert('inv_purchase_order_event', ['purchase_order_id' => $poId, 'category' => $category, 'sequence' => $index, 'event_type' => $event['action'] ?? 'email', 'created_at' => isset($event['created_at']) ? (new \DateTimeImmutable($event['created_at']))->format('Y-m-d H:i:s') : null, 'payload' => $this->encode($event)]);
                        }
                    }
                }
                $map = $this->db->fetchAllKeyValue('SELECT line_key, id FROM inv_purchase_order_line WHERE purchase_order_id = ?', [$poId]);
                foreach ($receipts as $receipt) {
                    if (($receipt['storage_version'] ?? 0) > 0) {
                        continue;
                    }
                    $meta = $receipt['metadata'];
                    $snapshots = array_diff_key($meta, array_flip(['warehouse_id', 'currency', 'revision', 'voided', 'updated_at', 'edit_history']));
                    $this->db->update('inv_item_receipt', ['warehouse_id' => $meta['warehouse_id'] ?? null, 'currency_code' => $meta['currency'] ?? null, 'posting_status' => !empty($meta['voided']) ? 'voided' : 'posted', 'version' => $meta['revision'] ?? 0, 'updated_at' => isset($meta['updated_at']) ? (new \DateTimeImmutable($meta['updated_at']))->format('Y-m-d H:i:s') : null, 'snapshot_details' => $this->encode($snapshots), 'storage_version' => 1], ['id' => $receipt['id']]);
                    $current = array_column($receipt['current'], null, 'id');
                    $position = 0;
                    foreach ($receipt['historical'] as $key => $original) {
                        $item = $current[$key] ?? $original;
                        $snapshot = array_diff_key($item, array_flip(['id', 'quantity_to_receive', 'product_id', 'receiving_location_id', 'unit_cost']));
                        $snapshot['_field_order'] = array_keys($item);
                        $this->insert('inv_item_receipt_line', ['receipt_id' => $receipt['id'], 'purchase_order_id' => $poId, 'purchase_order_line_id' => $map[$key], 'product_id' => $item['product_variant_id'] ?? $item['product_id'] ?? $lines[$key]['product_variant_id'] ?? $lines[$key]['product_id'], 'receiving_location_id' => $item['receiving_location_id'], 'receipt_line_key' => ++$position, 'position' => $position - 1, 'quantity' => $current[$key]['quantity_to_receive'] ?? 0, 'unit_cost' => $item['unit_cost'] ?? null, 'removed_at' => isset($current[$key]) ? null : $now, 'snapshot' => $this->encode($snapshot)]);
                        $lineId = (int) $this->db->lastInsertId();
                        foreach (array_unique([$item['movement_id'] ?? null, ...($item['correction_movement_ids'] ?? [])]) as $movementId) {
                            if (!$movementId) {
                                continue;
                            }
                            $movement = $this->db->fetchAssociative('SELECT * FROM inv_movement WHERE id = ?', [$movementId]);
                            if (!$movement || ($movement['item_receipt_id'] && (int) $movement['item_receipt_id'] !== (int) $receipt['id']) || (int) $movement['product_id'] !== (int) ($item['product_id'] ?? $lines[$key]['product_id']) || (int) $movement['location_id'] !== (int) $item['receiving_location_id']) {
                                throw new \RuntimeException('Ambiguous stock movement link '.$movementId.'.');
                            }
                            $this->db->update('inv_movement', ['item_receipt_id' => $receipt['id'], 'item_receipt_line_id' => $lineId], ['id' => $movementId]);
                        }
                    }
                    foreach ($meta['edit_history'] ?? [] as $index => $revision) {
                        $this->insert('inv_item_receipt_revision', ['receipt_id' => $receipt['id'], 'revision' => $index + 1, 'created_at' => isset($revision['created_at']) ? (new \DateTimeImmutable($revision['created_at']))->format('Y-m-d H:i:s') : null, 'request_id' => $revision['request_id'] ?? null, 'request_hash' => $revision['request_hash'] ?? null, 'payload' => $this->encode($revision)]);
                    }
                }
            });
            ++$count;
            if ($progress) {
                $progress((int) $po['id']);
            }
        }

        return $count;
    }

    public function verify(): array
    {
        if (!$this->db->createSchemaManager()->tablesExist(['inv_purchase_order', 'inv_item_receipt_line'])) {
            return [];
        }
        $issues = [];
        foreach ($this->db->iterateAssociative('SELECT l.id, l.purchase_order_id, l.received_quantity, COALESCE(SUM(r.quantity), 0) AS actual FROM inv_purchase_order_line l LEFT JOIN inv_item_receipt_line r ON r.purchase_order_line_id = l.id GROUP BY l.id, l.purchase_order_id, l.received_quantity HAVING l.received_quantity <> COALESCE(SUM(r.quantity), 0)') as $row) {
            $issues[] = ['purchase_order_id' => (int) $row['purchase_order_id'], 'line_id' => (int) $row['id'], 'error' => 'Received quantity differs from normalized receipt rows.'];
        }
        foreach ($this->db->iterateAssociative('SELECT r.id, r.purchase_order_id FROM inv_item_receipt_line r JOIN inv_item_receipt h ON h.id = r.receipt_id JOIN inv_purchase_order_line l ON l.id = r.purchase_order_line_id WHERE r.purchase_order_id <> h.purchase_order_id OR r.purchase_order_id <> l.purchase_order_id OR r.product_id <> l.product_id') as $row) {
            $issues[] = ['receipt_line_id' => (int) $row['id'], 'error' => 'Receipt ownership/product mismatch.'];
        }

        return $issues;
    }

    private function insert(string $table, array $values): void
    {
        $this->db->insert($table, $values);
    }

    private function json(string $value): array
    {
        return json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }

    private function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }
}
