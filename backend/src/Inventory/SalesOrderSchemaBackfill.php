<?php

declare(strict_types=1);

namespace App\Inventory;

use Doctrine\DBAL\Connection;

/** Legacy sales allocations are preserved as explicit preissued credits, never reposted. */
final readonly class SalesOrderSchemaBackfill
{
    public function __construct(private Connection $db, private DocumentTotals $totals)
    {
    }

    private function orders(): \Generator
    {
        $expanded = $this->db->createSchemaManager()->tablesExist(['inv_sales_order']);
        $after = 0;
        do {
            $rows = $this->db->fetchAllAssociative("SELECT d.* FROM inv_document d WHERE d.kind='orders' AND d.id>?".($expanded ? ' AND NOT EXISTS (SELECT 1 FROM inv_sales_order s WHERE s.document_id=d.id)' : '').' ORDER BY d.id LIMIT 100', [$after]);
            foreach ($rows as $row) {
                $after = (int) $row['id'];
                yield $row;
            }
        } while (100 === count($rows));
    }

    private function source(array $row): array
    {
        $details = json_decode($row['details'], true, flags: JSON_THROW_ON_ERROR);
        $items = json_decode($row['items'], true, flags: JSON_THROW_ON_ERROR);
        if (!array_is_list($items) || !$items) {
            throw new \RuntimeException('A sales order must have item rows.');
        }
        $location = $this->db->fetchAssociative('SELECT * FROM inv_location WHERE id=?', [$details['location_id'] ?? 0]);
        if (!$location) {
            throw new \RuntimeException('Shipping location is missing.');
        }
        // Historical migrations still run this backfill before the Customer table is removed.
        $customerId = $row['customer_id'] ?? null;
        $customer = $customerId ? $this->db->fetchAssociative('SELECT * FROM inv_customer WHERE id=?', [$customerId]) : null;
        if ($customerId && !$customer) {
            throw new \RuntimeException('Customer is missing.');
        }if (!$customer && empty($details['customer_name'])) {
            throw new \RuntimeException('Guest customer name is missing.');
        }
        foreach (['order_date', 'expected_ship_date'] as $field) {
            if (!empty($details[$field])) {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $details[$field]);
                if (!$date || $date->format('Y-m-d') !== $details[$field]) {
                    throw new \RuntimeException('Invalid '.$field.'.');
                }
            }
        }
        if (isset($details['currency']) && !preg_match('/^[A-Z]{3}$/D', $details['currency'])) {
            throw new \RuntimeException('Currency requires reconciliation.');
        }
        $products = [];
        $keys = [];
        $capacity = [];
        foreach ($items as &$line) {
            $key = $line['id'] ?? null;
            if (!is_int($key) || $key < 1 || isset($keys[$key])) {
                throw new \RuntimeException('Invalid or duplicate order line key.');
            }$keys[$key] = true;
            $line['product_id'] = $line['product_variant_id'] ?? $line['product_id'];
            unset($line['product_variant_id']);
            if (!is_int($line['quantity']) || $line['quantity'] < 1 || $line['quantity'] > 1000000000) {
                throw new \RuntimeException('Invalid ordered quantity.');
            }
            $line['shipped_quantity'] ??= 0;
            $line['returned_quantity'] ??= $line['historical_restocked_quantity'] ?? 0;
            if (!is_int($line['shipped_quantity']) || $line['shipped_quantity'] < 0 || $line['shipped_quantity'] > $line['quantity'] || !is_int($line['returned_quantity']) || $line['returned_quantity'] < 0 || $line['returned_quantity'] > $line['shipped_quantity']) {
                throw new \RuntimeException('Shipped/returned quantities require reconciliation.');
            }
            $capacity[$key] = $line['shipped_quantity'];
            DecimalAmount::input($line['unit_price']);
            $products[$line['product_id']] ??= $this->db->fetchAssociative('SELECT id,sku,name FROM inv_product WHERE id=?', [$line['product_id']]);
            if (!$products[$line['product_id']]) {
                throw new \RuntimeException('Order product is missing.');
            }
        }unset($line);
        $history = $details['shipments'] ?? [];
        if (!array_is_list($history)) {
            throw new \RuntimeException('Shipment history must be a list.');
        }$sources = array_column($items, null, 'id');
        $fulfillments = [];
        // Old revert-shipment kept historical entries. Reconcile the latest complete entries to live counters.
        foreach (array_reverse($history, true) as $index => $shipment) {
            $seen = [];
            $active = true;
            foreach ($shipment['items'] ?? [] as $item) {
                if (!isset($sources[$item['id']]) || isset($seen[$item['id']]) || !is_int($item['quantity']) || $item['quantity'] < 1) {
                    throw new \RuntimeException('Invalid historical shipment row.');
                }$seen[$item['id']] = true;
                if ($item['quantity'] > ($capacity[$item['id']] ?? 0)) {
                    $active = false;
                }
            }
            if (empty($shipment['items'])) {
                throw new \RuntimeException('Historical shipment has no lines.');
            }
            if ($active) {
                foreach ($shipment['items'] as $item) {
                    $capacity[$item['id']] -= $item['quantity'];
                }
            }
            $fulfillments[$index] = ['source' => $shipment, 'active' => $active];
        }
        if (array_sum($capacity) > 0) {
            throw new \RuntimeException('Shipped counters cannot be reconciled to shipment records.');
        }ksort($fulfillments);
        if (in_array($row['status'], ['shipped', 'delivered'], true) && array_filter($items, static fn ($l) => $l['quantity'] !== $l['shipped_quantity'])) {
            throw new \RuntimeException('Completed order has unshipped quantities.');
        }
        $status = 'cancelled' === $row['status'] ? 'cancelled' : SalesOrderWorkflow::status($items);
        $stockMode = $details['stock_mode'] ?? 'legacy_preissued';
        foreach ($items as &$line) {
            $line['picked_quantity'] = $line['shipped_quantity'];
            $line['packed_quantity'] = $line['shipped_quantity'];
            $line['legacy_unshipped_quantity'] = 'legacy_preissued' === $stockMode && !in_array($status, ['cancelled', 'closed'], true) ? max(0, $line['quantity'] - $line['shipped_quantity']) : 0;
        }unset($line);
        $payments = $details['payments'] ?? [];
        foreach ($payments as $payment) {
            if (!in_array($payment['type'] ?? '', ['pay', 'refund'], true)) {
                throw new \RuntimeException('Invalid payment history.');
            }DecimalAmount::input($payment['amount']);
        }
        $total = $this->totals->calculate($items, $details);

        return compact('details', 'items', 'location', 'customer', 'products', 'fulfillments', 'payments', 'status', 'stockMode', 'total');
    }

    public function inspect(): array
    {
        $issues = [];
        $count = 0;
        foreach ($this->orders() as $row) {
            ++$count;
            try {
                $this->source($row);
            } catch (\Throwable $error) {
                $issues[] = ['order_id' => (int) $row['id'], 'error' => $error->getMessage()];
            }
        }

        return ['legacy_orders_pending' => $count, 'issues' => $issues];
    }

    public function apply(?callable $progress = null): int
    {
        $report = $this->inspect();
        if ($report['issues']) {
            throw new \RuntimeException('Reconcile legacy orders: '.json_encode($report['issues'], JSON_THROW_ON_ERROR));
        }
        $count = 0;
        $schema = $this->db->createSchemaManager()->introspectTableByUnquotedName('inv_sales_order');
        $legacyColumns = $schema->hasColumn('discount_type');
        $hasCustomerLink = $schema->hasColumn('customer_id');
        $hasCustomerReference = $schema->hasColumn('customer_reference');
        $hasReturnedColumn = $this->db->createSchemaManager()->introspectTableByUnquotedName('inv_sales_order_line')->hasColumn('returned_quantity');
        $fulfillmentTable = $this->db->createSchemaManager()->introspectTableByUnquotedName('inv_item_fulfillment');
        $hasCarrierRelation = $fulfillmentTable->hasColumn('carrier_id');
        $hasFulfillmentWarehouse = $fulfillmentTable->hasColumn('warehouse_id');
        foreach ($this->orders() as $row) {
            $this->db->transactional(function () use ($row, $legacyColumns, $hasCustomerReference, $hasCarrierRelation, $hasReturnedColumn, $hasCustomerLink, $hasFulfillmentWarehouse) {
                ['details' => $d,'items' => $items,'location' => $location,'customer' => $customer,'products' => $products,'fulfillments' => $fulfillments,'payments' => $payments,'status' => $status,'stockMode' => $mode,'total' => $total] = $this->source($row);
                $id = (int) $row['id'];
                $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
                $core = ['customer_id', 'customer_name', 'customer_email', 'customer_address', 'customer_reference', 'location_id', 'currency', 'order_date', 'expected_ship_date', 'payment_terms', 'notes', 'tax', 'shipping', 'discount_type', 'discount_value'];
                $extra = array_diff_key($d, array_flip([...$core, 'channel_order_number', 'next_line_id', 'stock_mode', 'payments', 'shipments', 'sales_history', 'storage_history']));
                $extra['_fields'] = array_values(array_intersect(array_keys($d), $hasCustomerLink ? $core : array_diff($core, ['customer_id'])));
                $extra['legacy_status'] = $row['status'];
                $header = ['document_id' => $id, 'location_id' => $location['id'], 'customer_name' => $d['customer_name'] ?? $customer['name'] ?? '', 'customer_email' => $d['customer_email'] ?? $customer['email'] ?? '', 'customer_address' => $d['customer_address'] ?? ($customer ? json_decode($customer['details'], true)['shipping_address'] ?? '' : ''), 'customer_reference' => $d['customer_reference'] ?? '', 'order_date' => $d['order_date'] ?? substr($row['created_at'], 0, 10), 'expected_ship_date' => $d['expected_ship_date'] ?? null, 'currency_code' => $d['currency'] ?? null, 'payment_terms' => $d['payment_terms'] ?? '', 'memo' => $d['notes'] ?? '', 'stock_mode' => $mode, 'tax_amount' => $d['tax'] ?? '0', 'shipping_amount' => $d['shipping'] ?? '0', 'discount_type' => $d['discount_type'] ?? 'fixed', 'discount_value' => $d['discount_value'] ?? '0', 'subtotal' => $total['subtotal'], 'discount_total' => $total['discount'], 'tax_total' => $total['tax'], 'total' => $total['total'], 'next_line_key' => max($d['next_line_id'] ?? 1, max(array_column($items, 'id')) + 1), 'version' => 1, 'updated_at' => null, 'extra_details' => json_encode($extra, JSON_THROW_ON_ERROR)];
                if ($hasCustomerLink) {
                    $header['customer_id'] = $row['customer_id'];
                }
                if (!$legacyColumns) {
                    unset($header['expected_ship_date'], $header['payment_terms'], $header['memo'], $header['discount_type']);
                    $header['discount_value'] = $this->totals->calculate($items, $d, true)['order_discount_amount'];
                }
                if (!$hasCustomerReference) {
                    unset($header['customer_reference']);
                    $header['channel_order_number'] = SalesChannelOrderNumber::normalize($d['channel_order_number'] ?? $d['customer_reference'] ?? null);
                    $header['channel_order_key'] = SalesChannelOrderNumber::key($header['channel_order_number']);
                }
                $this->db->insert('inv_sales_order', $header);
                $map = [];
                $source = array_column($items, null, 'id');
                $byProduct = [];
                foreach ($items as $position => $line) {
                    $product = $products[$line['product_id']];
                    $tracking = array_diff_key($line, array_flip(['id', 'product_id', 'sku', 'name', 'quantity', 'unit_price', 'tax', 'discount_type', 'discount_value', 'picked_quantity', 'packed_quantity', 'shipped_quantity', 'returned_quantity', 'legacy_unshipped_quantity', 'closed']));
                    $lineRow = ['sales_order_id' => $id, 'product_id' => $product['id'], 'line_key' => $line['id'], 'position' => $position, 'sku_snapshot' => $line['sku'] ?? $product['sku'], 'name_snapshot' => $line['name'] ?? $product['name'], 'quantity' => $line['quantity'], 'picked_quantity' => $line['picked_quantity'], 'packed_quantity' => $line['packed_quantity'], 'shipped_quantity' => $line['shipped_quantity'], 'returned_quantity' => $line['returned_quantity'], 'legacy_unshipped_quantity' => $line['legacy_unshipped_quantity'], 'rate' => $line['unit_price'], 'tax_amount' => $line['tax'] ?? '0', 'discount_type' => $line['discount_type'] ?? 'fixed', 'discount_value' => $line['discount_value'] ?? '0', 'amount' => DecimalAmount::value(\Brick\Math\BigDecimal::of($line['unit_price'])->multipliedBy($line['quantity'])), 'is_closed' => !empty($line['closed']) ? 1 : 0, 'removed_at' => null, 'tracking_details' => json_encode($tracking, JSON_THROW_ON_ERROR)];
                    if (!$hasReturnedColumn) {
                        unset($lineRow['returned_quantity'], $tracking['returned_serials']);
                        if ($line['returned_quantity'] > 0) {
                            $tracking['historical_restocked_quantity'] = $line['returned_quantity'];
                        }
                        $lineRow['tracking_details'] = json_encode($tracking, JSON_THROW_ON_ERROR);
                    }
                    $this->db->insert('inv_sales_order_line', $lineRow);
                    $map[$line['id']] = (int) $this->db->lastInsertId();
                    $byProduct[$product['id']][] = $map[$line['id']];
                }
                foreach ($fulfillments as $index => $entry) {
                    $s = $entry['source'];
                    $active = $entry['active'];
                    $date = isset($s['created_at']) ? new \DateTimeImmutable($s['created_at']) : null;
                    $stamp = $date?->format('Y-m-d H:i:s');
                    $snapshot = ['legacy' => true, 'unknown_historical_rate' => true, 'voided_inferred' => !$active, 'order_number' => $row['number'], 'customer_name' => $d['customer_name'] ?? $customer['name'] ?? '', 'customer_address' => $d['customer_address'] ?? '', 'currency' => $d['currency'] ?? null];
                    $fulfillment = ['sales_order_id' => $id, 'location_id' => $location['id'], 'number' => 'IF-LEGACY-'.$id.'-'.($index + 1), 'fulfillment_key' => $index + 1, 'status' => $active ? 'shipped' : 'voided', 'fulfillment_date' => $date?->format('Y-m-d'), 'picked_at' => $stamp, 'packed_at' => $stamp, 'shipped_at' => $stamp, 'created_at' => $stamp, 'updated_at' => null, 'carrier' => $s['carrier'] ?? '', 'tracking_number' => $s['tracking_number'] ?? '', 'shipping_method' => $s['shipping_method'] ?? '', 'reference' => '', 'memo' => '', 'version' => 1, 'request_id' => null, 'request_hash' => null, 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)];
                    if ($hasCarrierRelation) {
                        unset($fulfillment['carrier'], $fulfillment['shipping_method'], $fulfillment['reference'], $fulfillment['memo']);
                        $fulfillment['carrier_id'] = CarrierDirectory::resolveName($this->db, $s['carrier'] ?? '');
                    }
                    if ($hasFulfillmentWarehouse) {
                        $fulfillment['warehouse_id'] = $location['warehouse_id'] ?? null;
                    }
                    $this->db->insert('inv_item_fulfillment', $fulfillment);
                    $fid = (int) $this->db->lastInsertId();
                    foreach ($s['items'] as $position => $shipment) {
                        $line = $source[$shipment['id']];
                        $trace = array_intersect_key($line, array_flip(['batch', 'expires_at']));
                        $trace['serials'] = $shipment['serials'] ?? [];
                        if (!$active) {
                            $trace['legacy_original_quantity'] = $shipment['quantity'];
                        }
                        $this->db->insert('inv_item_fulfillment_line', ['fulfillment_id' => $fid, 'sales_order_id' => $id, 'sales_order_line_id' => $map[$shipment['id']], 'product_id' => $line['product_id'], 'location_id' => $location['id'], 'line_key' => $position + 1, 'position' => $position, 'quantity' => $active ? $shipment['quantity'] : 0, 'legacy_quantity' => $active ? $shipment['quantity'] : 0, 'unit_rate' => $shipment['unit_rate'] ?? null, 'removed_at' => $active ? null : $now, 'tracking_details' => json_encode($trace, JSON_THROW_ON_ERROR)]);
                    }
                    if (!empty($s['tracking_number'])) {
                        $this->db->insert('inv_item_fulfillment_package', ['fulfillment_id' => $fid, 'package_key' => 1, 'tracking_number' => $s['tracking_number'], 'description' => '', 'weight' => '0']);
                    }
                    $this->db->insert('inv_sales_order_event', ['sales_order_id' => $id, 'fulfillment_id' => $fid, 'category' => 'sales_history', 'sequence' => $index, 'event_type' => 'legacy_fulfillment', 'created_at' => $stamp, 'payload' => json_encode(['action' => 'legacy_fulfillment', 'fulfillment_id' => $fid, 'created_at' => $date?->format(DATE_ATOM), 'status' => $active ? 'shipped' : 'voided'], JSON_THROW_ON_ERROR)]);
                }
                foreach ($payments as $index => $p) {
                    $this->db->insert('inv_sales_order_payment', ['sales_order_id' => $id, 'sequence' => $index, 'type' => $p['type'], 'amount' => $p['amount'], 'method' => $p['method'] ?? '', 'reference' => $p['reference'] ?? '', 'notes' => $p['notes'] ?? '', 'created_at' => isset($p['created_at']) ? (new \DateTimeImmutable($p['created_at']))->format('Y-m-d H:i:s') : null]);
                }
                foreach ($byProduct as $productId => $lineIds) {
                    if (1 === count($lineIds)) {
                        $this->db->executeStatement("UPDATE inv_movement SET sales_order_line_id=? WHERE reference=? AND product_id=? AND type IN ('sale','return','order_edit_return') AND sales_order_line_id IS NULL", [$lineIds[0], $row['number'], $productId]);
                    }
                }
                $this->db->update('inv_document', ['status' => $status], ['id' => $id]);
            });
            ++$count;
            if ($progress) {
                $progress((int) $row['id']);
            }
        }

        return $count;
    }

    public function verify(): array
    {
        if (!$this->db->createSchemaManager()->tablesExist(['inv_sales_order'])) {
            return [];
        }$issues = [];
        foreach ($this->db->iterateAssociative("SELECT l.id,l.sales_order_id,l.shipped_quantity,COALESCE(SUM(CASE WHEN f.status='shipped' THEN fl.quantity ELSE 0 END),0) AS actual FROM inv_sales_order_line l LEFT JOIN inv_item_fulfillment_line fl ON fl.sales_order_line_id=l.id LEFT JOIN inv_item_fulfillment f ON f.id=fl.fulfillment_id GROUP BY l.id,l.sales_order_id,l.shipped_quantity HAVING l.shipped_quantity<>COALESCE(SUM(CASE WHEN f.status='shipped' THEN fl.quantity ELSE 0 END),0)") as $row) {
            $issues[] = ['order_id' => (int) $row['sales_order_id'], 'line_id' => (int) $row['id'], 'error' => 'Fulfillment quantity mismatch.'];
        }

        return $issues;
    }
}
