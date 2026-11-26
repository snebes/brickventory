<?php

// SPDX-License-Identifier: AGPL-3.0-only
// Adapted from Inventoros Admin/DashboardController; see docs/upstream/Inventoros-NOTICE.

declare(strict_types=1);

namespace App\Inventory;

use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class DashboardService
{
    public function __construct(
        private EntityManagerInterface $em,
        private DocumentTotals $totals,
        private ReplenishmentService $replenishment,
        #[Autowire(env: 'default:dashboard_default_currency:INVENTORY_CURRENCY')]
        private string $currency,
        #[Autowire('%dashboard_default_currency%')]
        private string $defaultCurrency,
    ) {
    }

    public function overview(): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $currency = preg_match('/^[A-Z]{3}$/D', $this->currency) ? $this->currency : $this->defaultCurrency;
        $db = $this->em->getConnection();
        $values = ['totalValue' => [$currency => '0.00'], 'revenueThisMonth' => [$currency => '0.00'], 'outstandingReceivables' => [$currency => '0.00'], 'deadStockValue' => [$currency => '0.00']];
        $stats = ['totalProducts' => 0, 'lowStockProducts' => 0, 'categories' => (int) $db->fetchOne('SELECT COUNT(*) FROM inv_category'), 'locations' => (int) $db->fetchOne('SELECT COUNT(*) FROM inv_location'), 'totalOrders' => 0, 'pendingOrders' => 0, 'deadStockCount' => 0, 'pendingPurchaseOrders' => 0, 'inTransitTransfers' => 0];
        $categories = $low = $top = $recent = $suggestions = [];
        $backorders = BackorderedInventory::emptyPage();
        $deadCutoff = $now->modify('-90 days')->format('Y-m-d H:i:s');
        // Keep only five rows per widget; aggregates still include the complete catalog.
        foreach ($this->replenishment->catalogBatches() as $batch) {
            $ids = array_column($batch['products'], 'id');
            $outbound = $db->fetchAllKeyValue('SELECT product_id, MAX(created_at) FROM inv_movement WHERE quantity < 0 AND product_id IN (?) GROUP BY product_id', [$ids], [\Doctrine\DBAL\ArrayParameterType::INTEGER]);
            foreach ($batch['products'] as $row) {
                ++$stats['totalProducts'];
                $id = (int) $row['id'];
                $quantity = $batch['stock'][$id] ?? 0;
                $backorder = BackorderedInventory::item($row, $quantity, $batch['reserved'][$id] ?? 0);
                if ($backorder) {
                    BackorderedInventory::append($backorders, $backorder);
                }
                $active = (bool) $row['is_active'];
                $product = [
                    'id' => $id, 'name' => $row['name'], 'sku' => $row['sku'],
                    'is_active' => $active, 'min_stock' => (int) $row['min_stock'],
                    'stock' => $quantity, 'category_id' => null !== $row['category_id'] ? (int) $row['category_id'] : null,
                    'category' => $row['category_name'], 'created_at' => $row['created_at'],
                    'last_outbound' => $outbound[$id] ?? null,
                    'total_value' => $active ? DecimalAmount::value(BigDecimal::of($row['price'])->multipliedBy($quantity)) : '0.00',
                    'cost_value' => $active ? DecimalAmount::value(BigDecimal::of($row['cost'])->multipliedBy($quantity)) : '0.00',
                    'price' => $row['price'], 'cost' => $row['cost'],
                ];
                $this->keep($recent, $product, static fn ($a, $b) => strcmp($b['created_at'], $a['created_at']) ?: $b['id'] <=> $a['id']);
                if (!$active) {
                    continue;
                }
                $position = $batch['positions'][$id];
                if ($quantity <= $product['min_stock']) {
                    ++$stats['lowStockProducts'];
                    $this->keep($low, $product + $position, static fn ($a, $b) => $a['stock'] <=> $b['stock'] ?: $a['id'] <=> $b['id']);
                }
                if ($quantity > 0) {
                    $this->keep($top, $product, static fn ($a, $b) => BigDecimal::of($b['total_value'])->compareTo($a['total_value']) ?: $a['id'] <=> $b['id']);
                }
                if ($position['needs_reorder']) {
                    $this->keep($suggestions, $position, ReplenishmentService::compare(...));
                }
                $this->add($values['totalValue'], $currency, $product['total_value']);
                $key = $product['category_id'] ?? 'uncategorized';
                $categories[$key] ??= ['id' => $product['category_id'], 'name' => $product['category'] ?? 'Uncategorized', 'count' => 0, 'value' => '0.00'];
                ++$categories[$key]['count'];
                $categories[$key]['value'] = (string) BigDecimal::of($categories[$key]['value'])->plus($product['total_value']);
                if ($quantity > 0 && $product['created_at'] <= $deadCutoff && (!$product['last_outbound'] || $product['last_outbound'] < $deadCutoff)) {
                    ++$stats['deadStockCount'];
                    $this->add($values['deadStockValue'], $currency, $product['cost_value']);
                }
            }
        }
        $orders = [];
        $purchases = [];
        $monthStart = $now->format('Y-m-01');
        $monthEnd = $now->format('Y-m-t');
        // JSON line totals use the same decimal calculator as document writes; no float SQL arithmetic.
        foreach ($this->documents() as $document) {
            $details = json_decode($document['details'], true, flags: JSON_THROW_ON_ERROR);
            $items = json_decode($document['items'], true, flags: JSON_THROW_ON_ERROR);
            $kind = $document['kind'];
            if ('purchase-orders' === $kind) {
                $details = ['currency' => $document['po_currency'], 'order_date' => $document['po_date']];
            }
            if ('orders' === $kind && isset($document['so_total'])) {
                $details = ['currency' => $document['so_currency'], 'order_date' => $document['so_date'], 'customer_name' => $document['so_customer'], 'payments' => [['type' => 'pay', 'amount' => (string) $document['so_paid']]]];
            }
            if ('stock-transfers' === $kind) {
                if ('shipped' === $document['status']) {
                    ++$stats['inTransitTransfers'];
                } continue;
            }
            if (!in_array($kind, ['orders', 'purchase-orders'], true)) {
                continue;
            }
            $documentCurrency = strtoupper($details['currency'] ?? $currency);
            if (!preg_match('/^[A-Z]{3}$/D', $documentCurrency)) {
                $documentCurrency = $currency;
            }
            $total = 'purchase-orders' === $kind ? DecimalAmount::value(BigDecimal::of((string) $document['po_total'])) : (isset($document['so_total']) ? DecimalAmount::value(BigDecimal::of((string) $document['so_total'])) : $this->totals->calculate($items, $details)['total']);
            $summary = ['id' => (int) $document['id'], 'number' => $document['number'], 'status' => $document['status'], 'total' => $total, 'currency' => $documentCurrency, 'created_at' => $document['created_at'], 'order_date' => $details['order_date'] ?? substr($document['created_at'], 0, 10)];
            if ('purchase-orders' === $kind) {
                if (in_array($document['status'], ['pending_receipt', 'partially_received'], true)) {
                    ++$stats['pendingPurchaseOrders'];
                }
                if (count($purchases) < 5) {
                    $purchases[] = $summary + ['supplier' => $document['supplier_name']];
                }
                continue;
            }
            ++$stats['totalOrders'];
            if (in_array($document['status'], ['pending', 'pending_fulfillment', 'partially_fulfilled'], true)) {
                ++$stats['pendingOrders'];
            }
            if (count($orders) < 5) {
                $orders[] = $summary + ['customer' => $details['customer_name'] ?? $document['customer_name'] ?? 'Customer'];
            }
            if ('cancelled' === $document['status']) {
                continue;
            }
            if ($summary['order_date'] >= $monthStart && $summary['order_date'] <= $monthEnd) {
                $this->add($values['revenueThisMonth'], $documentCurrency, $total);
            }
            $paid = BigDecimal::of('0.00');
            foreach ($details['payments'] ?? [] as $payment) {
                $paid = 'pay' === $payment['type'] ? $paid->plus($payment['amount']) : $paid->minus($payment['amount']);
            }
            $due = BigDecimal::of($total)->minus($paid);
            if ($due->isPositive()) {
                $this->add($values['outstandingReceivables'], $documentCurrency, (string) $due);
            }
        }
        foreach ($values as $key => $amounts) {
            $stats[$key] = $amounts[$currency] ?? '0.00';
            $rows = [['currency' => $currency, 'amount' => $stats[$key]]];
            ksort($amounts);
            foreach ($amounts as $code => $amount) {
                if ($code !== $currency) {
                    $rows[] = ['currency' => $code, 'amount' => $amount];
                }
            }
            $stats['byCurrency'][$key] = $rows;
        }
        $days = [];
        for ($i = 6; $i >= 0; --$i) {
            $days[$now->modify("-$i days")->format('Y-m-d')] = ['inbound' => 0, 'outbound' => 0, 'total' => 0];
        }
        $daily = $db->fetchAllAssociative('SELECT SUBSTR(created_at, 1, 10) AS day, SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END) AS inbound, SUM(CASE WHEN quantity < 0 THEN -quantity ELSE 0 END) AS outbound FROM inv_movement WHERE created_at >= ? AND created_at <= ? GROUP BY SUBSTR(created_at, 1, 10)', [$now->modify('-6 days')->format('Y-m-d 00:00:00'), $now->format('Y-m-d H:i:s')]);
        foreach ($daily as $row) {
            if (isset($days[$row['day']])) {
                $days[$row['day']] = ['inbound' => (int) $row['inbound'], 'outbound' => (int) $row['outbound'], 'total' => (int) $row['inbound'] - (int) $row['outbound']];
            }
        }
        $activity = $db->fetchAllAssociative('SELECT m.id, m.type, m.quantity, m.reference, m.created_at, p.name AS product, p.sku, l.name AS location FROM inv_movement m JOIN inv_product p ON p.id = m.product_id JOIN inv_location l ON l.id = m.location_id ORDER BY m.created_at DESC, m.id DESC LIMIT 10');
        foreach ($activity as &$row) {
            $row['id'] = (int) $row['id'];
            $row['quantity'] = (int) $row['quantity'];
        } unset($row);

        return ['generatedAt' => $now->format(DATE_ATOM), 'currency' => $currency, 'stats' => $stats, 'backorderedInventory' => $backorders, 'recentProducts' => array_slice($recent, 0, 5), 'lowStockProducts' => array_slice($low, 0, 5), 'reorderSuggestions' => $suggestions, 'recentOrders' => $orders, 'recentPurchaseOrders' => $purchases, 'stockByCategory' => array_values($categories), 'topProducts' => array_slice($top, 0, 5), 'stockMovements' => array_map(static fn ($date, $amounts) => ['date' => $date] + $amounts, array_keys($days), array_values($days)), 'recentActivity' => $activity];
    }

    private function keep(array &$rows, array $row, callable $compare): void
    {
        $rows[] = $row;
        usort($rows, $compare);
        if (count($rows) > 5) {
            array_pop($rows);
        }
    }

    private function documents(): \Generator
    {
        $db = $this->em->getConnection();
        $sales = $db->createSchemaManager()->tablesExist(['inv_sales_order']);
        $cursor = null;
        do {
            $where = " WHERE d.kind IN ('orders', 'purchase-orders', 'stock-transfers')";
            $params = [];
            if ($cursor) {
                $where .= ' AND (d.created_at < ? OR (d.created_at = ? AND d.id < ?))';
                $params = [$cursor['created_at'], $cursor['created_at'], $cursor['id']];
            }
            $selectSales = $sales ? ", so.total AS so_total, so.currency_code AS so_currency, so.order_date AS so_date, so.customer_name AS so_customer, (SELECT COALESCE(SUM(CASE WHEN pay.type='pay' THEN pay.amount ELSE -pay.amount END),0) FROM inv_sales_order_payment pay WHERE pay.sales_order_id=d.id) AS so_paid" : '';
            $jsonKinds = "('purchase-orders')";
            $rows = $db->fetchAllAssociative('SELECT d.id,d.kind,d.number,d.status,d.created_at,CASE WHEN (d.kind IN '.$jsonKinds.' OR '.($sales ? 'so.document_id IS NOT NULL' : '1=0').") THEN '[]' ELSE d.items END AS items,CASE WHEN (d.kind IN ".$jsonKinds.' OR '.($sales ? 'so.document_id IS NOT NULL' : '1=0').") THEN '[]' ELSE d.details END AS details,h.total AS po_total,h.currency_code AS po_currency,h.order_date AS po_date,c.name AS customer_name,s.name AS supplier_name".$selectSales.' FROM inv_document d LEFT JOIN inv_purchase_order h ON h.document_id=d.id LEFT JOIN inv_customer c ON c.id=d.customer_id LEFT JOIN inv_supplier s ON s.id=h.vendor_id'.($sales ? ' LEFT JOIN inv_sales_order so ON so.document_id=d.id' : '').$where.' ORDER BY d.created_at DESC,d.id DESC LIMIT 100', $params);
            foreach ($rows as $row) {
                yield $row;
            }
            $cursor = $rows ? end($rows) : null;
        } while (100 === count($rows));
    }

    private function add(array &$amounts, string $currency, string $value): void
    {
        $amounts[$currency] = DecimalAmount::value(BigDecimal::of($amounts[$currency] ?? '0.00')->plus($value));
    }
}
