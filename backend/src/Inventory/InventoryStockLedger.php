<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Inventory;

use App\Entity\Inventory\Balance;
use App\Entity\Inventory\Document;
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

    public function __construct(private ManagerRegistry $registry)
    {
        $this->fulfillmentSchemas = new \WeakMap();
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
        if (!$allowNegative && $quantity < 0 && -$quantity > $before - $this->reserved($product, $location, $reference)) {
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
        $suffix = $db->isTransactionActive() && $db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform ? ' FOR UPDATE' : '';

        return $db->fetchAllAssociative('SELECT l.*, f.number AS fulfillment_number, d.number AS order_number FROM inv_item_fulfillment_line l JOIN inv_item_fulfillment f ON f.id=l.fulfillment_id JOIN inv_document d ON d.id=f.sales_order_id WHERE l.product_id=? AND '.(null === $location ? '1=1' : 'l.location_id='.(int) $location->id)." AND l.removed_at IS NULL AND f.status IN ('picked','packed') AND d.number <> ?".$suffix, [$product->id, $exclude]);
    }

    public function reserved(Product $product, Location $location, string $exclude = ''): int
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

        foreach ($this->fulfillmentHolds($product, $location, $exclude) as $hold) {
            $quantity += (int) $hold['quantity'] - (int) $hold['legacy_quantity'];
        }

        return $quantity;
    }

    private function invalid(string $message): never
    {
        throw new UnprocessableEntityHttpException($message);
    }
}
