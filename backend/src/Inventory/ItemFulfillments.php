<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Doctrine\SalesOrderStorage;
use App\Dto\Inventory\FulfillmentQuery;
use App\Entity\Inventory\Document;
use App\Entity\Inventory\ItemFulfillment;
use App\Entity\Inventory\ItemFulfillmentLine;
use App\Entity\Inventory\ItemFulfillmentPackage;
use App\Entity\Inventory\ItemFulfillmentRevision;
use App\Entity\Inventory\Location;
use App\Entity\Inventory\Product;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class ItemFulfillments
{
    use TransactionalInventory;

    public function __construct(private EntityManagerInterface $em, private ManagerRegistry $registry, private SalesOrderStorage $storage, private InventoryStockLedger $ledger)
    {
    }

    private function order(int $id, bool $lock = false): Document
    {
        $order = $this->em->getRepository(Document::class)->findOneBy(['id' => $id, 'kind' => 'orders']) ?? throw new NotFoundHttpException('Sales order not found.');
        if ($lock) {
            $this->em->refresh($order, LockMode::PESSIMISTIC_WRITE);
        } else {
            $this->em->refresh($order);
        }
        if (null === $order->salesOrderVersion()) {
            throw new ConflictHttpException('Sales order normalization is pending. Retry after migration.');
        }

        return $order;
    }

    public static function token(ItemFulfillment $record): string
    {
        return hash('sha256', 'if:'.$record->id.':'.$record->version.':'.SalesOrderWorkflow::token($record->salesOrder->document));
    }

    public function get(int $id): ItemFulfillment
    {
        $this->em = $this->registry->getManager();

        return $this->em->find(ItemFulfillment::class, $id) ?? throw new NotFoundHttpException('Item fulfillment not found.');
    }

    public function draft(int $orderId): array
    {
        $this->em = $this->registry->getManager();
        $order = $this->order($orderId);
        if (in_array($order->status, ['closed', 'cancelled'], true)) {
            throw new ConflictHttpException('This order is not open for fulfillment.');
        }
        $header = $this->storage->header($order, $this->em);
        $location = $header->location;
        if (!$location->isSelectable()) {
            throw new ConflictHttpException('The ship-from location is inactive.');
        }
        $items = [];
        foreach ($order->items as $line) {
            $remaining = $line['quantity'] - max($line['picked_quantity'] ?? 0, $line['shipped_quantity'] ?? 0);
            if (!empty($line['closed']) || $remaining <= 0) {
                continue;
            }
            $product = $this->em->getReference(Product::class, $line['product_id']);
            $available = max(0, ($this->ledger->balance($product, $location)?->quantity ?? 0) - $this->ledger->reserved($product, $location, $order->number)
                - $this->ownFulfillmentHolds($product, $location, $order->number));
            $items[] = ['id' => $line['id'], 'product_id' => $line['product_id'], 'sku' => $line['sku'] ?? $product->sku, 'name' => $line['name'] ?? $product->name, 'ordered_quantity' => $line['quantity'], 'shipped_quantity' => $line['shipped_quantity'] ?? 0, 'allocated_quantity' => $line['picked_quantity'] ?? 0, 'remaining_quantity' => $remaining, 'quantity' => $remaining, 'location_available_quantity' => $available];
        }

        return ['order_id' => $order->id, 'order_number' => $order->number, 'customer' => $header->customerName, 'customer_address' => $header->customerAddress, 'sales_channel' => $header->salesChannel?->name, 'channel_order_number' => $header->channelOrderNumber, 'location_id' => $location->warehouse?->id ?? $location->id, 'location' => $location->warehouse?->name ?? $location->name, 'warehouse' => $location->warehouse?->name, 'edit_token' => SalesOrderWorkflow::token($order), 'fulfillment_date' => date('Y-m-d'), 'items' => $items];
    }

    public function listing(FulfillmentQuery $query): array
    {
        $this->em = $this->registry->getManager();
        $qb = $this->em->getRepository(ItemFulfillment::class)->createQueryBuilder('f')->join('f.salesOrder', 's')->join('s.document', 'd')->leftJoin('f.carrier', 'carrier')->leftJoin('f.warehouse', 'warehouse')->addSelect('carrier', 'warehouse');
        if ($query->order_id) {
            $this->order($query->order_id);
        }
        if ($query->order_id) {
            $qb->andWhere('d.id = :id')->setParameter('id', $query->order_id);
        }
        if ($query->status) {
            $qb->andWhere('f.status = :status')->setParameter('status', $query->status);
        } else {
            $qb->andWhere("f.status <> 'voided'");
        }
        if (trim($query->search)) {
            $qb->andWhere('(LOWER(f.number) LIKE :q OR LOWER(d.number) LIKE :q OR LOWER(s.customerName) LIKE :q OR LOWER(s.channelOrderNumber) LIKE :q OR LOWER(carrier.name) LIKE :q OR LOWER(f.trackingNumber) LIKE :q)')->setParameter('q', '%'.mb_strtolower(trim($query->search)).'%');
        }
        $total = (int) (clone $qb)->select('COUNT(f.id)')->getQuery()->getSingleScalarResult();
        $records = $qb->orderBy('f.id', 'DESC')->setMaxResults($query->per_page)->setFirstResult(($query->page - 1) * $query->per_page)->getQuery()->getResult();

        return ['data' => array_map($this->view(...), $records), 'meta' => ['total' => $total, 'current_page' => $query->page, 'per_page' => $query->per_page]];
    }

    public function queue(FulfillmentQuery $query): array
    {
        $this->em = $this->registry->getManager();
        $db = $this->em->getConnection();
        $where = " WHERE d.status IN ('pending_fulfillment','partially_fulfilled') AND EXISTS (SELECT 1 FROM inv_sales_order_line l WHERE l.sales_order_id=d.id AND l.removed_at IS NULL AND l.is_closed=0 AND l.quantity>l.picked_quantity)";
        $params = [];
        if (trim($query->search)) {
            $where .= ' AND (LOWER(d.number) LIKE ? OR LOWER(s.customer_name) LIKE ? OR LOWER(s.channel_order_number) LIKE ?)';
            $params = array_fill(0, 3, '%'.mb_strtolower(trim($query->search)).'%');
        }
        $from = ' FROM inv_sales_order s JOIN inv_document d ON d.id=s.document_id JOIN inv_location loc ON loc.id=s.location_id LEFT JOIN inv_warehouse site ON site.id=loc.warehouse_id LEFT JOIN inv_sales_channel ch ON ch.id=s.sales_channel_id';
        $total = (int) $db->fetchOne('SELECT COUNT(*)'.$from.$where, $params);
        $rows = $db->fetchAllAssociative('SELECT d.id,d.number,d.status,s.customer_name AS customer,ch.name AS sales_channel,s.channel_order_number,COALESCE(site.name,loc.name) AS location,(SELECT SUM(CASE WHEN l.quantity>l.picked_quantity THEN l.quantity-l.picked_quantity ELSE 0 END) FROM inv_sales_order_line l WHERE l.sales_order_id=d.id AND l.removed_at IS NULL AND l.is_closed=0) AS remaining_quantity'.$from.$where.' ORDER BY d.id DESC LIMIT '.(int) $query->per_page.' OFFSET '.(int) (($query->page - 1) * $query->per_page), $params);
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['remaining_quantity'] = (int) $row['remaining_quantity'];
        }unset($row);

        return ['data' => $rows, 'meta' => ['total' => $total, 'current_page' => $query->page, 'per_page' => $query->per_page]];
    }

    public function view(ItemFulfillment $record): array
    {
        $order = $record->salesOrder->document;
        $source = array_column($order->items, null, 'id');
        $items = [];
        foreach ($this->storage->rows($this->em, ItemFulfillmentLine::class, ['fulfillment' => $record]) as $line) {
            if (!$line->removedAt && $line->quantity > 0) {
                $po = $source[$line->salesOrderLine->lineKey] ?? [];
                $items[] = ['id' => $line->salesOrderLine->lineKey, 'fulfillment_line_id' => $line->id, 'line_key' => $line->lineKey, 'product_id' => $line->product->id, 'sku' => $line->salesOrderLine->skuSnapshot, 'name' => $line->salesOrderLine->nameSnapshot, 'quantity' => $line->quantity, 'unit_rate' => null === $line->unitRate ? null : SalesOrderStorage::money($line->unitRate), 'ordered_quantity' => $po['quantity'] ?? $line->salesOrderLine->quantity, 'other_allocated_quantity' => max(0, ($po['picked_quantity'] ?? 0) - $line->quantity), 'serials' => $line->trackingDetails['serials'] ?? [], 'batch' => $line->trackingDetails['batch'] ?? ''];
            }
        }
        $history = array_map(static fn ($r) => array_intersect_key($r->payload, array_flip(['created_at', 'before', 'after', 'movement_ids', 'action'])), $this->storage->rows($this->em, ItemFulfillmentRevision::class, ['fulfillment' => $record]));
        $packages = array_map(static fn ($p) => ['id' => $p->id, 'tracking_number' => $p->trackingNumber, 'description' => $p->description, 'weight' => SalesOrderStorage::money($p->weight)], $this->storage->rows($this->em, ItemFulfillmentPackage::class, ['fulfillment' => $record]));

        return ['id' => $record->id, 'number' => $record->number, 'fulfillment_key' => $record->fulfillmentKey, 'status' => $record->status, 'order_id' => $order->id, 'order_number' => $order->number, 'customer' => $record->snapshot['customer_name'] ?? $record->salesOrder->customerName, 'sales_channel' => $record->salesOrder->salesChannel?->name, 'channel_order_number' => $record->salesOrder->channelOrderNumber, 'location_id' => $record->warehouse?->id ?? $record->location->id, 'location' => $record->warehouse?->name ?? $record->location->name, 'warehouse' => $record->warehouse?->name, 'fulfillment_date' => $record->fulfillmentDate?->format('Y-m-d'), 'picked_at' => $record->pickedAt?->format(DATE_ATOM), 'packed_at' => $record->packedAt?->format(DATE_ATOM), 'shipped_at' => $record->shippedAt?->format(DATE_ATOM), 'created_at' => $record->createdAt?->format(DATE_ATOM), 'carrier_id' => $record->carrier?->id, 'carrier' => $record->carrier?->name ?? '', 'tracking_number' => $record->trackingNumber, 'version' => $record->version, 'edit_token' => self::token($record), 'items' => $items, 'packages' => $packages, 'history' => $history, 'can_edit' => 'voided' !== $record->status, 'total_quantity' => array_sum(array_column($items, 'quantity'))];
    }

    public function create(int $orderId, array $data): ItemFulfillment
    {
        return $this->transaction(function () use ($orderId, $data) {
            $order = $this->order($orderId, true);
            $hash = $this->hash($data);
            $existing = $this->em->getRepository(ItemFulfillment::class)->findOneBy(['requestId' => $data['request_id']]);
            if ($existing) {
                if ($existing->salesOrder->document->id !== $orderId || !hash_equals($existing->requestHash, $hash)) {
                    throw new ConflictHttpException('This request ID was already used for another fulfillment.');
                }

                return $existing;
            }
            if (!hash_equals(SalesOrderWorkflow::token($order), $data['edit_token'])) {
                throw new ConflictHttpException('The sales order changed. Reload quantities before fulfilling.');
            }
            $this->checkOrder($order);
            $status = $data['status'] ?? 'shipped';
            if ('voided' === $status) {
                throw new UnprocessableEntityHttpException('A new fulfillment cannot be voided.');
            }
            if (empty($data['items']) || !array_is_list($data['items'])) {
                throw new UnprocessableEntityHttpException('Select at least one fulfillment line.');
            }
            $record = new ItemFulfillment();
            $record->salesOrder = $this->storage->header($order, $this->em);
            $record->location = $record->salesOrder->location;
            $record->warehouse = $record->location->warehouse;
            if (!$record->location->isSelectable()) {
                throw new ConflictHttpException('The ship-from location is inactive.');
            }
            $record->number = 'IF-'.strtoupper(bin2hex(random_bytes(8)));
            $record->createdAt = new \DateTimeImmutable();
            $record->requestId = $data['request_id'];
            $record->requestHash = $hash;
            $record->fulfillmentKey = (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(fulfillment_key),0)+1 FROM inv_item_fulfillment WHERE sales_order_id = ?', [$orderId]);
            $record->snapshot = ['customer_name' => $record->salesOrder->customerName, 'customer_address' => $record->salesOrder->customerAddress, 'order_number' => $order->number, 'currency' => $record->salesOrder->currencyCode];
            $this->metadata($record, $data);
            $this->em->persist($record);
            $map = array_column($order->items, null, 'id');
            $seen = [];
            $lines = [];
            $releasedChanges = [];
            foreach ($data['items'] as $i => $input) {
                if (!is_array($input) || array_diff(array_keys($input), ['id', 'quantity'])) {
                    throw new UnprocessableEntityHttpException('Unexpected fulfillment line fields.');
                }
                $key = $input['id'];
                if (isset($seen[$key]) || !isset($map[$key])) {
                    throw new UnprocessableEntityHttpException('Unknown or duplicate sales order line.');
                }$seen[$key] = true;
                $source = $map[$key];
                $quantity = $input['quantity'];
                if (!is_int($quantity) || $quantity < 0 || $quantity > 1000000000) {
                    throw new UnprocessableEntityHttpException('Enter nonnegative whole quantities.');
                }if (0 === $quantity) {
                    continue;
                }
                if (!empty($source['closed']) || $quantity > $source['quantity'] - max($source['picked_quantity'] ?? 0, $source['shipped_quantity'] ?? 0)) {
                    throw new UnprocessableEntityHttpException('Fulfillment exceeds the open order quantity.');
                }
                $line = new ItemFulfillmentLine();
                $line->fulfillment = $record;
                $line->salesOrder = $record->salesOrder;
                $line->salesOrderLine = $this->storage->line($order, $key, $this->em);
                $line->product = $line->salesOrderLine->product;
                $line->location = $record->location;
                $line->lineKey = $i + 1;
                $line->position = $i;
                $line->quantity = $quantity;
                $line->unitRate = $line->salesOrderLine->rate;
                $line->legacyQuantity = min($quantity, $this->legacyAvailable($order, $key));
                $releasedChanges[$key] = $line->legacyQuantity - $quantity;
                $this->validateStock($line, $quantity - $line->legacyQuantity, null, 'shipped' === $status);
                $this->em->persist($line);
                $lines[] = $line;
                // Each repeated product observes the preceding staged reservation in this transaction.
                $record->status = 'picked';
                $this->em->flush();
            }
            if (!$lines) {
                throw new UnprocessableEntityHttpException('Select a positive quantity.');
            }
            if ('shipped' === $status) {
                foreach ($lines as $line) {
                    $this->issue($line, $line->quantity - $line->legacyQuantity, $order);
                    $this->consumeLegacy($order, $line->salesOrderLine->lineKey, $line->legacyQuantity);
                }
            }
            $this->setStage($record, $status);
            $this->packages($record, $data);
            $this->em->flush();
            $this->recalculate($order, $releasedChanges);
            SalesOrderWorkflow::history($order, 'fulfillment_created', ['fulfillment_id' => $record->id, 'fulfillment_number' => $record->number, 'status' => $status]);

            return $record;
        });
    }

    public function update(int $id, array $data): ItemFulfillment
    {
        return $this->transaction(function () use ($id, $data) {
            $record = $this->em->find(ItemFulfillment::class, $id) ?? throw new NotFoundHttpException('Fulfillment not found.');
            $order = $this->order($record->salesOrder->document->id, true);
            $this->em->refresh($record, LockMode::PESSIMISTIC_WRITE);
            $hash = $this->hash($data);
            foreach ($this->storage->rows($this->em, ItemFulfillmentRevision::class, ['fulfillment' => $record], true) as $revision) {
                if ($revision->requestId === $data['request_id']) {
                    if (!hash_equals($revision->requestHash, $hash)) {
                        throw new ConflictHttpException('Correction request ID already used with different data.');
                    }

                    return $record;
                }
            }
            if (!hash_equals(self::token($record), $data['edit_token'])) {
                throw new ConflictHttpException('The fulfillment or sales order changed. Reload before saving.');
            }
            if ('voided' === $record->status) {
                throw new UnprocessableEntityHttpException('Voided fulfillments cannot be edited.');
            }
            $before = array_diff_key($this->view($record), array_flip(['history', 'edit_token']));
            $oldStatus = $record->status;
            $status = $data['status'] ?? $oldStatus;
            if ('shipped' === $oldStatus && !in_array($status, ['shipped', 'voided'], true)) {
                throw new UnprocessableEntityHttpException('A shipped fulfillment can be corrected or voided, not moved back to picking.');
            }
            if ('packed' === $oldStatus && 'picked' === $status) {
                throw new UnprocessableEntityHttpException('Packed fulfillments cannot move back to picked.');
            }
            $lines = $this->storage->rows($this->em, ItemFulfillmentLine::class, ['fulfillment' => $record], true);
            $input = null;
            if (isset($data['items'])) {
                if (!array_is_list($data['items'])) {
                    throw new UnprocessableEntityHttpException('Items must be a list.');
                }$input = [];
                foreach ($data['items'] as $row) {
                    if (!is_array($row) || array_diff(array_keys($row), ['id', 'quantity'])) {
                        throw new UnprocessableEntityHttpException('Unexpected fulfillment line fields.');
                    }
                    if (isset($input[$row['id']])) {
                        throw new UnprocessableEntityHttpException('Duplicate fulfillment line.');
                    }$input[$row['id']] = $row;
                }if (array_diff_key($input, array_fill_keys(array_map(static fn ($l) => $l->salesOrderLine->lineKey, $lines), true))) {
                    throw new UnprocessableEntityHttpException('Only existing fulfillment lines can be corrected.');
                }
            }
            if (null !== $input && !array_filter($input, static fn (array $row) => $row['quantity'] > 0)) {
                $status = 'voided';
            }
            if (in_array($oldStatus, ['picked', 'packed'], true) && in_array($status, ['shipped', 'voided'], true)) {
                $record->status = $status;
                $this->em->flush();
            }
            $source = array_column($order->items, null, 'id');
            $movementIds = [];
            $releasedChanges = [];
            foreach ($lines as $line) {
                $key = $line->salesOrderLine->lineKey;
                $old = $line->quantity;
                $quantity = 'voided' === $status ? 0 : (null === $input ? $old : ($input[$key]['quantity'] ?? 0));
                if (!is_int($quantity) || $quantity < 0 || $quantity > 1000000000) {
                    throw new UnprocessableEntityHttpException('Enter nonnegative whole quantities.');
                }
                $other = max(0, ($source[$key]['picked_quantity'] ?? 0) - $old);
                if ($quantity > $source[$key]['quantity'] - $other) {
                    throw new UnprocessableEntityHttpException('Fulfillment exceeds ordered quantity. Increase the order quantity first.');
                }
                if ('shipped' === $oldStatus && ($source[$key]['shipped_quantity'] ?? 0) + $quantity - $old < ($source[$key]['historical_restocked_quantity'] ?? 0)) {
                    throw new UnprocessableEntityHttpException('Shipped quantity cannot fall below the quantity already restocked.');
                }
                if ($line->removedAt && $quantity > 0) {
                    throw new UnprocessableEntityHttpException('Removed fulfillment rows cannot be re-added. Create another fulfillment.');
                }
                $delta = $quantity - $old;
                $oldLegacy = $line->legacyQuantity;
                if ('voided' === $status && 'shipped' === $oldStatus && $old > 0 && !empty($source[$key]['historical_restocked_quantity'])) {
                    throw new UnprocessableEntityHttpException('This order line has already been restocked. Deleting this fulfillment could restore the same stock twice.');
                }
                if ('shipped' === $oldStatus) {
                    if ($delta < 0) {
                        $movement = $this->ledger->move($line->product, $line->location, -$delta, 'return', $order->number, 'Correction of '.$record->number);
                        $movement->salesOrderLine = $line->salesOrderLine;
                        $movement->itemFulfillmentLine = $line;
                        if ('voided' === $status) {
                            $movement->details = array_intersect_key($line->trackingDetails, array_flip(['batch', 'serials', 'expires_at']));
                        }
                        $movementIds[] = $movement->id;
                        $line->legacyQuantity = min($line->legacyQuantity, $quantity);
                    } elseif ($delta > 0) {
                        $credit = min($delta, $this->legacyAvailable($order, $key));
                        $this->validateStock($line, $delta - $credit, $record, true);
                        $movement = $this->issue($line, $delta - $credit, $order);
                        if ($movement) {
                            $movementIds[] = $movement->id;
                        }$line->legacyQuantity += $credit;
                        $this->consumeLegacy($order, $key, $credit);
                    }
                } else {
                    $credit = min($quantity, $this->legacyAvailable($order, $key, $record));
                    $line->legacyQuantity = $credit;
                    $this->validateStock($line, $quantity - $credit, $record, 'shipped' === $status);
                    if ('shipped' === $status && $quantity > 0) {
                        $movement = $this->issue($line, $quantity - $credit, $order);
                        if ($movement) {
                            $movementIds[] = $movement->id;
                        }$this->consumeLegacy($order, $key, $credit);
                    }
                }
                if ('voided' === $status) {
                    $releasedChanges[$key] = 'shipped' === $oldStatus ? $old : $old - $oldLegacy;
                } elseif ($delta > 0) {
                    $releasedChanges[$key] = -max(0, $delta - max(0, $line->legacyQuantity - $oldLegacy));
                }
                $line->quantity = $quantity;
                $line->removedAt = $quantity > 0 ? null : new \DateTimeImmutable();
                if ('shipped' !== $oldStatus) {
                    $this->em->flush();
                }
            }
            if (!array_filter($lines, static fn ($l) => $l->quantity > 0)) {
                $status = 'voided';
            }
            $this->metadata($record, $data);
            $this->setStage($record, $status);
            ++$record->version;
            $this->packages($record, $data);
            $this->em->flush();
            $this->recalculate($order, $releasedChanges);
            $action = 'voided' === $status ? 'fulfillment_voided' : 'fulfillment_corrected';
            SalesOrderWorkflow::history($order, $action, ['fulfillment_id' => $record->id, 'fulfillment_number' => $record->number, 'status' => $status]);
            $revision = new ItemFulfillmentRevision();
            $revision->fulfillment = $record;
            $revision->version = $record->version;
            $revision->createdAt = new \DateTimeImmutable();
            $revision->requestId = $data['request_id'];
            $revision->requestHash = $hash;
            $revision->payload = ['action' => $action, 'created_at' => $revision->createdAt->format(DATE_ATOM), 'before' => $before, 'after' => ['status' => $record->status, 'items' => array_map(static fn ($l) => ['id' => $l->salesOrderLine->lineKey, 'quantity' => $l->quantity], $lines)], 'movement_ids' => $movementIds];
            $this->em->persist($revision);

            return $record;
        });
    }

    private function checkOrder(Document $order): void
    {
        if (in_array($order->status, ['closed', 'cancelled'], true)) {
            throw new UnprocessableEntityHttpException('Order is not open for fulfillment.');
        }if (!empty($order->details['approval_required']) && ($order->details['approval_status'] ?? 'pending') !== 'approved') {
            throw new UnprocessableEntityHttpException('Order requires approval.');
        }
    }

    private function hash(array $data): string
    {
        unset($data['edit_token'],$data['request_id']);
        $sort = function (array $v) use (&$sort): array {
            if (!array_is_list($v)) {
                ksort($v);
            }foreach ($v as &$x) {
                if (is_array($x)) {
                    $x = $sort($x);
                }
            }

            return $v;
        };

        return hash('sha256', json_encode($sort($data), JSON_THROW_ON_ERROR));
    }

    private function metadata(ItemFulfillment $f, array $data): void
    {
        if (isset($data['carrier_id'])) {
            $f->carrier = 0 === $data['carrier_id'] ? null : ($this->em->find(\App\Entity\Inventory\Carrier::class, $data['carrier_id']) ?? throw new UnprocessableEntityHttpException('Choose an existing carrier.'));
        } elseif (isset($data['carrier'])) {
            // Existing shipment endpoints accept a carrier name.
            $carrierId = CarrierDirectory::resolveName($this->em->getConnection(), $data['carrier']);
            $f->carrier = null === $carrierId ? null : $this->em->getReference(\App\Entity\Inventory\Carrier::class, $carrierId);
        }
        if (isset($data['tracking_number'])) {
            $f->trackingNumber = trim($data['tracking_number']);
        }
        if (isset($data['fulfillment_date'])) {
            $f->fulfillmentDate = new \DateTimeImmutable($data['fulfillment_date']);
        }if (!$f->id) {
            $f->fulfillmentDate ??= new \DateTimeImmutable(date('Y-m-d'));
        }$f->updatedAt = new \DateTimeImmutable();
    }

    private function setStage(ItemFulfillment $f, string $status): void
    {
        $now = new \DateTimeImmutable();
        if (in_array($status, ['picked', 'packed', 'shipped'], true)) {
            $f->pickedAt ??= $now;
        }if (in_array($status, ['packed', 'shipped'], true)) {
            $f->packedAt ??= $now;
        }if ('shipped' === $status) {
            $f->shippedAt ??= $now;
        }$f->status = $status;
    }

    private function packages(ItemFulfillment $f, array $data): void
    {
        if (!isset($data['packages'])) {
            return;
        }
        $rows = $this->storage->rows($this->em, ItemFulfillmentPackage::class, ['fulfillment' => $f]);
        $byKey = array_column($rows, null, 'packageKey');
        $input = $data['packages'];
        $usesPackageTracking = '' === $f->trackingNumber || $f->trackingNumber === ($byKey[1]->trackingNumber ?? null);
        if (!array_is_list($input)) {
            throw new UnprocessableEntityHttpException('Packages must be a list.');
        }
        foreach ($input as $i => $item) {
            $p = $byKey[$i + 1] ?? new ItemFulfillmentPackage();
            $p->fulfillment = $f;
            $p->packageKey = $i + 1;
            $p->trackingNumber = $item['tracking_number'];
            $p->description = $item['description'] ?? '';
            $p->weight = DecimalAmount::input($item['weight'] ?? '0');
            $this->em->persist($p);
            unset($byKey[$i + 1]);
        }
        foreach ($byKey as $p) {
            $this->em->remove($p);
        }
        if (!isset($data['tracking_number']) && $usesPackageTracking) {
            $f->trackingNumber = $input[0]['tracking_number'] ?? '';
        }
    }

    private function legacyAvailable(Document $order, int $key, ?ItemFulfillment $exclude = null): int
    {
        $source = array_column($order->items, null, 'id')[$key];
        $used = (int) $this->em->getConnection()->fetchOne("SELECT COALESCE(SUM(l.legacy_quantity),0) FROM inv_item_fulfillment_line l JOIN inv_item_fulfillment f ON f.id=l.fulfillment_id JOIN inv_sales_order_line s ON s.id=l.sales_order_line_id WHERE l.sales_order_id=? AND s.line_key=? AND f.status IN ('picked','packed') AND f.id <> ?", [$order->id, $key, $exclude?->id ?? 0]);

        return max(0, ($source['legacy_unshipped_quantity'] ?? 0) - $used);
    }

    private function consumeLegacy(Document $order, int $key, int $quantity): void
    {
        foreach ($order->items as &$line) {
            if ($line['id'] === $key) {
                $line['legacy_unshipped_quantity'] = max(0, ($line['legacy_unshipped_quantity'] ?? 0) - $quantity);
            }
        }unset($line);
    }

    private function validateStock(ItemFulfillmentLine $line, int $quantity, ?ItemFulfillment $exclude, bool $allowNegative = false): void
    {
        if ($quantity <= 0) {
            return;
        }$this->em->lock($line->product, LockMode::PESSIMISTIC_WRITE);
        $balance = $this->ledger->balance($line->product, $line->location);
        $orderNumber = $line->fulfillment->salesOrder->document->number;
        $otherReserved = $this->ledger->reserved($line->product, $line->location, $orderNumber);
        $reserved = $otherReserved + $this->ownFulfillmentHolds($line->product, $line->location, $orderNumber, $exclude ? $line->id : null);
        if (!$allowNegative && $this->ledger->commitmentsActive()) {
            // A pick on one line must leave stock already committed to sibling lines.
            foreach ($this->ledger->commitments($line->product, $line->location) as $id => $commitment) {
                if ($id !== $line->salesOrderLine->id && $commitment['order_number'] === $orderNumber) {
                    $reserved += $commitment['quantity'];
                }
            }
            foreach ($this->ledger->fulfillmentHolds($line->product, $line->location) as $hold) {
                if ($hold['order_number'] === $orderNumber && (int) $hold['sales_order_line_id'] !== $line->salesOrderLine->id) {
                    $reserved -= (int) $hold['quantity'] - (int) $hold['legacy_quantity'];
                }
            }
        }
        $allowNegative = $allowNegative && 0 === $otherReserved
            && 0 === $this->ownFulfillmentHolds($line->product, $line->location, $orderNumber, excludeFulfillment: $line->fulfillment->id) && 'none' === ($line->product->details['tracking'] ?? $line->product->parent?->details['tracking'] ?? 'none');
        if (!$allowNegative && $quantity > ($balance?->quantity ?? 0) - $reserved) {
            throw new UnprocessableEntityHttpException('Insufficient unreserved stock for '.$line->product->sku.'.');
        }
    }

    private function ownFulfillmentHolds(Product $product, Location $location, string $orderNumber, ?int $excludeLine = null, ?int $excludeFulfillment = null): int
    {
        $quantity = 0;
        foreach ($this->ledger->fulfillmentHolds($product, $location) as $hold) {
            if ($hold['order_number'] === $orderNumber && (int) $hold['id'] !== $excludeLine && (int) $hold['fulfillment_id'] !== $excludeFulfillment) {
                $quantity += (int) $hold['quantity'] - (int) $hold['legacy_quantity'];
            }
        }

        return $quantity;
    }

    private function issue(ItemFulfillmentLine $line, int $quantity, Document $order): ?\App\Entity\Inventory\Movement
    {
        if ($quantity <= 0) {
            return null;
        }
        $movement = $this->ledger->move($line->product, $line->location, -$quantity, 'sale', $order->number, 'Item fulfillment '.$line->fulfillment->number, allowNegative: true);
        $this->ledger->consumeCommitment($line, $quantity);
        $movement->salesOrderLine = $line->salesOrderLine;
        $movement->itemFulfillmentLine = $line;

        return $movement;
    }

    public function recalculate(Document $order, array $releasedChanges = []): void
    {
        $counts = $this->em->getConnection()->fetchAllAssociative("SELECT l.line_key, SUM(CASE WHEN f.status IN ('picked','packed','shipped') THEN fl.quantity ELSE 0 END) AS picked, SUM(CASE WHEN f.status IN ('packed','shipped') THEN fl.quantity ELSE 0 END) AS packed, SUM(CASE WHEN f.status='shipped' THEN fl.quantity ELSE 0 END) AS shipped FROM inv_sales_order_line l LEFT JOIN inv_item_fulfillment_line fl ON fl.sales_order_line_id=l.id LEFT JOIN inv_item_fulfillment f ON f.id=fl.fulfillment_id WHERE l.sales_order_id=? GROUP BY l.line_key", [$order->id]);
        $byKey = array_column($counts, null, 'line_key');
        foreach ($order->items as &$line) {
            $row = $byKey[$line['id']] ?? [];
            $previous = $line['shipped_quantity'] ?? 0;
            $line['picked_quantity'] = (int) ($row['picked'] ?? 0);
            $line['packed_quantity'] = (int) ($row['packed'] ?? 0);
            $line['shipped_quantity'] = (int) ($row['shipped'] ?? 0);
            $line['released_quantity'] = max(0, min(
                ($line['released_quantity'] ?? 0) + ($releasedChanges[$line['id']] ?? 0),
                $line['quantity'] - $line['picked_quantity'] - ($line['legacy_unshipped_quantity'] ?? 0),
            ));
            if ($line['shipped_quantity'] < $previous) {
                unset($line['closed']);
            }
        }unset($line);
        $groups = [];
        foreach ($this->em->getConnection()->fetchAllAssociative('SELECT fl.*, l.line_key AS source_key FROM inv_item_fulfillment_line fl JOIN inv_sales_order_line l ON l.id=fl.sales_order_line_id WHERE fl.sales_order_id=? ORDER BY fl.fulfillment_id,fl.position,fl.id', [$order->id]) as $r) {
            if ($r['quantity'] <= 0 || $r['removed_at']) {
                continue;
            }$trace = json_decode($r['tracking_details'], true, flags: JSON_THROW_ON_ERROR);
            $groups[$r['fulfillment_id']][] = $trace + ['id' => (int) $r['source_key'], 'quantity' => (int) $r['quantity']];
        }
        $order->details['shipments'] = [];
        foreach ($this->em->getConnection()->fetchAllAssociative('SELECT f.*, c.name AS carrier FROM inv_item_fulfillment f LEFT JOIN inv_carrier c ON c.id=f.carrier_id WHERE f.sales_order_id=? ORDER BY f.fulfillment_key', [$order->id]) as $f) {
            $order->details['shipments'][] = ['fulfillment_id' => (int) $f['id'], 'fulfillment_key' => (int) $f['fulfillment_key'], 'number' => $f['number'], 'status' => $f['status'], 'items' => $groups[$f['id']] ?? [], 'carrier' => $f['carrier'] ?? '', 'tracking_number' => $f['tracking_number'], 'created_at' => $f['created_at'] ? (new \DateTimeImmutable($f['created_at']))->format(DATE_ATOM) : null];
        }
        if ('cancelled' !== $order->status) {
            $order->status = SalesOrderWorkflow::status($order->items);
        }
    }
}
