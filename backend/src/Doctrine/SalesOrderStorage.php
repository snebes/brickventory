<?php

declare(strict_types=1);

namespace App\Doctrine;

use App\Entity\Inventory\Document;
use App\Entity\Inventory\ItemFulfillment;
use App\Entity\Inventory\Location;
use App\Entity\Inventory\Product;
use App\Entity\Inventory\SalesOrder;
use App\Entity\Inventory\SalesOrderEvent;
use App\Entity\Inventory\SalesOrderLine;
use App\Entity\Inventory\SalesOrderPayment;
use App\Inventory\DecimalAmount;
use App\Inventory\DocumentTotals;
use Brick\Math\BigDecimal;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Query;

/** Compatibility view over relational sales documents; inventory posting belongs to fulfillment. */
#[AsDoctrineListener(event: Events::postLoad)]
#[AsDoctrineListener(event: Events::preFlush)]
#[AsDoctrineListener(event: Events::onClear)]
final class SalesOrderStorage
{
    private \WeakMap $states;
    private \WeakMap $headers;
    private \WeakMap $lines;
    private ?bool $installed = null;

    public function __construct(private EntityManagerInterface $em, private DocumentTotals $totals)
    {
        $this->onClear();
    }

    public function onClear(): void
    {
        $this->states = new \WeakMap();
        $this->headers = new \WeakMap();
        $this->lines = new \WeakMap();
    }

    public function active(?EntityManagerInterface $em = null): bool
    {
        return $this->installed ??= ($em ?? $this->em)->getConnection()->createSchemaManager()->tablesExist(['inv_sales_order']);
    }

