<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Inventory;

use App\Entity\Inventory\Balance;
use App\Entity\Inventory\Document;
use App\Entity\Inventory\ItemFulfillmentLine;
use App\Entity\Inventory\Location;
use App\Entity\Inventory\Movement;
use App\Entity\Inventory\Product;
use App\Entity\Inventory\ProductSerial;
use App\Entity\Inventory\TraceBalance;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class InventoryStockLedger
{
    private \WeakMap $fulfillmentSchemas;
    private \WeakMap $commitmentSchemas;

    public function __construct(private ManagerRegistry $registry)
    {
        $this->fulfillmentSchemas = new \WeakMap();
        $this->commitmentSchemas = new \WeakMap();
    }

    private function currentQuery(string $class, array $criteria): \Doctrine\ORM\Query
    {
        $qb = $this->registry->getManager()->getRepository($class)->createQueryBuilder('record');
        foreach ($criteria as $field => $value) {
            $qb->andWhere('record.'.$field.' = :'.$field)->setParameter($field, $value);
        }
        $query = $qb->getQuery();
        if ($this->registry->getConnection()->isTransactionActive()) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        return $query;
    }

    public function balance(Product $product, Location $location): ?Balance
    {
        return $this->currentQuery(Balance::class, ['product' => $product, 'location' => $location])->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true)->getOneOrNullResult();
    }

    public function latestMovement(Product $product, Location $location): int
    {
        $query = $this->currentQuery(Movement::class, ['product' => $product, 'location' => $location]);
        $query->setDQL($query->getDQL().' ORDER BY record.id DESC')->setMaxResults(1);
        $rows = $query->getArrayResult();

        return $rows[0]['id'] ?? 0;
    }

    public function move(Product $product, Location $location, int $quantity, string $type, string $reference, string $reason = '', bool $allowNegative = false): Movement
    {
        // Lock the existing product before looking up a possibly new balance row.
        // This also serializes simultaneous first receipts into the same bin.
        $this->registry->getManager()->lock($product, LockMode::PESSIMISTIC_WRITE);
        $balance = $this->balance($product, $location);
        if (!$balance) {
            $balance = new Balance();
            $balance->product = $product;
            $balance->location = $location;
            $this->registry->getManager()->persist($balance);
        } else {
            $this->registry->getManager()->refresh($balance, LockMode::PESSIMISTIC_WRITE);
        }
        $before = $balance->quantity;
        $allowNegative = $allowNegative && 'sale' === $type && 'none' === ($product->details['tracking'] ?? $product->parent?->details['tracking'] ?? 'none');
        $reserved = $quantity < 0 ? $this->reserved($product, $location, $reference) : 0;
        if ($quantity < 0 && (!$allowNegative || $reserved > 0) && -$quantity > $before - $reserved) {
            $this->invalid('Insufficient available stock for '.$product->sku.'.');
        }
        if (!$allowNegative && $quantity < 0 && $quantity < -$before) {
            $this->invalid('Insufficient stock for '.$product->sku.'.');
        }
        if ($before + $quantity > 2147483647 || $before + $quantity < -2147483648) {
            $this->invalid('Stock exceeds the supported quantity.');
        }
        $balance->quantity += $quantity;
        $movement = new Movement();
        $movement->product = $product;
        $movement->location = $location;
        $movement->quantity = $quantity;
        $movement->quantityBefore = $before;
        $movement->quantityAfter = $balance->quantity;
        $movement->type = $type;
        $movement->reference = $reference;
        $movement->reason = $reason;
        $this->registry->getManager()->persist($movement);
        // Make repeated lines in this transaction observe their preceding movement.
        $this->registry->getManager()->flush();

        return $movement;
    }

    public function fulfillmentHolds(Product $product, ?Location $location = null, string $exclude = ''): array
    {
        $db = $this->registry->getConnection();
        if (!isset($this->fulfillmentSchemas[$db])) {
            $this->fulfillmentSchemas[$db] = $db->createSchemaManager()->tablesExist(['inv_item_fulfillment_line']);
        }
        if (!$this->fulfillmentSchemas[$db]) {
            return [];
        }
        $suffix = $this->lockingSuffix();

        return $db->fetchAllAssociative('SELECT l.*, f.number AS fulfillment_number, d.number AS order_number FROM inv_item_fulfillment_line l JOIN inv_item_fulfillment f ON f.id=l.fulfillment_id JOIN inv_document d ON d.id=f.sales_order_id WHERE l.product_id=? AND '.(null === $location ? '1=1' : 'l.location_id='.(int) $location->id)." AND l.removed_at IS NULL AND f.status IN ('picked','packed') AND d.number <> ?".$suffix, [$product->id, $exclude]);
    }

    public function reserved(Product $product, Location $location, string $exclude = ''): int
    {
        $quantity = $this->otherHolds($product, $location, $exclude);
        if ($this->commitmentsActive()) {
            foreach ($this->commitments($product, $location, otherHolds: '' === $exclude ? $quantity : null) as $line) {
                if ($line['order_number'] !== $exclude) {
                    $quantity += $line['quantity'];
                }
            }

            return $quantity;
        }

        foreach ($this->fulfillmentHolds($product, $location, $exclude) as $hold) {
            $quantity += (int) $hold['quantity'] - (int) $hold['legacy_quantity'];
        }

        return $quantity;
    }

    public function commitmentsActive(): bool
    {
        $db = $this->registry->getConnection();

        return $this->commitmentSchemas[$db] ??= (
            $db->createSchemaManager()->tablesExist(['inv_sales_order_line'])
            && $db->createSchemaManager()->introspectTableByUnquotedName('inv_sales_order_line')->hasColumn('committed_quantity')
        );
    }

    public function commitments(Product $product, Location $location, bool $persist = false, ?int $otherHolds = null): array
    {
        if (!$this->commitmentsActive()) {
            return [];
        }

        $db = $this->registry->getConnection();
        $suffix = $this->lockingSuffix();
        $rows = $db->fetchAllAssociative("SELECT l.id, l.line_key, l.quantity, l.shipped_quantity, l.legacy_unshipped_quantity, l.released_quantity, l.committed_quantity, d.number, d.status, l.is_closed, l.removed_at
            FROM inv_sales_order_line l JOIN inv_sales_order s ON s.document_id=l.sales_order_id JOIN inv_document d ON d.id=s.document_id
            WHERE l.product_id=? AND s.location_id=? AND (l.committed_quantity>0 OR (l.removed_at IS NULL AND l.is_closed=0 AND d.status IN ('pending_fulfillment','partially_fulfilled')))
            ORDER BY l.id".$suffix, [$product->id, $location->id]);
        if (!$rows) {
            return [];
        }

        $picked = [];
        foreach ($this->fulfillmentHolds($product, $location) as $hold) {
            $id = $hold['sales_order_line_id'];
            $picked[$id] = ($picked[$id] ?? 0) + (int) $hold['quantity'] - (int) $hold['legacy_quantity'];
        }
        $free = (int) $db->fetchOne('SELECT quantity FROM inv_balance WHERE product_id=? AND location_id=?'.$suffix, [$product->id, $location->id])
            - ($otherHolds ?? $this->otherHolds($product, $location)) - array_sum($picked);

        // Keep existing commitments before assigning any newly available stock.
        $lines = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $staged = $picked[$id] ?? 0;
            $open = !$row['removed_at'] && !$row['is_closed'] && in_array($row['status'], ['pending_fulfillment', 'partially_fulfilled'], true);
            $demand = $open ? max($staged, $row['quantity'] - $row['shipped_quantity'] - $row['legacy_unshipped_quantity'] - $row['released_quantity']) : $staged;
            $quantity = max($staged, min($demand, (int) $row['committed_quantity']));
            $free -= $quantity - $staged;
            $lines[$id] = ['line_key' => (int) $row['line_key'], 'order_number' => $row['number'], 'quantity' => $quantity, 'demand' => $demand, 'stored' => (int) $row['committed_quantity']];
        }
        foreach ($lines as $id => &$line) {
            $added = min(max(0, $free), $line['demand'] - $line['quantity']);
            $line['quantity'] += $added;
            $free -= $added;
            if ($persist && $line['quantity'] !== $line['stored']) {
                $db->update('inv_sales_order_line', ['committed_quantity' => $line['quantity']], ['id' => $id]);
            }
        }

        return $lines;
    }

    public function consumeCommitment(ItemFulfillmentLine $line, int $quantity): void
    {
        if (!$this->commitmentsActive()) {
            return;
        }

        $db = $this->registry->getConnection();
        $rows = $db->fetchAllAssociative(
            'SELECT id, committed_quantity FROM inv_sales_order_line
            WHERE sales_order_id=? AND product_id=? AND committed_quantity>0
            ORDER BY CASE WHEN id=? THEN 0 ELSE 1 END, id DESC'.$this->lockingSuffix(),
            [$line->salesOrder->document->id, $line->product->id, $line->salesOrderLine->id],
        );
        foreach ($rows as $row) {
            $used = min($quantity, (int) $row['committed_quantity']);
            $db->update('inv_sales_order_line', ['committed_quantity' => $row['committed_quantity'] - $used], ['id' => $row['id']]);
            $quantity -= $used;
            if (0 === $quantity) {
                break;
            }
        }
    }

    private function otherHolds(Product $product, Location $location, string $exclude = ''): int
    {
        $quantity = 0;
        foreach ($this->currentQuery(Document::class, ['kind' => 'stock-transfers', 'status' => 'prepared'])->getResult() as $transfer) {
            $transfer = get_object_vars($transfer);
            if ($transfer['number'] === $exclude || $transfer['details']['from_location_id'] !== $location->id) {
                continue;
            }
            foreach ($transfer['items'] as $line) {
                if (($line['product_variant_id'] ?? $line['product_id']) === $product->id) {
                    $quantity += $line['quantity'];
                }
            }
        }

        // Preserve holds on archived stock until they are explicitly reconciled.
        foreach ($this->currentQuery(TraceBalance::class, ['product' => $product, 'location' => $location, 'quantity' => 1])->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true)->getResult() as $trace) {
            if ('' === $trace->serial) {
                continue;
            }
            $registration = $this->currentQuery(ProductSerial::class, ['product' => $product, 'serialNumber' => $trace->serial])->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true)->getOneOrNullResult();
            if ($registration && in_array($registration->status, ['reserved', 'damaged'], true)) {
                ++$quantity;
            }
        }

        return $quantity;
    }

    private function lockingSuffix(): string
    {
        $db = $this->registry->getConnection();

        return $db->isTransactionActive() && $db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform ? ' FOR UPDATE' : '';
    }

    private function invalid(string $message): never
    {
        throw new UnprocessableEntityHttpException($message);
    }
}
