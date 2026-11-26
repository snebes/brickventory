<?php

// SPDX-License-Identifier: AGPL-3.0-only
// Adapted from Inventoros ReorderService for the Symfony inventory model.

declare(strict_types=1);

namespace App\Inventory;

use App\Entity\Inventory\ReorderBatch;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class ReplenishmentService
{
    public function __construct(private EntityManagerInterface $em, private InventoryService $inventory, private ManagerRegistry $registry)
    {
    }

    private function transaction(callable $work): array
    {
        $nested = $this->em->getConnection()->isTransactionActive();
        for ($attempt = 1;; ++$attempt) {
            try {
                return $this->em->wrapInTransaction($work);
            } catch (RetryableException $error) {
                if ($nested || $attempt >= 3) {
                    throw $error;
                }
                $this->em = $this->registry->resetManager();
                usleep(random_int(1000, 10000));
            }
        }
    }

    public function suggestions(bool $lock = false, bool $onlyDue = true, ?array $productIds = null): array
    {
        $result = [];
        foreach ($this->catalogBatches($lock, $productIds) as $batch) {
            foreach ($batch['positions'] as $row) {
                if (!$onlyDue || $row['needs_reorder']) {
                    $result[] = $row;
                }
            }
        }
        usort($result, self::compare(...));

        return $result;
    }

    public static function compare(array $a, array $b): int
    {
        return $a['projected_quantity'] <=> $b['projected_quantity'] ?: $a['id'] <=> $b['id'];
    }

    /** Bounded catalog/stock reads for dashboard widgets and selected reorder products. */
    public function catalogBatches(bool $lock = false, ?array $productIds = null): \Generator
    {
        if ([] === $productIds) {
            return;
        }
        $db = $this->em->getConnection();
        $suffix = $lock && $db->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
        [$incoming, $reserved] = $this->flows($lock, $productIds);
        $after = 0;
        do {
            $params = [$after];
            $types = [\Doctrine\DBAL\ParameterType::INTEGER];
            $scope = '';
            if (null !== $productIds) {
                $scope = ' AND p.id IN (?)';
                $params[] = $productIds;
                $types[] = \Doctrine\DBAL\ArrayParameterType::INTEGER;
            }
            $products = $db->fetchAllAssociative('SELECT p.id, p.name, p.sku, p.price, p.cost, p.is_active, p.min_stock, p.details, p.created_at, p.category_id, c.name AS category_name FROM inv_product p LEFT JOIN inv_category c ON c.id = p.category_id WHERE p.id > ?'.$scope.' ORDER BY p.id LIMIT 500'.$suffix, $params, $types);
            if (!$products) {
                return;
            }
            $ids = array_column($products, 'id');
            $stock = [];
            $balances = $db->fetchAllAssociative($lock ? 'SELECT product_id, quantity FROM inv_balance WHERE product_id IN (?) ORDER BY id'.$suffix : 'SELECT product_id, SUM(quantity) AS quantity FROM inv_balance WHERE product_id IN (?) GROUP BY product_id', [$ids], [\Doctrine\DBAL\ArrayParameterType::INTEGER]);
            foreach ($balances as $balance) {
                $stock[(int) $balance['product_id']] = ($stock[(int) $balance['product_id']] ?? 0) + (int) $balance['quantity'];
            }
            $primary = [];
            foreach ($db->fetchAllAssociative('SELECT link.*, s.name AS supplier_name, s.is_active AS supplier_active FROM inv_product_supplier link JOIN inv_supplier s ON s.id = link.supplier_id WHERE link.product_id IN (?) AND link.is_primary = 1 ORDER BY link.product_id, link.id'.$suffix, [$ids], [\Doctrine\DBAL\ArrayParameterType::INTEGER]) as $link) {
                $primary[(int) $link['product_id']] = $link;
            }
            $result = [];
            foreach ($products as $product) {
                $id = (int) $product['id'];
                if (!$product['is_active']) {
                    continue;
                }
                $details = json_decode($product['details'], true, flags: JSON_THROW_ON_ERROR);
                $onHand = $stock[$id] ?? 0;
                $onOrder = $incoming[$id] ?? 0;
                $onReserve = $reserved[$id] ?? 0;
                $available = $onHand - $onReserve;
                $projected = $available + $onOrder;
                $point = (int) ($details['reorder_point'] ?? $product['min_stock']);
                $target = max($point, (int) ($details['max_stock'] ?? $point));
                $due = $projected <= $point && !($onOrder > 0 && $projected >= $target);
                $link = $primary[$id] ?? null;
                $quantity = max(1, (int) ($details['reorder_quantity'] ?? 0) ?: $target - $projected, (int) ($link['minimum_order_quantity'] ?? 1));
                $reason = !$due ? 'Projected stock already covers the reorder point.' : (!$link ? 'Choose a primary supplier.' : (!$link['supplier_active'] ? 'Primary supplier is inactive.' : ($quantity > 1000000000 ? 'Suggested quantity exceeds the supported limit.' : null)));
                $result[] = ['id' => $id, 'product_id' => $id, 'name' => $product['name'], 'sku' => $product['sku'], 'stock' => $onHand, 'min_stock' => (int) $product['min_stock'], 'reorder_point' => $point, 'max_stock' => $target, 'reserved_quantity' => $onReserve, 'available_quantity' => $available, 'on_order_quantity' => $onOrder, 'projected_quantity' => $projected, 'needs_reorder' => $due, 'suggested_quantity' => $due ? $quantity : 0, 'supplier_id' => $link ? (int) $link['supplier_id'] : null, 'supplier' => $link['supplier_name'] ?? null, 'supplier_sku' => $link['supplier_sku'] ?? '', 'unit_cost' => $link['cost_price'] ?? $product['cost'], 'currency' => $link['currency'] ?? null, 'lead_time_days' => (int) ($link['lead_time_days'] ?? 0), 'can_create_draft' => null === $reason, 'blocked_reason' => $reason];
            }
            foreach ($result as &$row) {
                $row['fingerprint'] = hash('sha256', json_encode([$row['id'], $row['supplier_id'], $row['suggested_quantity'], $row['unit_cost'], $row['currency'], $row['supplier_sku'], $row['can_create_draft']], JSON_THROW_ON_ERROR));
            }
            unset($row);
            yield ['products' => $products, 'stock' => $stock, 'reserved' => $reserved, 'positions' => array_column($result, null, 'id')];
            $after = (int) end($ids);
        } while (500 === count($products));
    }

    private function flows(bool $lock, ?array $productIds): array
    {
        $db = $this->em->getConnection();
        $suffix = $lock && $db->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
        $selected = null === $productIds ? null : array_fill_keys($productIds, true);
        $incoming = $reserved = [];
        $after = 0;
        do {
            $documents = $db->fetchAllAssociative("SELECT id, kind, items FROM inv_document WHERE id > ? AND (kind = 'stock-transfers' AND status = 'prepared') ORDER BY id LIMIT 100".$suffix, [$after]);
            foreach ($documents as $document) {
                foreach (json_decode($document['items'], true, flags: JSON_THROW_ON_ERROR) as $line) {
                    $id = (int) ($line['product_variant_id'] ?? $line['product_id']);
                    if (null !== $selected && !isset($selected[$id])) {
                        continue;
                    }
                    $reserved[$id] = ($reserved[$id] ?? 0) + $line['quantity'];
                }
                $after = (int) $document['id'];
            }
        } while (100 === count($documents));
        $incomingScope = null !== $selected ? ' AND l.product_id IN (?)' : '';
        if (null === $selected || $selected) {
            $onOrder = $db->fetchAllAssociative("SELECT l.product_id, SUM(CASE WHEN l.quantity > l.received_quantity THEN l.quantity - l.received_quantity ELSE 0 END) AS incoming FROM inv_purchase_order_line l JOIN inv_document d ON d.id = l.purchase_order_id WHERE l.removed_at IS NULL AND l.is_closed = 0 AND d.status IN ('pending_receipt','partially_received')".$incomingScope.' GROUP BY l.product_id', null !== $selected ? [array_keys($selected)] : [], null !== $selected ? [\Doctrine\DBAL\ArrayParameterType::INTEGER] : []);
            foreach ($onOrder as $row) {
                $incoming[(int) $row['product_id']] = (int) $row['incoming'];
            }
        }
        if ($db->createSchemaManager()->tablesExist(['inv_sales_order_line']) && (null === $selected || $selected)) {
            $scopeDemand = null !== $selected ? ' AND l.product_id IN (?)' : '';
            $demand = $db->fetchAllAssociative("SELECT l.product_id, SUM(CASE WHEN l.quantity > l.shipped_quantity + l.legacy_unshipped_quantity THEN l.quantity - l.shipped_quantity - l.legacy_unshipped_quantity ELSE 0 END) AS demand FROM inv_sales_order_line l JOIN inv_document d ON d.id=l.sales_order_id WHERE l.removed_at IS NULL AND l.is_closed=0 AND d.status IN ('pending_fulfillment','partially_fulfilled')".$scopeDemand.' GROUP BY l.product_id', null !== $selected ? [array_keys($selected)] : [], null !== $selected ? [\Doctrine\DBAL\ArrayParameterType::INTEGER] : []);
            foreach ($demand as $row) {
                $reserved[(int) $row['product_id']] = ($reserved[(int) $row['product_id']] ?? 0) + (int) $row['demand'];
            }
        }
        $params = $types = [];
        $scope = '';
        if (null !== $productIds) {
            $scope = ' AND t.product_id IN (?)';
            $params[] = $productIds;
            $types[] = \Doctrine\DBAL\ArrayParameterType::INTEGER;
        }
        foreach ($db->iterateAssociative("SELECT t.product_id, t.quantity FROM inv_trace_balance t JOIN inv_product_serial s ON s.product_id = t.product_id AND s.serial_number = t.serial WHERE t.quantity > 0 AND s.status IN ('reserved', 'damaged')".$scope.$suffix, $params, $types) as $hold) {
            $reserved[(int) $hold['product_id']] = ($reserved[(int) $hold['product_id']] ?? 0) + (int) $hold['quantity'];
        }

        return [$incoming, $reserved];
    }

    public function createDrafts(string $requestId, array $productIds, array $expected = [], array $vendorNumbers = []): array
    {
        foreach ($vendorNumbers as $key => &$value) {
            if (!preg_match('/^[1-9]\d*:[A-Z]{3}$/D', (string) $key)) {
                throw new UnprocessableEntityHttpException('Invalid vendor/currency group.');
            }
            $value = PurchaseOrderVendorNumber::normalize($value);
        }
        unset($value);
        ksort($vendorNumbers);
        sort($productIds);
        ksort($expected);
        if ($expected && (count($expected) !== count($productIds) || array_diff(array_keys($expected), $productIds))) {
            throw new UnprocessableEntityHttpException('A review fingerprint is required for each selected product.');
        }
        $hash = hash('sha256', json_encode($vendorNumbers ? [$productIds, $expected, $vendorNumbers] : [$productIds, $expected], JSON_THROW_ON_ERROR));

        return $this->transaction(function () use ($requestId, $productIds, $hash, $expected, $vendorNumbers) {
            // Reorder batches use the same product rows as stock writers; acquire them in one order.
            // Current locking reads make concurrent batches observe newly-created draft PO quantities.
            $suffix = $this->em->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
            $this->em->getConnection()->fetchFirstColumn('SELECT id FROM inv_product ORDER BY id'.$suffix);
            $existing = $this->em->find(ReorderBatch::class, $requestId, LockMode::PESSIMISTIC_WRITE);
            if ($existing) {
                if (!hash_equals($existing->requestHash, $hash)) {
                    throw new ConflictHttpException('Request ID was already used for different products.');
                }

                $result = $existing->result;
                foreach ($result['purchase_orders'] as &$po) {
                    unset($po['details']['approval_required'], $po['details']['approval_status'], $po['details']['approval_reason']);
                    $po['vendor_number'] = $this->inventory->get('purchase-orders', $po['id'])->vendorNumber;
                    $po['status'] = match ($po['status']) {
                        'draft', 'sent' => 'pending_receipt', 'partial' => 'partially_received', 'cancelled' => 'closed', default => $po['status'],
                    };
                }
                unset($po);

                return ProductIdentity::flatten($result);
            }
            $suggestions = array_column($this->suggestions(true, true, $productIds), null, 'id');
            $groups = [];
            foreach ($productIds as $id) {
                $row = $suggestions[$id] ?? throw new UnprocessableEntityHttpException('Product #'.$id.' no longer needs replenishment. Refresh suggestions.');
                if ($expected && (!isset($expected[$id]) || !hash_equals($row['fingerprint'], $expected[$id]))) {
                    throw new ConflictHttpException('Purchasing terms or quantities changed. Refresh and review the selection again.');
                }
                if (!$row['can_create_draft']) {
                    throw new UnprocessableEntityHttpException($row['name'].': '.$row['blocked_reason']);
                }
                $key = $row['supplier_id'].':'.$row['currency'];
                $groups[$key] ??= ['supplier_id' => $row['supplier_id'], 'currency' => $row['currency'], 'order_date' => (new \DateTimeImmutable())->format('Y-m-d'), 'notes' => 'Created from replenishment review.', 'items' => []];
                $groups[$key]['items'][] = array_filter(['product_id' => $row['product_id'], 'quantity' => $row['suggested_quantity'], 'unit_cost' => $row['unit_cost'], 'supplier_sku' => $row['supplier_sku']], static fn ($value) => null !== $value);
            }
            $orders = [];
            if (array_diff(array_keys($vendorNumbers), array_keys($groups))) {
                throw new UnprocessableEntityHttpException('Vendor # was provided for an unselected group.');
            }
            foreach ($groups as $key => $group) {
                $group['vendor_number'] = PurchaseOrderVendorNumber::normalize($vendorNumbers[$key] ?? null);
                $orders[] = $this->inventory->view($this->inventory->create('purchase-orders', $group));
            }
            $batch = new ReorderBatch($requestId, $hash);
            $batch->result = ['purchase_orders' => $orders];
            $this->em->persist($batch);

            return $batch->result;
        });
    }
}
