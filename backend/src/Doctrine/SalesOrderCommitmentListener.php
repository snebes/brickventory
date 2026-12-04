<?php

declare(strict_types=1);

namespace App\Doctrine;

use App\Entity\Inventory\Balance;
use App\Entity\Inventory\Document;
use App\Entity\Inventory\Location;
use App\Entity\Inventory\Product;
use App\Entity\Inventory\SalesOrder;
use App\Entity\Inventory\SalesOrderLine;
use App\Inventory\InventoryStockLedger;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;

#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class SalesOrderCommitmentListener
{
    private array $pairs = [];
    private array $reset = [];

    public function __construct(private readonly InventoryStockLedger $ledger)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $this->pairs = $this->reset = [];
        $em = $args->getObjectManager();
        if (!$em->getConnection()->isTransactionActive() || !$this->ledger->commitmentsActive()) {
            return;
        }
        $unit = $em->getUnitOfWork();
        $orderChanged = false;
        foreach ([...$unit->getScheduledEntityInsertions(), ...$unit->getScheduledEntityUpdates(), ...$unit->getScheduledEntityDeletions()] as $entity) {
            $changes = $unit->getEntityChangeSet($entity);
            if ($entity instanceof Balance) {
                // Only incoming stock creates additional capacity. Fulfillment
                // consumes its commitments before the updated order is flushed.
                if (($changes['quantity'][1] ?? 0) > ($changes['quantity'][0] ?? 0)) {
                    $this->add($entity->product, $entity->location);
                }
            } elseif ($entity instanceof SalesOrderLine) {
                $orderChanged = true;
                $this->add($entity->product, $entity->salesOrder->location);
                if (isset($changes['product'][0])) {
                    $this->add($changes['product'][0], $entity->salesOrder->location);
                    $oldLocation = $unit->getEntityChangeSet($entity->salesOrder)['location'][0] ?? null;
                    if ($oldLocation) {
                        $this->add($changes['product'][0], $oldLocation);
                    }
                    $this->reset[] = $entity;
                }
            } elseif ($entity instanceof SalesOrder && isset($changes['location'][0])) {
                $orderChanged = true;
                foreach ($em->getRepository(SalesOrderLine::class)->findBy(['salesOrder' => $entity]) as $line) {
                    $this->add($line->product, $changes['location'][0]);
                    $this->add($line->product, $entity->location);
                    $this->reset[] = $line;
                }
            } elseif ($entity instanceof Document && 'stock-transfers' === $entity->kind && ['prepared', 'cancelled'] === ($changes['status'] ?? null)) {
                $location = $em->getReference(Location::class, $entity->details['from_location_id']);
                foreach ($entity->items as $line) {
                    $this->add($em->getReference(Product::class, $line['product_variant_id'] ?? $line['product_id']), $location);
                }
            }
        }
        ksort($this->pairs);
        foreach ($this->pairs as [$product, $location]) {
            $em->lock($product, LockMode::PESSIMISTIC_WRITE);
            if ($orderChanged) {
                $this->ledger->commitments($product, $location, persist: true);
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $db = $args->getObjectManager()->getConnection();
        foreach ($this->reset as $line) {
            $db->update('inv_sales_order_line', ['committed_quantity' => 0], ['id' => $line->id]);
        }
        foreach ($this->pairs as [$product, $location]) {
            $this->ledger->commitments($product, $location, persist: true);
        }
        $this->pairs = $this->reset = [];
    }

    private function add(Product $product, Location $location): void
    {
        $this->pairs[$product->id.':'.$location->id] = [$product, $location];
    }
}
