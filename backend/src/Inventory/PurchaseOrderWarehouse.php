<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Entity\Inventory\Document;
use App\Entity\Inventory\Location;
use App\Entity\Inventory\Warehouse;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final readonly class PurchaseOrderWarehouse
{
    public function __construct(private ManagerRegistry $registry)
    {
    }

    public function warehouse(Document $po): ?Warehouse
    {
        $em = $this->registry->getManager();
        if (!empty($po->details['warehouse_id'])) {
            return $em->find(Warehouse::class, $po->details['warehouse_id']);
        }

        // Existing POs can inherit the warehouse of their former receiving location.
        return !empty($po->details['location_id']) ? $em->find(Location::class, $po->details['location_id'])?->warehouse : null;
    }

    public function configuredBin(?Document $po, Warehouse $warehouse): ?Location
    {
        $explicit = $po?->details['receiving_bin_id'] ?? null;
        $id = $explicit ?? $warehouse->details['receiving_location_id'] ?? null;
        $bin = $id ? $this->registry->getManager()->find(Location::class, $id) : null;
        if ($explicit && $bin?->warehouse?->id !== $warehouse->id) {
            throw new ConflictHttpException('The receiving bin must belong to the purchase-order location.');
        }

        return $bin?->warehouse?->id === $warehouse->id ? $bin : null;
    }

    public function postingLocation(Warehouse $warehouse): Location
    {
        return $this->resolvePostingLocation($warehouse, null);
    }

    public function receivingLocation(Document $po): Location
    {
        $warehouse = $this->warehouse($po) ?? throw new ConflictHttpException('Select a location on the purchase order before receiving.');
        if (isset($po->details['stock_location_id'])) {
            return $this->postingLocation($warehouse);
        }

        return $this->resolvePostingLocation($warehouse, $po);
    }

    private function resolvePostingLocation(Warehouse $warehouse, ?Document $legacyOrder): Location
    {
        /** @var EntityManagerInterface $em */
        $em = $this->registry->getManager();
        // Serialize first use across orders for the same location.
        $em->refresh($warehouse, LockMode::PESSIMISTIC_WRITE);
        if (!$warehouse->isActive) {
            throw new ConflictHttpException('The selected location is inactive.');
        }
        $location = $this->configuredBin($legacyOrder, $warehouse);
        if (!$legacyOrder) {
            $db = $em->getConnection();
            $stockPoints = $db->fetchFirstColumn('SELECT DISTINCT l.id FROM inv_location l JOIN inv_balance b ON b.location_id=l.id WHERE l.warehouse_id=? AND b.quantity<>0', [$warehouse->id]);
            if (count($stockPoints) > 1) {
                throw new ConflictHttpException('Live stock at this location must be consolidated before processing location-only orders.');
            }
            if ($stockPoints) {
                $location = $em->find(Location::class, (int) $stockPoints[0]);
            } elseif (isset($warehouse->details['stock_posting_location_id'])) {
                $configured = $em->find(Location::class, $warehouse->details['stock_posting_location_id']);
                if ($configured?->warehouse?->id === $warehouse->id) {
                    $location = $configured;
                }
            }
        }
        if ($location) {
            if (!$location->isSelectable()) {
                throw new ConflictHttpException('The inventory posting point for this location is inactive.');
            }

            if (!$legacyOrder) {
                $warehouse->details['stock_posting_location_id'] = $location->id;
            }

            return $location;
        }
        $location = new Location();
        $location->warehouse = $warehouse;
        $location->name = $legacyOrder ? 'Receiving' : $warehouse->name;
        $location->code = 'WH-'.$warehouse->id.'-RECEIVING-'.bin2hex(random_bytes(4));
        $location->details = ['warehouse_receiving' => true];
        $em->persist($location);
        $em->flush();
        $warehouse->details[$legacyOrder ? 'receiving_location_id' : 'stock_posting_location_id'] = $location->id;

        return $location;
    }
}
