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

    public function postingLocation(Warehouse $warehouse): Location
    {
        /** @var EntityManagerInterface $em */
        $em = $this->registry->getManager();
        // Serialize first use across orders for the same location.
        $em->refresh($warehouse, LockMode::PESSIMISTIC_WRITE);
        if (!$warehouse->isActive) {
            throw new ConflictHttpException('The selected location is inactive.');
        }
        $db = $em->getConnection();
        $stockPoints = $db->fetchFirstColumn('SELECT DISTINCT l.id FROM inv_location l JOIN inv_balance b ON b.location_id=l.id WHERE l.warehouse_id=? AND b.quantity<>0', [$warehouse->id]);
        if (count($stockPoints) > 1) {
            throw new ConflictHttpException('Live stock at this location must be consolidated before processing location-only orders.');
        }
        $location = null;
        $pointId = $stockPoints[0] ?? $warehouse->details['stock_posting_location_id'] ?? null;
        if ($pointId) {
            $candidate = $em->find(Location::class, (int) $pointId);
            if ($candidate?->warehouse?->id === $warehouse->id) {
                $location = $candidate;
            }
        } else {
            $points = $em->getRepository(Location::class)->findBy(['warehouse' => $warehouse, 'parent' => null], ['id' => 'ASC'], 2);
            if (1 === count($points)) {
                $location = $points[0];
            }
        }
        if ($location) {
            if (!$location->isSelectable()) {
                throw new ConflictHttpException('The inventory posting point for this location is inactive.');
            }

            $warehouse->details['stock_posting_location_id'] = $location->id;

            return $location;
        }
        $location = new Location();
        $location->warehouse = $warehouse;
        $location->name = $warehouse->name;
        $location->code = 'WH-'.$warehouse->id.'-STOCK-'.bin2hex(random_bytes(4));
        $location->details = ['managed_stock_posting' => true];
        $em->persist($location);
        $em->flush();
        $warehouse->details['stock_posting_location_id'] = $location->id;

        return $location;
    }
}