    public function rows(EntityManagerInterface $em, string $class, array $criteria, bool $refresh = false): array
    {
        $qb = $em->getRepository($class)->createQueryBuilder('r');
        foreach ($criteria as $key => $value) {
            $qb->andWhere('r.'.$key.' = :'.$key)->setParameter($key, $value);
        }
        $q = $qb->orderBy('r.id', 'ASC')->getQuery();
        if ($refresh) {
            $q->setHint(Query::HINT_REFRESH, true);
        }
        if ($em->getConnection()->isTransactionActive()) {
            $q->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        return $q->getResult();
    }

    public function header(Document $order, EntityManagerInterface $em, bool $refresh = false): ?SalesOrder
    {
        if (!$refresh && isset($this->headers[$order])) {
            return $this->headers[$order];
        }
        if (!$order->id) {
            return null;
        }
        $q = $em->createQuery('SELECT h FROM App\Entity\Inventory\SalesOrder h WHERE h.document = :order')->setParameter('order', $order);
        if ($refresh) {
            $q->setHint(Query::HINT_REFRESH, true);
        }
        if ($em->getConnection()->isTransactionActive()) {
            $q->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }
        $header = $q->getOneOrNullResult();
        if ($header) {
            $this->headers[$order] = $header;
        }

        return $header;
    }

    public function line(Document $order, int $key, EntityManagerInterface $em): SalesOrderLine
    {
        if (!isset($this->lines[$order])) {
            $header = $this->header($order, $em) ?? throw new \RuntimeException('Sales order has not been normalized.');
            $this->lines[$order] = array_column($this->rows($em, SalesOrderLine::class, ['salesOrder' => $header]), null, 'lineKey');
        }

        return $this->lines[$order][$key] ?? throw new \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException('Unknown sales order line.');
    }

    public function postLoad(PostLoadEventArgs $args): void
    {
        $order = $args->getObject();
        if (!$order instanceof Document || 'orders' !== $order->kind) {
            return;
        }
        $em = $args->getObjectManager();
        $order->loadLegacyState();
        if (!$this->active($em)) {
            return;
        }
        $h = $this->header($order, $em, true);
        if (!$h) {
            return;
        } // Transitional legacy record: backfill owns conversion.
        $order->customer = $h->customer;
        $order->setSalesOrderVersion($h->version);
        $details = $h->extraDetails;
        $fields = $details['_fields'] ?? [];
        unset($details['_fields']);
        $values = ['customer_id' => $h->customer?->id, 'customer_name' => $h->customerName, 'customer_email' => $h->customerEmail, 'customer_address' => $h->customerAddress, 'customer_reference' => $h->customerReference, 'location_id' => $h->location->id, 'currency' => $h->currencyCode, 'order_date' => $h->orderDate?->format('Y-m-d'), 'expected_ship_date' => $h->expectedShipDate?->format('Y-m-d'), 'payment_terms' => $h->paymentTerms, 'notes' => $h->memo, 'tax' => self::money($h->taxAmount), 'shipping' => self::money($h->shippingAmount), 'discount_type' => $h->discountType, 'discount_value' => self::money($h->discountValue)];
        foreach ($fields as $field) {
            if (array_key_exists($field, $values)) {
                $details[$field] = $values[$field];
            }
        }
        $details['customer_name'] = $h->customerName;
        $details['customer_email'] = $h->customerEmail;
        $details['customer_address'] = $h->customerAddress;
        $details['location_id'] = $h->location->id;
        $details['next_line_id'] = $h->nextLineKey;
        $details['stock_mode'] = $h->stockMode;
        $rows = $this->rows($em, SalesOrderLine::class, ['salesOrder' => $h], true);
        usort($rows, static fn ($a, $b) => [$a->position, $a->id] <=> [$b->position, $b->id]);
        $this->lines[$order] = array_column($rows, null, 'lineKey');
        $order->items = [];
        foreach ($rows as $line) {
            if (!$line->removedAt) {
                $item = $line->trackingDetails + ['id' => $line->lineKey, 'product_id' => $line->product->id, 'sku' => $line->skuSnapshot, 'name' => $line->nameSnapshot, 'quantity' => $line->quantity, 'unit_price' => self::money($line->rate), 'tax' => self::money($line->taxAmount), 'discount_type' => $line->discountType, 'discount_value' => self::money($line->discountValue), 'picked_quantity' => $line->pickedQuantity, 'packed_quantity' => $line->packedQuantity, 'shipped_quantity' => $line->shippedQuantity, 'returned_quantity' => $line->returnedQuantity, 'legacy_unshipped_quantity' => $line->legacyUnshippedQuantity];
                if ($line->isClosed) {
                    $item['closed'] = true;
                }
                $order->items[] = $item;
            }
        }
        foreach ($this->rows($em, SalesOrderPayment::class, ['salesOrder' => $h], true) as $payment) {
            $details['payments'][] = ['id' => $payment->sequence + 1, 'type' => $payment->type, 'amount' => self::money($payment->amount), 'method' => $payment->method, 'reference' => $payment->reference, 'notes' => $payment->notes, 'created_at' => $payment->createdAt?->format(DATE_ATOM)];
        }
        foreach ($this->rows($em, SalesOrderEvent::class, ['salesOrder' => $h], true) as $event) {
            $details[$event->category][] = $event->payload;
        }
        // Bounded to this order, with one query for all fulfillment lines. No global shipment scan.
        $db = $em->getConnection();
        $suffix = $db->isTransactionActive() && $db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform ? ' FOR UPDATE' : '';
        $fulfillments = $db->fetchAllAssociative('SELECT * FROM inv_item_fulfillment WHERE sales_order_id = ? ORDER BY fulfillment_key'.$suffix, [$order->id]);
        $grouped = [];
        if ($fulfillments) {
            foreach ($db->fetchAllAssociative('SELECT f.*, l.line_key AS source_key FROM inv_item_fulfillment_line f JOIN inv_sales_order_line l ON l.id = f.sales_order_line_id WHERE f.sales_order_id = ? ORDER BY f.fulfillment_id, f.position, f.id'.$suffix, [$order->id]) as $line) {
                if ($line['quantity'] <= 0 || $line['removed_at']) {
                    continue;
                }
                $trace = json_decode($line['tracking_details'], true, flags: JSON_THROW_ON_ERROR);
                $grouped[$line['fulfillment_id']][] = $trace + ['id' => (int) $line['source_key'], 'quantity' => (int) $line['quantity']];
            }
        }
        foreach ($fulfillments as $f) {
            $details['shipments'][] = ['fulfillment_id' => (int) $f['id'], 'fulfillment_key' => (int) $f['fulfillment_key'], 'number' => $f['number'], 'status' => $f['status'], 'items' => $grouped[$f['id']] ?? [], 'carrier' => $f['carrier'], 'tracking_number' => $f['tracking_number'], 'created_at' => $f['created_at'] ? (new \DateTimeImmutable($f['created_at']))->format(DATE_ATOM) : null];
        }
        $order->details = $details;
        $this->states[$order] = $this->fingerprint($order);
    }

    public function preFlush(PreFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $orders = [];
        foreach ($em->getUnitOfWork()->getIdentityMap()[Document::class] ?? [] as $order) {
            $orders[spl_object_id($order)] = $order;
        }
        foreach ($em->getUnitOfWork()->getScheduledEntityInsertions() as $order) {
            if ($order instanceof Document) {
                $orders[spl_object_id($order)] = $order;
            }
        }
        foreach ($orders as $order) {
            if ('orders' === $order->kind && !$em->getUnitOfWork()->isScheduledForDelete($order)) {
                if (!$this->active($em)) {
                    $order->saveLegacyState();
                    continue;
                }
                if (($this->states[$order] ?? null) !== $this->fingerprint($order)) {
                    $this->save($order, $em);
                }
            }
        }
    }

    public function save(Document $order, EntityManagerInterface $em): void
    {
        $h = $this->header($order, $em);
        $new = !$h;
        if (!$h) {
            $h = new SalesOrder();
            $h->document = $order;
            $this->headers[$order] = $h;
            $em->persist($h);
        }
        $h->customer = $order->customer;
        $h->location = $em->getReference(Location::class, $order->details['location_id']);
        $h->customerName = $order->details['customer_name'] ?? $order->customer?->name ?? '';
        $h->customerEmail = $order->details['customer_email'] ?? $order->customer?->email ?? '';
        $h->customerAddress = $order->details['customer_address'] ?? $order->customer?->details['shipping_address'] ?? '';
        $h->customerReference = $order->details['customer_reference'] ?? '';
        $h->currencyCode = $order->details['currency'] ?? null;
        $h->memo = $order->details['notes'] ?? '';
        $h->paymentTerms = $order->details['payment_terms'] ?? '';
        $h->orderDate = !empty($order->details['order_date']) ? new \DateTimeImmutable($order->details['order_date']) : $order->createdAt->setTime(0, 0);
        $h->expectedShipDate = !empty($order->details['expected_ship_date']) ? new \DateTimeImmutable($order->details['expected_ship_date']) : null;
        $h->stockMode = $order->details['stock_mode'] ?? $h->stockMode;
        foreach (['taxAmount' => 'tax', 'shippingAmount' => 'shipping', 'discountValue' => 'discount_value'] as $prop => $key) {
            $h->$prop = $order->details[$key] ?? '0';
        }
        $h->discountType = $order->details['discount_type'] ?? 'fixed';
        $totals = $this->totals->calculate($order->items, $order->details);
        foreach (['subtotal' => 'subtotal', 'discountTotal' => 'discount', 'taxTotal' => 'tax', 'total' => 'total'] as $prop => $key) {
            $h->$prop = $totals[$key];
        }
        $core = ['customer_id', 'customer_name', 'customer_email', 'customer_address', 'customer_reference', 'location_id', 'currency', 'order_date', 'expected_ship_date', 'payment_terms', 'notes', 'tax', 'shipping', 'discount_type', 'discount_value'];
        $h->extraDetails = array_diff_key($order->details, array_flip([...$core, 'next_line_id', 'stock_mode', 'shipments', 'payments', 'sales_history', 'storage_history']));
        $h->extraDetails['_fields'] = array_values(array_intersect(array_keys($order->details), $core));
        $h->nextLineKey = max($order->details['next_line_id'] ?? 1, max([0, ...array_column($order->items, 'id')]) + 1);
        if (!$new) {
            ++$h->version;
        }
        $h->updatedAt = new \DateTimeImmutable();
        $order->setSalesOrderVersion($h->version);
        $map = $this->lines[$order] ?? ($new ? [] : array_column($this->rows($em, SalesOrderLine::class, ['salesOrder' => $h]), null, 'lineKey'));
        $seen = [];
        $changes = [];
        foreach ($order->items as $position => $item) {
            $key = $item['id'];
            $seen[$key] = true;
            $line = $map[$key] ?? new SalesOrderLine();
            if (isset($map[$key]) && ($line->quantity !== $item['quantity'] || self::money($line->rate) !== self::money($item['unit_price']))) {
                $changes[] = ['line_id' => $key, 'before' => ['quantity' => $line->quantity, 'rate' => self::money($line->rate)], 'after' => ['quantity' => $item['quantity'], 'rate' => self::money($item['unit_price'])]];
            }
            $productId = $item['product_variant_id'] ?? $item['product_id'];
            $identityChanged = !isset($map[$key]) || $line->product->id !== $productId;
            $line->salesOrder = $h;
            $line->product = $em->getReference(Product::class, $productId);
            $line->lineKey = $key;
            $line->position = $position;
            if ($identityChanged) {
                $line->skuSnapshot = $line->product->sku;
                $line->nameSnapshot = $line->product->name;
            }
            $line->quantity = $item['quantity'];
            $line->rate = $item['unit_price'];
            $line->taxAmount = $item['tax'] ?? '0';
            $line->discountType = $item['discount_type'] ?? 'fixed';
            $line->discountValue = $item['discount_value'] ?? '0';
            $line->amount = DecimalAmount::value(BigDecimal::of($line->rate)->multipliedBy($line->quantity));
            foreach (['pickedQuantity' => 'picked_quantity', 'packedQuantity' => 'packed_quantity', 'shippedQuantity' => 'shipped_quantity', 'returnedQuantity' => 'returned_quantity', 'legacyUnshippedQuantity' => 'legacy_unshipped_quantity'] as $prop => $field) {
                $line->$prop = $item[$field] ?? 0;
            }
            $line->isClosed = !empty($item['closed']);
            $line->removedAt = null;
            $line->trackingDetails = array_diff_key($item, array_flip(['id', 'product_id', 'product_variant_id', 'sku', 'name', 'quantity', 'unit_price', 'tax', 'discount_type', 'discount_value', 'picked_quantity', 'packed_quantity', 'shipped_quantity', 'returned_quantity', 'legacy_unshipped_quantity', 'closed']));
            $order->items[$position]['sku'] = $line->skuSnapshot;
            $order->items[$position]['name'] = $line->nameSnapshot;
            $em->persist($line);
            $map[$key] = $line;
        }
        foreach ($map as $key => $line) {
            if (!isset($seen[$key])) {
                $line->removedAt ??= new \DateTimeImmutable();
            }
        }
        $this->lines[$order] = $map;
        $existingPayments = $new ? [] : array_column($this->rows($em, SalesOrderPayment::class, ['salesOrder' => $h]), null, 'sequence');
        foreach ($order->details['payments'] ?? [] as $index => $row) {
            if (!isset($existingPayments[$index])) {
                $p = new SalesOrderPayment();
                $p->salesOrder = $h;
                $p->sequence = $index;
                $p->type = $row['type'];
                $p->amount = $row['amount'];
                $p->method = $row['method'] ?? '';
                $p->reference = $row['reference'] ?? '';
                $p->notes = $row['notes'] ?? '';
                $p->createdAt = isset($row['created_at']) ? new \DateTimeImmutable($row['created_at']) : null;
                $em->persist($p);
            }
        }
        $events = $new ? [] : array_column($this->rows($em, SalesOrderEvent::class, ['salesOrder' => $h, 'category' => 'sales_history']), null, 'sequence');
        foreach ($order->details['sales_history'] ?? [] as $index => $payload) {
            if (!isset($events[$index])) {
                $event = new SalesOrderEvent();
                $event->salesOrder = $h;
                $event->category = 'sales_history';
                $event->sequence = $index;
                $event->eventType = $payload['action'];
                $event->payload = $payload;
                $event->createdAt = isset($payload['created_at']) ? new \DateTimeImmutable($payload['created_at']) : null;
                $event->fulfillment = isset($payload['fulfillment_id']) ? $em->getReference(ItemFulfillment::class, $payload['fulfillment_id']) : null;
                $em->persist($event);
            }
        }
        if ($new || $changes) {
            $event = new SalesOrderEvent();
            $event->salesOrder = $h;
            $event->category = 'storage_history';
            $event->sequence = $h->version;
            $event->eventType = $new ? 'created' : 'items_edited';
            $event->createdAt = $h->updatedAt;
            $event->payload = ['action' => $event->eventType, 'created_at' => $event->createdAt->format(DATE_ATOM), 'changes' => $changes];
            $em->persist($event);
        }
        $this->states[$order] = $this->fingerprint($order);
    }

    public function removeUnposted(Document $order, EntityManagerInterface $em): void
    {
        $h = $this->header($order, $em);
        if (!$h) {
            return;
        }
        foreach ([SalesOrderLine::class, SalesOrderEvent::class, SalesOrderPayment::class] as $class) {
            foreach ($this->rows($em, $class, ['salesOrder' => $h]) as $row) {
                $em->remove($row);
            }
        }
        $em->remove($h);
    }

    public static function money(string|int|float $value): string
    {
        return DecimalAmount::value(BigDecimal::of((string) $value));
    }

    private function fingerprint(Document $order): string
    {
        return hash('sha256', serialize([$order->status, $order->customer?->id, $order->items, $order->details]));
    }
}
