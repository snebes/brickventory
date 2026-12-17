<?php

// SPDX-License-Identifier: AGPL-3.0-only
// Adapted from Inventoros; see docs/upstream/Inventoros-NOTICE.

declare(strict_types=1);

namespace App\Inventory;

use App\Entity\Inventory\Balance;
use App\Entity\Inventory\Document;
use App\Entity\Inventory\ItemReceipt;
use App\Entity\Inventory\Location;
use App\Entity\Inventory\Movement;
use App\Entity\Inventory\Product;
use App\Entity\Inventory\ProductSupplier;
use App\Entity\Inventory\SalesChannel;
use App\Entity\Inventory\Carrier;
use App\Entity\Inventory\SalesOrder;
use App\Entity\Inventory\Supplier;
use App\Entity\Inventory\Warehouse;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class InventoryService
{
    private const RESOURCES = ['warehouses' => Warehouse::class, 'stock-locations' => Warehouse::class, 'products' => Product::class, 'sales-channels' => SalesChannel::class, 'carriers' => Carrier::class, 'suppliers' => Supplier::class, 'locations' => Location::class, 'orders' => Document::class, 'purchase-orders' => Document::class, 'stock-transfers' => Document::class, 'stock-audits' => Document::class, 'stock-adjustments' => Movement::class, 'stock-movements' => Movement::class, 'stock-balances' => Balance::class];

    public function __construct(private EntityManagerInterface $em, private DocumentTotals $totals, private ManagerRegistry $registry, private InventoryStockLedger $ledger, private PurchaseOrderWarehouse $purchaseOrderWarehouse, private \App\Doctrine\PurchaseOrderStorage $purchaseOrderStorage, private \App\Doctrine\SalesOrderStorage $salesOrderStorage, private SalesOrderWorkflow $salesOrderWorkflow, private ItemFulfillments $itemFulfillments, private \Symfony\Bundle\SecurityBundle\Security $security)
    {
    }

    private function transaction(callable $work): mixed
    {
        if (!$this->em->isOpen()) {
            $this->em = $this->registry->getManager();
        }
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

    public function importCsv(\Symfony\Component\HttpFoundation\File\UploadedFile $file): array
    {
        $stream = fopen($file->getPathname(), 'rb');
        try {
            $header = fgetcsv($stream, escape: '');
            if (!$header || count(array_unique($header)) !== count($header)) {
                $this->invalid('CSV requires a header with unique fields.');
            }
            $header[0] = preg_replace('/^\\xEF\\xBB\\xBF/', '', $header[0]);
            $rows = [];
            while (($values = fgetcsv($stream, escape: '')) !== false) {
                if ($values === [null]) {
                    continue;
                }
                if (count($values) !== count($header) || count($rows) >= 250000) {
                    $this->invalid('Invalid CSV row or more than 500 rows.');
                }
                $row = array_combine($header, $values);
                if (isset($row['is_active'])) {
                    $row['is_active'] = filter_var($row['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    if (null === $row['is_active']) {
                        $this->invalid('Invalid CSV is_active value.');
                    }
                }
                if (isset($row['min_stock'])) {
                    if (!preg_match('/^\d{1,9}$/D', $row['min_stock'])) {
                        $this->invalid('Invalid CSV min_stock.');
                    }
                    $row['min_stock'] = (int) $row['min_stock'];
                }
                if (isset($row['barcode']) && '' === $row['barcode']) {
                    unset($row['barcode']);
                }
                $rows[] = $row;
            }

            return $this->importProducts($rows);
        } finally {
            fclose($stream);
        }
    }

    public function listing(string $resource, int $page, int $limit, ?string $status, ?int $productId, array $filters = []): array
    {
        $criteria = $this->criteria($resource);
        $class = self::RESOURCES[$resource];
        $scopedLowStock = Product::class === $class && isset($filters['warehouse_id']) && filter_var($filters['low_stock'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (null !== $status && Document::class === $class) {
            $criteria['status'] = $status;
        }
        if (null !== $productId && in_array($class, [Balance::class, Movement::class], true)) {
            $criteria['product'] = $this->getProduct($productId);
        }
        $qb = $this->em->getRepository($class)->createQueryBuilder('r');
        if ('stock-adjustments' === $resource) {
            $qb->andWhere('NOT EXISTS (SELECT reversal.id FROM '.Movement::class.' reversal
                WHERE reversal.product = r.product AND reversal.type = :reversalType
                AND reversal.reference = CONCAT(:adjustmentPrefix, r.id))')
                ->setParameter('reversalType', Movement::ADJUSTMENT_REVERSAL)
                ->setParameter('adjustmentPrefix', Movement::ADJUSTMENT_REFERENCE_PREFIX);
        }
        if ('purchase-orders' === $resource) {
            $qb->join(\App\Entity\Inventory\PurchaseOrder::class, 'poHeader', 'WITH', 'poHeader.document = r');
        }
        if ('orders' === $resource) {
            $qb->join(\App\Entity\Inventory\SalesOrder::class, 'soHeader', 'WITH', 'soHeader.document = r')->leftJoin('soHeader.salesChannel', 'soChannel');
        }
        foreach ($criteria as $field => $value) {
            if ('__not_null__' === $value) {
                $qb->andWhere('r.'.$field.' IS NOT NULL');
                continue;
            }
            if (null === $value) {
                $qb->andWhere('r.'.$field.' IS NULL');
                continue;
            }
            $qb->andWhere(is_array($value) ? 'r.'.$field.' IN (:'.$field.')' : 'r.'.$field.' = :'.$field)->setParameter($field, $value);
        }
        if (isset($filters['is_active']) && in_array($class, [Product::class, Supplier::class, SalesChannel::class], true)) {
            $active = filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if (null === $active) {
                $this->invalid('Invalid is_active filter.');
            }
            $qb->andWhere('r.isActive = :active')->setParameter('active', $active);
        }
        if (Product::class === $class) {
            if (!$scopedLowStock && isset($filters['low_stock']) && filter_var($filters['low_stock'], FILTER_VALIDATE_BOOLEAN)) {
                $qb->andWhere('(SELECT COALESCE(SUM(lb.quantity), 0) FROM App\\Entity\\Inventory\\Balance lb JOIN lb.product lp WHERE lp = r) <= r.minStock');
            }
            if (isset($filters['warehouse_id'])) {
                $this->get('warehouses', (int) $filters['warehouse_id']);
            }
            if (isset($filters['location_id'])) {
                $sub = 'EXISTS (SELECT fb.id FROM App\\Entity\\Inventory\\Balance fb JOIN fb.location fl JOIN fb.product fp WHERE fp = r';
                if (isset($filters['location_id'])) {
                    $sub .= ' AND fl.id = :locationFilter';
                    $qb->setParameter('locationFilter', (int) $filters['location_id']);
                }
                if (isset($filters['warehouse_id'])) {
                    $sub .= ' AND IDENTITY(fl.warehouse) = :warehouseFilter';
                    $qb->setParameter('warehouseFilter', (int) $filters['warehouse_id']);
                }
                $qb->andWhere($sub.')');
            }
        }
        if (filter_var($filters['selectable'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            if (Warehouse::class === $class || SalesChannel::class === $class) {
                $qb->andWhere('r.isActive = true');
            } elseif (Location::class === $class) {
                $disabled = $this->em->getConnection()->fetchFirstColumn('WITH RECURSIVE inactive(id) AS (
                    SELECT b.id FROM inv_location b LEFT JOIN inv_warehouse w ON w.id = b.warehouse_id WHERE b.is_active = 0 OR w.is_active = 0
                    UNION SELECT b.id FROM inv_location b JOIN inactive i ON i.id = b.parent_id
                ) SELECT id FROM inactive');
                if ($disabled) {
                    $qb->andWhere('r.id NOT IN (:inactiveBins)')->setParameter('inactiveBins', $disabled);
                }
            }
        }
        if (Location::class === $class && isset($filters['warehouse_id'])) {
            $qb->andWhere('IDENTITY(r.warehouse) = :warehouseFilter')->setParameter('warehouseFilter', (int) $filters['warehouse_id']);
        }
        if (in_array($class, [Balance::class, Movement::class], true) && isset($filters['warehouse_id'])) {
            $qb->join('r.location', 'warehouseLocation')->andWhere('IDENTITY(warehouseLocation.warehouse) = :stockWarehouse')->setParameter('stockWarehouse', (int) $filters['warehouse_id']);
        }
        if (in_array($class, [Balance::class, Movement::class], true) && isset($filters['location_id'])) {
            $qb->andWhere('IDENTITY(r.location) = :locationFilter')->setParameter('locationFilter', (int) $filters['location_id']);
        }
        if (Document::class === $class && isset($filters['supplier_id'])) {
            $relation = 'purchase-orders' === $resource ? 'poHeader.vendor' : 'r.supplier';
            $qb->andWhere('IDENTITY('.$relation.') = :supplier')->setParameter('supplier', (int) $filters['supplier_id']);
        }
        if ('orders' === $resource && isset($filters['sales_channel_id'])) {
            $qb->andWhere('IDENTITY(soHeader.salesChannel) = :salesChannel')->setParameter('salesChannel', (int) $filters['sales_channel_id']);
        }
        if ('' !== ($search = trim($filters['search'] ?? ''))) {
            $fields = match ($class) {
                Product::class => ['name', 'sku', 'description', 'barcode'], Supplier::class => !empty($filters['vendor_name_only']) ? ['name'] : ['name', 'email', 'code'], Location::class => ['name', 'code'], Warehouse::class, SalesChannel::class, Carrier::class => ['name'], Document::class => 'orders' === $resource ? ['number', 'soHeader.channelOrderNumber', 'soHeader.customerName'] : ['number', 'vendorNumber'], default => [],
            };
            if ($fields) {
                $matches = $qb->expr()->orX(...array_map(fn ($field) => 'LOWER('.(str_contains($field, '.') ? $field : ('purchase-orders' === $resource && 'vendorNumber' === $field ? 'poHeader.vendorNumber' : 'r.'.$field)).') LIKE :search', $fields));
                if (Product::class === $class) {
                    $matches->add('EXISTS (SELECT link.id FROM '.ProductSupplier::class.' link WHERE link.product = r AND LOWER(link.supplierSku) LIKE :search)');
                    if (ctype_digit($search)) {
                        $matches->add('r.elementIds LIKE :search');
                    }
                }
                $qb->andWhere($matches)->setParameter('search', '%'.mb_strtolower($search).'%');
            }
        }
        $orderDateField = match ($resource) {
            'orders' => 'soHeader.orderDate',
            'purchase-orders' => 'poHeader.orderDate',
            default => null,
        };
        foreach (['date_from' => '>=', 'date_to' => '<='] as $field => $operator) {
            if (empty($filters[$field])) {
                continue;
            }
            $this->validateDetails(['order_date' => $filters[$field]]);
            $date = new \DateTimeImmutable($filters[$field].('date_to' === $field ? ' 23:59:59' : ' 00:00:00'));
            $dateField = $orderDateField ?? 'r.createdAt';
            $qb->andWhere($dateField.' '.$operator.' :'.$field)->setParameter($field, null !== $orderDateField ? $date->format('Y-m-d') : $date);
        }
        $sorts = ['id' => 'id', 'created_at' => 'createdAt'];
        if (in_array($class, [Product::class, Supplier::class, Location::class, Warehouse::class, SalesChannel::class, Carrier::class], true)) {
            $sorts['name'] = 'name';
        }
        if (Product::class === $class) {
            $sorts += ['sku' => 'sku', 'stock' => 'stock'];
        }
        $salesSorts = ['number' => 'r.number', 'status' => 'r.status', 'customer_name' => 'soHeader.customerName', 'sales_channel' => 'soChannel.name', 'channel_order_number' => 'soHeader.channelOrderNumber', 'total' => 'soHeader.total'];
        if ('orders' === $resource) {
            $sorts += array_combine(array_keys($salesSorts), array_keys($salesSorts));
        }
        if (null !== $orderDateField) {
            $sorts['order_date'] = 'order_date';
        }
        $sort = $sorts[$filters['sort_by'] ?? (null !== $orderDateField ? 'order_date' : 'id')] ?? throw new UnprocessableEntityHttpException('Unsupported sort field.');
        $direction = strtoupper($filters['sort_dir'] ?? 'DESC');
        if (!in_array($direction, ['ASC', 'DESC'], true)) {
            $this->invalid('Invalid sort direction.');
        }
        $total = (int) (clone $qb)->select('COUNT(r.id)')->getQuery()->getSingleScalarResult();
        if (Product::class === $class && 'stock' === $sort) {
            $stockQuery = '(SELECT COALESCE(SUM(sortBalance.quantity), 0) FROM App\\Entity\\Inventory\\Balance sortBalance JOIN sortBalance.product sortProduct JOIN sortBalance.location sortLocation WHERE sortProduct = r';
            if (isset($filters['warehouse_id'])) {
                $stockQuery .= ' AND IDENTITY(sortLocation.warehouse) = :sortWarehouse';
                $qb->setParameter('sortWarehouse', (int) $filters['warehouse_id']);
            }
            $qb->addSelect($stockQuery.') AS HIDDEN inventoryStock')->orderBy('inventoryStock', $direction);
        } else {
            $sortField = match (true) {
                'order_date' === $sort => $orderDateField,
                'orders' === $resource && isset($salesSorts[$sort]) => $salesSorts[$sort],
                default => 'r.'.$sort,
            };
            $qb->orderBy($sortField, $direction);
        }
        if ('id' !== $sort) {
            $qb->addOrderBy('r.id', $direction);
        }
        if (!$scopedLowStock) {
            $qb->setMaxResults($limit)->setFirstResult(($page - 1) * $limit);
        }
        $records = $qb->getQuery()->getResult();

        $views = array_map($this->view(...), $records);
        if (Product::class === $class && isset($filters['warehouse_id'])) {
            foreach ($records as $index => $product) {
                $balances = $this->em->createQuery('SELECT wb FROM App\\Entity\\Inventory\\Balance wb JOIN wb.location wl JOIN wb.product wp WHERE wp = :product AND IDENTITY(wl.warehouse) = :warehouse')->setParameter('product', $product)->setParameter('warehouse', (int) $filters['warehouse_id'])->getResult();
                $stock = $reserved = 0;
                foreach ($balances as $balance) {
                    $stock += $balance->quantity;
                    $reserved += $this->ledger->reserved($balance->product, $balance->location);
                }
                $views[$index]['stock'] = $stock;
                $views[$index]['reserved_quantity'] = $reserved;
                $views[$index]['available_quantity'] = $stock - $reserved;
                $views[$index]['warehouse_id'] = (int) $filters['warehouse_id'];
                $views[$index]['warehouse_levels'] = $product->details['warehouse_levels'][(string) $filters['warehouse_id']] ?? [];
            }
        }

        if ($scopedLowStock) {
            $views = array_values(array_filter($views, static fn ($v) => $v['available_quantity'] <= ($v['warehouse_levels']['reorder_point'] ?? $v['warehouse_levels']['min_stock'] ?? $v['details']['reorder_point'] ?? $v['min_stock'])));
            $total = count($views);
            $views = array_slice($views, ($page - 1) * $limit, $limit);
        }

        return ['data' => $views, 'meta' => ['current_page' => $page, 'per_page' => $limit, 'total' => $total]];
    }

    public function barcode(string $barcode): array
    {
        $product = $this->em->getRepository(Product::class)->findOneBy(['barcode' => $barcode, 'isActive' => true]) ?? throw new NotFoundHttpException('Barcode not found.');

        return $this->view($product);
    }

    public function importProducts(array $rows, bool $serialize = true): array
    {
        if (!$rows || !array_is_list($rows) || count($rows) > 255000) {
            $this->invalid('Import requires between 1 and 500 rows.');
        }

        return $this->transaction(function () use ($rows, $serialize) {
            $result = [];
            foreach ($rows as $index => $row) {
                if (!is_array($row)) {
                    $this->invalid('Invalid import row.');
                }
                try {
                    $existing = isset($row['sku']) ? $this->em->getRepository(Product::class)->findOneBy(['sku' => $row['sku']]) : null;
                    $record = $existing ? $this->update('products', $existing->id, $row) : $this->create('products', $row);
                    $result[] = $serialize ? $this->view($record) : $record->id;
                } catch (UnprocessableEntityHttpException|NotFoundHttpException|\Doctrine\DBAL\Exception\UniqueConstraintViolationException|\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException $error) {
                    if ($serialize) {
                        throw $error;
                    }
                    throw new ProductImportRowException($index, $error instanceof UnprocessableEntityHttpException || $error instanceof NotFoundHttpException ? $error->getMessage() : 'Duplicate barcode/SKU or invalid referenced category.');
                }
            }

            return $result;
        });
    }

    public function previewPurchaseOrder(array $data): array
    {
        $this->fields($data, ['items', 'tax', 'shipping', 'discount_value', 'discount_type']);
        $lines = $this->lines($data['items'] ?? [], 'purchase-orders');

        return $this->totals->calculate($lines, $data) + ['line_amounts' => array_map(static fn ($l) => DecimalAmount::value(\Brick\Math\BigDecimal::of($l['unit_price'])->multipliedBy($l['quantity'])), $lines)];
    }

    public function exportProducts(): iterable
    {
        $query = $this->em->getRepository(Product::class)->createQueryBuilder('p')->orderBy('p.id', 'ASC')->getQuery();
        foreach ($query->toIterable() as $product) {
            yield [$product->sku, $product->name, $product->description, $product->price, $product->cost, $product->barcode ?? '', $product->minStock, $product->isActive ? '1' : '0'];
        }
    }

    public function get(string $resource, int $id): object
    {
        $criteria = $this->criteria($resource) + ['id' => $id];
        $record = $this->em->getRepository(self::RESOURCES[$resource])->findOneBy($criteria) ?? throw new NotFoundHttpException('Record not found.');
        if ('stock-adjustments' === $resource && $this->hasAdjustmentReversal($record)) {
            throw new NotFoundHttpException('Record not found.');
        }

        return $record;
    }

    private function setVendorNumber(Document $document, mixed $value): void
    {
        $number = PurchaseOrderVendorNumber::normalize($value);
        $key = PurchaseOrderVendorNumber::key($number);
        $this->em->refresh($document->supplier, LockMode::PESSIMISTIC_WRITE);
        $duplicate = $this->em->getRepository(\App\Entity\Inventory\PurchaseOrder::class)->findOneBy(['vendor' => $document->supplier, 'vendorNumberKey' => $key]);
        if ($duplicate && $duplicate->document->id !== $document->id) {
            throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('Vendor # already exists for this vendor. Enter a different number.');
        }
        $document->vendorNumber = $number;
        $document->vendorNumberKey = $key;
    }

    private function validateOrderCustomer(array $data, bool $required): void
    {
        if (($required || array_key_exists('customer_name', $data)) && (!is_string($data['customer_name'] ?? null) || '' === trim($data['customer_name']))) {
            $this->invalid('Enter the customer name for this order.');
        }
        foreach (['customer_name', 'customer_email'] as $field) {
            if (isset($data[$field]) && mb_strlen($data[$field]) > 255) {
                $this->invalid($field.' must be at most 255 characters.');
            }
        }
    }

    /** One order per Sales Channel and Channel Order # (trimmed, case-insensitive); blank numbers are not checked. */
    private function assignSalesChannel(Document $order, array $data): void
    {
        $current = $order->details['sales_channel_id'] ?? null;
        $channelId = array_key_exists('sales_channel_id', $data) ? $this->positive($data, 'sales_channel_id') : $current;
        $numberChanged = array_key_exists('channel_order_number', $data);
        if ($channelId === $current && !$numberChanged) {
            return;
        }
        if (null === $channelId) {
            $this->invalid('Choose a sales channel before entering a channel order #.');
        }
        $channel = $this->get('sales-channels', $channelId);
        $this->em->refresh($channel, LockMode::PESSIMISTIC_WRITE);
        if ($channelId !== $current && !$channel->isActive) {
            $this->invalid('Choose an active sales channel.');
        }
        $number = $numberChanged ? SalesChannelOrderNumber::normalize($data['channel_order_number']) : ($order->details['channel_order_number'] ?? null);
        $key = SalesChannelOrderNumber::key($number);
        if (null !== $key) {
            $duplicate = $this->em->getRepository(SalesOrder::class)->findOneBy(['salesChannel' => $channel, 'channelOrderKey' => $key]);
            if ($duplicate && $duplicate->document->id !== $order->id) {
                throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException(sprintf('Channel order # %s already exists for %s on sales order %s.', $number, $channel->name, $duplicate->document->number));
            }
        }
        $order->details['sales_channel_id'] = $channel->id;
        $order->details['channel_order_number'] = $number;
    }

    public function channelLabel(Document $order): string
    {
        $channel = isset($order->details['sales_channel_id']) ? $this->em->find(SalesChannel::class, $order->details['sales_channel_id'])?->name : null;
        $number = $order->details['channel_order_number'] ?? null;

        return implode(' · ', array_filter([$channel, null === $number ? null : 'Channel order # '.$number]));
    }

    public function getProduct(int $id): Product
    {
        return $this->em->find(Product::class, $id) ?? throw new NotFoundHttpException('Product not found.');
    }

    private function criteria(string $resource): array
    {
        if (!isset(self::RESOURCES[$resource])) {
            throw new NotFoundHttpException('Unknown resource.');
        }
        if ('stock-adjustments' === $resource) {
            return ['type' => ['manual', 'count', 'damage', 'return'], 'reference' => ''];
        }

        return Document::class === self::RESOURCES[$resource] ? ['kind' => $resource] : [];
    }

    public function create(string $resource, array $data): object
    {
        $this->criteria($resource);

        return $this->transaction(function () use ($resource, $data) {
            $data = $this->orderLocationPayload($resource, $this->stockOperationLocations($resource, $data));
            $class = self::RESOURCES[$resource];
            if (Document::class === $class || 'stock-adjustments' === $resource) {
                $allowed = match ($resource) {
                    'orders' => ['sales_channel_id', 'channel_order_number', 'customer_name', 'location_id', 'items', 'status', 'tax', 'shipping', 'discount_value', 'currency', 'order_date', 'customer_email', 'customer_address', 'source', 'external_id', 'metadata', 'approval_required', 'stock_location_id'],
                    'purchase-orders' => ['supplier_id', 'vendor_number', 'items', 'notes', 'status', 'tax', 'shipping', 'discount_value', 'currency', 'order_date', 'expected_date', 'payment_terms', 'location_id', 'warehouse_id', 'stock_location_id'],
                    'stock-audits' => ['location_id', 'items', 'notes'],
                    'stock-transfers' => ['from_location_id', 'to_location_id', 'items', 'notes', 'status', 'approval_required', 'shipping_method', 'estimated_arrival'],
                    default => ['product_id', 'location_id', 'quantity', 'type', 'reason'],
                };
                $this->fields($data, $allowed);
            }
            if (Balance::class === $class || 'stock-movements' === $resource) {
                $this->invalid('This ledger is read only.');
            }
            if (Movement::class === $class) {
                $product = $this->stockProduct($data);
                $location = $this->get('locations', $this->positive($data, 'location_id'));
                $quantity = $this->integer($data, 'quantity');
                $type = $data['type'] ?? 'manual';
                if (!in_array($type, ['manual', 'count', 'damage'], true)) {
                    $this->invalid('Invalid adjustment type.');
                }
                if (0 === $quantity) {
                    $this->invalid('Quantity must be nonzero.');
                }

                return $this->ledger->move($product, $location, $quantity, $type, '', $data['reason'] ?? '');
            }
            $record = new $class();
            if ($record instanceof Document) {
                $record->kind = $resource;
                $record->number = strtoupper(substr($resource, 0, 2)).'-'.bin2hex(random_bytes(10));
                $record->status = match ($resource) {
                    'orders' => $this->salesOrderStorage->active($this->em) ? 'pending_fulfillment' : 'pending', 'purchase-orders' => 'pending_receipt', default => 'draft',
                };
                $record->details = $data;
                unset($record->details['items'], $record->details['sales_channel_id'], $record->details['channel_order_number']);
                $this->normalizeMoneyDetails($record->details);
                if ('purchase-orders' === $resource) {
                    unset($record->details['status'], $record->details['vendor_number']);
                }
                if (!empty($data['approval_required'])) {
                    $record->details['approval_status'] = 'pending';
                }
                $record->items = 'stock-audits' === $resource ? $this->countLines($data) : $this->lines($data['items'] ?? [], $resource);
                $this->validateDetails($record->details);
                $this->totals->calculate($record->items, $record->details);
                if ('orders' === $resource) {
                    if (!isset($data['sales_channel_id'])) {
                        $this->invalid('Choose a sales channel.');
                    }
                    $this->validateOrderCustomer($data, true);
                    $this->assignSalesChannel($record, $data);
                    if (!isset($data['location_id'])) {
                        $this->invalid('Choose a ship-from location.');
                    }
                    $location = $this->selectBin($this->positive($data, 'location_id'));
                    if (!$this->salesOrderStorage->active($this->em)) {
                        foreach ($record->items as $line) {
                            $this->ledger->move($this->stockProduct($line), $location, -$line['quantity'], 'sale', $record->number, '');
                        }
                    } else {
                        $record->details['stock_mode'] = 'shipment';
                        $record->items = array_map(static fn ($line) => $line + ['picked_quantity' => 0, 'packed_quantity' => 0, 'shipped_quantity' => 0, 'legacy_unshipped_quantity' => 0], $record->items);
                    }
                } elseif ('purchase-orders' === $resource) {
                    $this->purchaseDestination($record, $data, []);
                    $record->supplier = $this->get('suppliers', $this->positive($data, 'supplier_id'));
                    $this->setVendorNumber($record, $data['vendor_number'] ?? null);
                } elseif ('stock-audits' === $resource) {
                    $this->get('locations', $this->positive($data, 'location_id'));
                } else {
                    $from = $this->positive($data, 'from_location_id');
                    $to = $this->positive($data, 'to_location_id');
                    $this->get('locations', $to);
                    if ($from === $to) {
                        $this->invalid('Transfer locations must differ.');
                    }
                }
                if (isset($data['status']) && $data['status'] !== $record->status) {
                    $this->invalid('Use a workflow action to change status.');
                }
            } else {
                $this->editMaster($record, $data);
            }
            $this->em->persist($record);

            return $record;
        });
    }

    public function update(string $resource, int $id, array $data): object
    {
        return $this->transaction(function () use ($resource, $id, $data) {
            $record = $this->get($resource, $id);
            $this->em->refresh($record, LockMode::PESSIMISTIC_WRITE);
            $data = $this->orderLocationPayload($resource, $data, $record instanceof Document ? $record : null);
            if ($record instanceof Document) {
                $common = ['notes', 'currency', 'order_date', 'tax', 'shipping'];
                if ('orders' === $record->kind) {
                    $this->fields($data, ['currency', 'order_date', 'tax', 'shipping', 'items', 'sales_channel_id', 'channel_order_number', 'customer_name', 'customer_email', 'customer_address', 'location_id', 'discount_value', 'status', 'metadata', 'source', 'external_id', 'edit_token', 'stock_location_id']);
                    if ($this->salesOrderStorage->active($this->em)) {
                        $this->loadLineProducts($record->items);
                        if (isset($data['items'])) {
                            $this->loadLineProducts($data['items']);
                        }
                        $this->salesOrderWorkflow->edit($record, $data, fn ($line) => $this->lines([$line], 'orders')[0], $this->em);
                        $this->validateOrderCustomer($data, false);
                        $this->assignSalesChannel($record, $data);
                        if (isset($data['location_id']) && $data['location_id'] !== ($record->details['location_id'] ?? null)) {
                            $bin = $this->selectBin($this->positive($data, 'location_id'));
                            if (array_sum(array_column($record->items, 'legacy_unshipped_quantity')) > 0) {
                                $this->invalid('The ship-from location cannot change after stock has been issued.');
                            }
                            $previousBin = $this->em->find(Location::class, $record->details['location_id']);
                            SalesOrderWorkflow::history($record, 'location_changed', [
                                'before_bin_id' => $previousBin?->id,
                                'before_stock_location_id' => $previousBin?->warehouse?->id,
                                'after_bin_id' => $bin->id,
                                'after_stock_location_id' => $bin->warehouse?->id,
                                'actor' => $this->security->getUser()?->getUserIdentifier(),
                            ]);
                        }
                    } else {
                        $this->fields($data, ['currency', 'order_date', 'tax', 'shipping', 'items', 'customer_name', 'customer_email', 'customer_address', 'discount_value', 'status', 'metadata', 'source', 'external_id']);
                        if (array_diff(array_keys($data), ['status']) && !in_array($record->status, ['pending', 'processing'], true)) {
                            $this->invalid('Only open orders can be edited.');
                        }
                        if (isset($data['items'])) {
                            $lines = $this->lines($data['items'], 'orders');
                            $location = $this->get('locations', $record->details['location_id']);
                            foreach ($record->items as $line) {
                                $this->ledger->move($this->stockProduct($line), $location, $line['quantity'], 'order_edit_return', $record->number, '');
                            }
                            foreach ($lines as $line) {
                                $this->ledger->move($this->stockProduct($line), $location, -$line['quantity'], 'sale', $record->number, '');
                            }
                            $record->items = $lines;
                        }
                    }
                } elseif ('purchase-orders' === $record->kind) {
                    $this->fields($data, [...$common, 'discount_value', 'items', 'supplier_id', 'expected_date', 'payment_terms', 'location_id', 'edit_token', 'vendor_number', 'warehouse_id', 'stock_location_id']);
                    $before = $record->details;
                    $this->loadLineProducts($record->items);
                    if (isset($data['items'])) {
                        $this->loadLineProducts($data['items']);
                    }
                    PurchaseOrderEditing::edit($record, $data, fn ($line) => $this->lines([$line], 'purchase-orders')[0]);
                    if (isset($data['supplier_id'])) {
                        $record->supplier = $this->get('suppliers', $this->positive($data, 'supplier_id'));
                    }
                    $this->purchaseDestination($record, $data, $before);
                    $this->setVendorNumber($record, $data['vendor_number'] ?? $record->vendorNumber ?? $record->number);
                } else {
                    if ('draft' !== $record->status) {
                        $this->invalid('Only draft documents can be edited.');
                    }
                    if ('stock-audits' === $record->kind) {
                        $this->invalid('Counts are immutable; cancel and create a replacement.');
                    }
                    $this->fields($data, ['items', 'notes']);
                    if (isset($data['items'])) {
                        $record->items = $this->lines($data['items'], $record->kind);
                    }
                }
                if ('purchase-orders' !== $record->kind && !empty($record->details['approval_required']) && array_diff(array_keys($data), ['status', 'notes'])) {
                    $record->details['approval_status'] = 'pending';
                }
                $details = $data;
                unset($details['items'], $details['status'], $details['edit_token'], $details['vendor_number'], $details['sales_channel_id'], $details['channel_order_number']);
                $record->details = array_replace($record->details, $details);
                $this->normalizeMoneyDetails($record->details);
                $this->validateDetails($record->details);
                $this->totals->calculate($record->items, $record->details);
                if (isset($data['status'])) {
                    $this->transitionOrder($record, $data['status']);
                }
            } elseif ($record instanceof Movement || $record instanceof Balance) {
                $this->invalid('Stock ledgers are immutable.');
            } else {
                $this->editMaster($record, $data);
            }

            return $record;
        });
    }

    public function canDeleteStockCount(Document $record): bool
    {
        return in_array($record->status, ['draft', 'cancelled', 'completed'], true);
    }

    private function hasAdjustmentReversal(Movement $adjustment, bool $lock = false): bool
    {
        $query = $this->em->createQuery('SELECT m.id FROM '.Movement::class.' m WHERE m.product = :product AND m.type = :type AND m.reference = :reference')
            ->setParameter('product', $adjustment->product)
            ->setParameter('type', Movement::ADJUSTMENT_REVERSAL)
            ->setParameter('reference', Movement::ADJUSTMENT_REFERENCE_PREFIX.$adjustment->id)
            ->setMaxResults(1);
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        return [] !== $query->getScalarResult();
    }

    public function delete(string $resource, int $id): void
    {
        $this->transaction(function () use ($resource, $id) {
            $record = $this->get($resource, $id);
            $this->em->refresh($record, LockMode::PESSIMISTIC_WRITE);
            if ('stock-adjustments' === $resource) {
                if ($this->hasAdjustmentReversal($record, lock: true)) {
                    throw new NotFoundHttpException('Record not found.');
                }
                $this->ledger->move(
                    $record->product,
                    $record->location,
                    -$record->quantity,
                    Movement::ADJUSTMENT_REVERSAL,
                    Movement::ADJUSTMENT_REFERENCE_PREFIX.$record->id,
                    'Reversal of deleted stock adjustment #'.$record->id,
                );

                return;
            }
            if ($record instanceof Movement || $record instanceof Balance) {
                $this->invalid('Stock ledgers are immutable.');
            }
            if ($record instanceof Document) {
                if (!empty($record->details['payments']) || !empty($record->details['receipts'])) {
                    $this->invalid('Documents with financial or receipt history cannot be deleted.');
                }
                if ('orders' === $record->kind && 'cancelled' !== $record->status) {
                    $this->transitionOrder($record, 'cancelled');
                }
                if ('stock-audits' === $record->kind) {
                    if (!$this->canDeleteStockCount($record)) {
                        $this->invalid('This stock count cannot be deleted in its current status.');
                    }
                } elseif (!in_array($record->status, ['draft', 'cancelled', ...('purchase-orders' === $record->kind ? ['closed'] : [])], true)) {
                    $this->invalid('Cancel the document before deletion.');
                }
            }
            if ($record instanceof Carrier && $this->em->getRepository(\App\Entity\Inventory\ItemFulfillment::class)->count(['carrier' => $record])) {
                $this->invalid('Carriers used by fulfillments cannot be deleted.');
            }
            if ($record instanceof SalesChannel && $this->em->createQuery('SELECT COUNT(h.document) FROM '.SalesOrder::class.' h WHERE h.salesChannel = :channel')->setParameter('channel', $record)->getSingleScalarResult()) {
                $this->invalid('Sales channels used by sales orders cannot be deleted; deactivate instead.');
            }
            if ($record instanceof Product && $this->em->createQuery('SELECT COUNT(m.id) FROM App\\Entity\\Inventory\\Movement m JOIN m.product p WHERE p = :product')->setParameter('product', $record)->getSingleScalarResult()) {
                $this->invalid('Products with stock history cannot be deleted; deactivate instead.');
            }
            if ($record instanceof Product || $record instanceof Location || $record instanceof Warehouse) {
                foreach ($this->em->getRepository(Document::class)->findAll() as $document) {
                    if ($record instanceof Product && array_filter($document->items, fn ($line) => $line['product_id'] === $record->id || ($line['product_variant_id'] ?? null) === $record->id)) {
                        $this->invalid('Product is referenced by a document.');
                    }
                    if ($record instanceof Warehouse && ($document->details['warehouse_id'] ?? null) === $record->id) {
                        $this->invalid('Warehouse is referenced by a purchase order.');
                    }
                    if ($record instanceof Location && array_intersect([$record->id], array_intersect_key($document->details, array_flip(['location_id', 'from_location_id', 'to_location_id'])))) {
                        $this->invalid('Location is referenced by a document.');
                    }
                }
            }
            if ($record instanceof Document && 'purchase-orders' === $record->kind) {
                $this->purchaseOrderStorage->removeUnpostedPurchaseOrder($record, $this->em);
            }
            if ($record instanceof Document && 'orders' === $record->kind && $this->salesOrderStorage->active($this->em)) {
                $this->salesOrderStorage->removeUnposted($record, $this->em);
            }
            if ($record instanceof Warehouse) {
                foreach ($this->em->getRepository(Location::class)->findBy(['warehouse' => $record]) as $point) {
                    if (!empty($point->details['managed_stock_posting'])) {
                        $this->delete('locations', $point->id);
                    }
                }
                $path = '$.warehouse_levels."'.$record->id.'"';
                $this->em->getConnection()->executeStatement('UPDATE inv_product SET details = JSON_REMOVE(details, ?) WHERE JSON_EXTRACT(details, ?) IS NOT NULL', [$path, $path]);
            }
            $this->em->remove($record);
        });
    }

    public function action(string $resource, int $id, string $action, array $data): object
    {
        return $this->transaction(function () use ($resource, $id, $action, $data) {
            $doc = $this->get($resource, $id);
            if (!$doc instanceof Document) {
                throw new NotFoundHttpException();
            }
            $this->em->refresh($doc, LockMode::PESSIMISTIC_WRITE);
            $this->fields($data, match ($action) {
                'receive' => 'purchase-orders' === $resource ? ['items', 'request_id', 'edit_token', 'received_date', 'reference', 'notes', 'confirm_over_receipt'] : [], 'pay', 'refund' => ['amount', 'reference', 'method', 'notes'],
                'close' => ['items', 'reason'], 'reopen' => [], 'reject' => ['reason'], 'ship' => ['tracking_number', 'carrier', 'items', 'shipping_method', 'estimated_arrival', 'edit_token', 'request_id'], default => [],
            });
            if ('purchase-orders' === $resource && in_array($action, ['submit', 'approve', 'reject'], true)) {
                $this->invalid('Purchase orders do not use approvals.');
            }
            if (in_array($action, ['submit', 'approve', 'reject'], true)) {
                if (!in_array($doc->status, ['draft', 'pending', 'processing', 'pending_fulfillment', 'partially_fulfilled', ...('purchase-orders' === $resource ? ['pending_receipt', 'partially_received'] : [])], true)) {
                    $this->invalid('Document cannot be approved in its current state.');
                }
                $approval = $doc->details['approval_status'] ?? 'none';
                if ('submit' === $action) {
                    if (!in_array($approval, ['none', 'rejected'], true)) {
                        $this->invalid('Document already submitted.');
                    }
                    $doc->details['approval_required'] = true;
                    $doc->details['approval_status'] = 'pending';
                } else {
                    if ('pending' !== $approval) {
                        $this->invalid('Document is not awaiting approval.');
                    }
                    $doc->details['approval_status'] = 'approve' === $action ? 'approved' : 'rejected';
                    if (isset($data['reason'])) {
                        $doc->details['approval_reason'] = $data['reason'];
                    }
                    if ('reject' === $action && 'orders' === $resource) {
                        $this->transitionOrder($doc, 'cancelled');
                    }
                }

                return $doc;
            }
            if ('purchase-orders' !== $resource && !empty($doc->details['approval_required']) && ($doc->details['approval_status'] ?? 'pending') !== 'approved' && !in_array($action, ['cancel', 'refund'], true)) {
                $this->invalid('Document requires approval.');
            }
            if ('orders' === $resource) {
                if ('reopen' === $action && isset($doc->details['location_id'])) {
                    $this->selectBin($doc->details['location_id']);
                }
                if ($this->salesOrderStorage->active($this->em) && in_array($action, ['close', 'reopen', 'cancel', 'process', 'deliver', 'ship', 'revert-shipment'], true)) {
                    if ('ship' === $action) {
                        $body = $data + ['request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'edit_token' => SalesOrderWorkflow::token($doc), 'status' => 'shipped', 'items' => array_map(static fn ($l) => ['id' => $l['id'], 'quantity' => $l['quantity'] - max($l['picked_quantity'] ?? 0, $l['shipped_quantity'] ?? 0)], array_values(array_filter($doc->items, static fn ($l) => empty($l['closed']) && $l['quantity'] > max($l['picked_quantity'] ?? 0, $l['shipped_quantity'] ?? 0))))];
                        $this->itemFulfillments->create($id, $body);
                    } elseif ('revert-shipment' === $action) {
                        $records = $this->em->getRepository(\App\Entity\Inventory\ItemFulfillment::class)->findBy(['salesOrder' => $this->salesOrderStorage->header($doc, $this->em), 'status' => 'shipped']);
                        if (!$records) {
                            $this->invalid('No shipped fulfillments to revert.');
                        }
                        foreach ($records as $record) {
                            $this->itemFulfillments->update($record->id, ['request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'edit_token' => ItemFulfillments::token($record), 'status' => 'voided']);
                        }
                    } elseif ('deliver' === $action) {
                        if ('fulfilled' !== $doc->status) {
                            $this->invalid('Only fulfilled orders can be marked delivered.');
                        }
                        $doc->details['delivered_at'] = (new \DateTimeImmutable())->format(DATE_ATOM);
                        SalesOrderWorkflow::history($doc, 'delivered');
                    } elseif ('process' === $action) {
                        if (!in_array($doc->status, ['pending_fulfillment', 'partially_fulfilled'], true)) {
                            $this->invalid('Order is not open for fulfillment.');
                        }
                    } else {
                        $this->salesOrderWorkflow->closeOrCancel($doc, $action, $data, $this->em);
                    }

                    return $doc;
                }
                if (in_array($action, ['pay', 'refund'], true)) {
                    $this->payment($doc, $action, $data);

                    return $doc;
                }
                if ('ship' === $action) {
                    $this->shipOrder($doc, $data);

                    return $doc;
                }
                if ('revert-shipment' === $action) {
                    $this->state($doc, ['shipped']);
                    foreach ($doc->items as $line) {
                        if (!empty($line['historical_restocked_quantity'])) {
                            $this->invalid('Cannot revert a shipment whose stock was already restored.');
                        }
                    }
                    $doc->items = array_map(static fn ($line) => array_replace($line, ['shipped_quantity' => 0, 'shipped_serials' => []]), $doc->items);
                    $doc->status = 'processing';

                    return $doc;
                }
                $target = match ($action) {
                    'cancel' => 'cancelled', 'ship' => 'shipped', 'deliver' => 'delivered', 'process' => 'processing', default => throw new NotFoundHttpException(),
                };
                $this->transitionOrder($doc, $target);
            } elseif ('purchase-orders' === $resource) {
                if (in_array($action, ['close', 'reopen'], true)) {
                    if ('reopen' === $action && ($warehouse = $this->purchaseOrderWarehouse->warehouse($doc))) {
                        $this->em->refresh($warehouse, LockMode::PESSIMISTIC_WRITE);
                        if (!$warehouse->isActive) {
                            $this->invalid('The purchase-order location is inactive.');
                        }
                    }
                    PurchaseOrderLifecycle::change($doc, $action, $data);
                } elseif ('send' === $action) {
                    $this->state($doc, ['pending_receipt', 'partially_received', 'received']);
                    $doc->details['last_sent_at'] = (new \DateTimeImmutable())->format(DATE_ATOM);
                } elseif ('receive' === $action) {
                    $this->receive($doc, $data);
                } else {
                    throw new NotFoundHttpException();
                }
            } elseif ('stock-audits' === $resource) {
                $this->state($doc, ['draft']);
                if ('cancel' === $action) {
                    $doc->status = 'cancelled';
                } elseif ('complete' === $action) {
                    if (!empty($doc->details['count_required']) || !empty($doc->details['count_history'])) {
                        foreach ($doc->items as $line) {
                            if (empty($doc->details['count_reviews'][(string) $line['id']]) || $doc->details['count_reviews'][(string) $line['id']] !== hash('sha256', json_encode($line, JSON_THROW_ON_ERROR))) {
                                $this->invalid('Every count line must be counted and reviewed before completion.');
                            }
                        }
                    }
                    $location = $this->get('locations', $doc->details['location_id']);
                    // Legacy batch counts may represent only part of a product's stock.
                    $products = [];
                    foreach ($doc->items as $line) {
                        $productId = $line['product_variant_id'] ?? $line['product_id'];
                        if (isset($products[$productId]) || $line['expected_quantity'] !== $line['expected_balance']) {
                            $this->invalid('This legacy count uses batch quantities. Create a new count before posting.');
                        }
                        $products[$productId] = true;
                    }
                    // Validate every snapshot before the first reconciliation changes stock.
                    foreach ($doc->items as $line) {
                        $product = $this->stockProduct($line);
                        $this->em->lock($product, LockMode::PESSIMISTIC_WRITE);
                        $balance = $this->ledger->balance($product, $location);
                        if ($balance) {
                            $this->em->refresh($balance, LockMode::PESSIMISTIC_WRITE);
                        }
                        $latest = $this->ledger->latestMovement($product, $location);
                        if ($latest !== $line['expected_movement'] || ($balance?->quantity ?? 0) !== $line['expected_balance']) {
                            $this->invalid('Stock changed since count started; create a new count.');
                        }
                    }
                    foreach ($doc->items as $line) {
                        $product = $this->stockProduct($line);
                        $difference = $line['quantity'] - $line['expected_quantity'];
                        if ($difference) {
                            $this->ledger->move($product, $location, $difference, 'count', $doc->number, $doc->details['notes'] ?? '');
                        }
                    }
                    $doc->status = 'completed';
                } else {
                    throw new NotFoundHttpException();
                }
            } else {
                $from = $this->get('locations', $doc->details['from_location_id']);
                $to = $this->get('locations', $doc->details['to_location_id']);
                switch ($action) {
                    case 'prepare':
                        $this->state($doc, ['draft']);
                        $quantities = [];
                        foreach ($doc->items as $line) {
                            $quantities[$line['product_variant_id'] ?? $line['product_id']] = ($quantities[$line['product_variant_id'] ?? $line['product_id']] ?? 0) + $line['quantity'];
                        }
                        ksort($quantities);
                        foreach ($quantities as $productId => $quantity) {
                            $product = $this->getProduct($productId);
                            $this->em->lock($product, LockMode::PESSIMISTIC_WRITE);
                            $balance = $this->ledger->balance($product, $from);
                            if ($balance) {
                                $this->em->refresh($balance, LockMode::PESSIMISTIC_WRITE);
                            }
                            if ($quantity > ($balance?->quantity ?? 0) - $this->ledger->reserved($product, $from)) {
                                $this->invalid('Insufficient available stock.');
                            }
                        }
                        $doc->status = 'prepared';
                        break;
                    case 'ship':
                        if ('draft' === $doc->status) {
                            $this->action($resource, $id, 'prepare', []);
                        }
                        $this->state($doc, ['prepared']);
                        $doc->details = array_replace($doc->details, $data);
                        foreach ($doc->items as $line) {
                            $this->ledger->move($this->stockProduct($line), $from, -$line['quantity'], 'transfer_out', $doc->number, '');
                        }
                        $doc->status = 'shipped';
                        break;
                    case 'complete':
                        if (in_array($doc->status, ['draft', 'prepared'], true)) {
                            $this->action($resource, $id, 'ship', []);
                        }
                        $this->state($doc, ['shipped']);
                        foreach ($doc->items as $line) {
                            $this->ledger->move($this->stockProduct($line), $to, $line['quantity'], 'transfer_in', $doc->number, '');
                        }
                        $doc->status = 'completed';
                        break;
                    case 'cancel': $this->state($doc, ['draft', 'prepared']);
                        $doc->status = 'cancelled';
                        break;
                    default: throw new NotFoundHttpException();
                }
            }

            return $doc;
        });
    }

    public function createItemReceipt(int $id, array $data): ItemReceipt
    {
        return $this->transaction(function () use ($id, $data) {
            $doc = $this->get('purchase-orders', $id);
            $this->em->refresh($doc, LockMode::PESSIMISTIC_WRITE);

            return $this->receive($doc, $data, true);
        });
    }

    private function receive(Document $doc, array $data, bool $requireWarehouse = false): ItemReceipt
    {
        $this->fields($data, ['items', 'request_id', 'edit_token', 'received_date', 'reference', 'notes', 'confirm_over_receipt']);
        $hash = ReceiptRequest::hash($doc->id, $data);
        if (isset($data['request_id'])) {
            if (!is_string($data['request_id']) || !\Symfony\Component\Uid\Uuid::isValid($data['request_id'])) {
                $this->invalid('A valid receipt request ID is required.');
            }
            $existing = $this->em->getRepository(ItemReceipt::class)->createQueryBuilder('r')->where('r.requestId = :id')->setParameter('id', $data['request_id'])->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getOneOrNullResult();
            if ($existing) {
                if ($existing->purchaseOrder->id !== $doc->id || !hash_equals($existing->requestHash, $hash)) {
                    throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('This receipt request was already used with different data. Reload and review the remaining quantities.');
                }

                return $existing;
            }
        }
        if (isset($data['edit_token']) && !hash_equals(PurchaseOrderEditing::token($doc), $data['edit_token'])) {
            throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('The purchase order changed. Reload the remaining quantities before receiving.');
        }
        $this->state($doc, ['pending_receipt', 'partially_received']);
        if (empty($data['items']) || !array_is_list($data['items'])) {
            $this->invalid('Provide at least one receipt line.');
        }
        $warehouse = $this->purchaseOrderWarehouse->warehouse($doc);
        if ($requireWarehouse && !$warehouse) {
            throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('Select a location on the purchase order before receiving.');
        }
        $postingLocation = $warehouse ? $this->purchaseOrderWarehouse->postingLocation($warehouse) : null;
        if (!$postingLocation && isset($doc->details['location_id'])) {
            $postingLocation = $this->selectBin($doc->details['location_id']);
        }
        // The legacy receive action can supply a posting location for old unassigned POs.
        $lineFields = $requireWarehouse ? ['id', 'quantity_to_receive'] : ['id', 'quantity_to_receive', 'receiving_location_id'];
        $receiptRecord = new ItemReceipt();
        $receiptRecord->purchaseOrder = $doc;
        $receiptRecord->requestId = $data['request_id'] ?? null;
        $receiptRecord->requestHash = $receiptRecord->requestId ? $hash : null;
        $date = $data['received_date'] ?? date('Y-m-d');
        $receivedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$receivedDate || $receivedDate->format('Y-m-d') !== $date) {
            $this->invalid('Enter a valid receipt date.');
        }
        $receiptRecord->receivedDate = $receivedDate;
        foreach (['reference' => 255, 'notes' => 4000] as $field => $limit) {
            $value = $data[$field] ?? '';
            if (!is_string($value) || mb_strlen($value) > $limit) {
                $this->invalid('Invalid receipt '.$field.'.');
            }
            $receiptRecord->$field = 'reference' === $field ? trim($value) : $value;
        }
        $receiptRecord->details = ['purchase_order_number' => $doc->number, 'vendor_number' => $doc->vendorNumber, 'supplier_id' => $doc->supplier?->id, 'supplier_name' => $doc->supplier?->name, 'currency' => $doc->details['currency'] ?? null];
        $receiptRecord->details['warehouse_id'] = $warehouse?->id;
        $receiptRecord->details['warehouse_name'] = $warehouse?->name;
        $receiptRecord->details['over_receipt_confirmed'] = true === ($data['confirm_over_receipt'] ?? false);
        $this->em->persist($receiptRecord);
        $items = $doc->items;
        $this->loadLineProducts($items);
        $indexes = array_flip(array_column($items, 'id'));
        $seen = [];
        $snapshots = [];
        foreach ($data['items'] as $receipt) {
            if (!is_array($receipt)) {
                $this->invalid('Invalid receipt.');
            }
            $this->fields($receipt, $lineFields);
            $id = $this->positive($receipt, 'id');
            $index = $indexes[$id] ?? false;
            if (isset($seen[$id]) || false === $index) {
                $this->invalid('Unknown or duplicate receipt line.');
            }
            $seen[$id] = true;
            if (!empty($items[$index]['closed'])) {
                $this->invalid('Closed purchase-order lines cannot be received.');
            }
            $qty = $this->positive($receipt, 'quantity_to_receive');
            $line = &$items[$index];
            if ($qty > $line['quantity'] - $line['received_quantity'] && true !== ($data['confirm_over_receipt'] ?? false)) {
                $this->invalid('This receipt exceeds the outstanding quantity. Explicitly confirm the over-receipt before posting.');
            }
            if ($postingLocation && isset($receipt['receiving_location_id']) && $receipt['receiving_location_id'] !== $postingLocation->id) {
                $this->invalid('All receipt lines must use the purchase order location.');
            }
            $postingLocation ??= $this->selectBin($this->positive($receipt, 'receiving_location_id'));
            $location = $postingLocation;
            $receipt['receiving_location_id'] = $location->id;
            $product = $this->stockProduct($line);
            $movement = $this->ledger->move($product, $location, $qty, 'purchase', $doc->number, '');
            $movement->itemReceipt = $receiptRecord;
            $movement->setReceiptLineKey($id);
            $snapshot = ['ordered_quantity' => $line['quantity'], 'previously_received_quantity' => $line['received_quantity'], 'over_received_quantity' => max(0, $qty - max(0, $line['quantity'] - $line['received_quantity'])), 'unit_cost' => $line['unit_price'], 'currency' => $doc->details['currency'] ?? null, 'product_id' => $product->id, 'sku' => $product->sku, 'name' => $product->name, 'location' => $warehouse?->name ?? $location->name, 'movement_id' => $movement->id];
            $snapshots[] = $receipt + $snapshot;
            $line['received_quantity'] += $qty;
            unset($line);
        }
        $doc->items = $items;
        $receiptRecord->items = $snapshots;
        $doc->details['receipts'][] = ['items' => $snapshots, 'created_at' => $receiptRecord->createdAt->format(DATE_ATOM), 'receipt_id' => $receiptRecord->id, 'receipt_number' => $receiptRecord->number, 'received_date' => $receiptRecord->receivedDate->format('Y-m-d'), 'reference' => $receiptRecord->reference, 'notes' => $receiptRecord->notes];
        $doc->status = PurchaseOrderLifecycle::status($items);

        return $receiptRecord;
    }

    private function transitionOrder(Document $doc, string $target): void
    {
        if ($this->salesOrderStorage->active($this->em) && 'orders' === $doc->kind) {
            if ('cancelled' === $target) {
                $this->salesOrderWorkflow->closeOrCancel($doc, 'cancel', [], $this->em);

                return;
            }
            if (in_array($target, ['pending_fulfillment', 'partially_fulfilled', 'fulfilled', 'processing', 'shipped', 'delivered'], true)) {
                if ($target === $doc->status || 'processing' === $target) {
                    return;
                } $this->invalid('Use the fulfillment records to change order progress.');
            }
            $this->invalid('Invalid sales order status transition.');
        }
        if ($doc->status === $target) {
            return;
        }
        $allowed = ['pending' => ['processing', 'cancelled'], 'processing' => ['shipped', 'cancelled'], 'shipped' => ['delivered']];
        if (!in_array($target, $allowed[$doc->status] ?? [], true)) {
            $this->invalid('Invalid order status transition.');
        }
        if (in_array($target, ['shipped', 'delivered'], true) && !empty($doc->details['approval_required']) && ($doc->details['approval_status'] ?? '') !== 'approved') {
            $this->invalid('Document requires approval.');
        }
        if ('shipped' === $target) {
            $this->shipOrder($doc, []);

            return;
        }
        if ('cancelled' === $target) {
            foreach ($doc->items as $line) {
                if (!empty($line['shipped_quantity'])) {
                    $this->invalid('Cannot cancel a partially shipped order.');
                }
            }
            $location = $this->get('locations', $doc->details['location_id']);
            foreach ($doc->items as $line) {
                $this->ledger->move($this->stockProduct($line), $location, $line['quantity'], 'return', $doc->number, '');
            }
        }
        $doc->status = $target;
    }

    private function countLines(array $data): array
    {
        $location = $this->get('locations', $this->positive($data, 'location_id'));
        $lines = $data['items'] ?? [];
        if (!$lines || !array_is_list($lines) || count($lines) > 500) {
            $this->invalid('Between 1 and 500 count lines are required.');
        }
        $result = [];
        $seen = [];
        usort($lines, static fn ($a, $b) => (is_array($a) ? ($a['product_variant_id'] ?? $a['product_id'] ?? 0) : 0) <=> (is_array($b) ? ($b['product_variant_id'] ?? $b['product_id'] ?? 0) : 0));
        foreach ($lines as $line) {
            if (!is_array($line)) {
                $this->invalid('Invalid count line.');
            }
            $this->fields($line, ['product_id', 'quantity']);
            $product = $this->stockProduct($line);
            $this->em->lock($product, LockMode::PESSIMISTIC_WRITE);
            $key = $product->id;
            if (isset($seen[$key])) {
                $this->invalid('Duplicate count product.');
            }
            $seen[$key] = true;
            $quantity = $this->integer($line, 'quantity');
            if ($quantity < 0) {
                $this->invalid('Count quantity cannot be negative.');
            }
            $balance = $this->ledger->balance($product, $location);
            $latest = $this->ledger->latestMovement($product, $location);
            $expected = $balance?->quantity ?? 0;
            $result[] = $line + ['id' => count($result) + 1, 'expected_quantity' => $expected, 'expected_balance' => $expected, 'expected_movement' => $latest, 'unit_price' => '0.00'];
        }
        usort($result, fn ($a, $b) => ($a['product_variant_id'] ?? $a['product_id']) <=> ($b['product_variant_id'] ?? $b['product_id']));

        return $result;
    }

    public function supplierPrices(int $supplierId, int $page, int $limit): array
    {
        $supplier = $this->get('suppliers', $supplierId);
        $query = $this->em->createQuery('SELECT d FROM App\Entity\Inventory\Document d JOIN App\Entity\Inventory\PurchaseOrder h WITH h.document = d WHERE h.vendor = :vendor ORDER BY d.id DESC')->setParameter('vendor', $supplier);
        $documents = $query->setMaxResults($limit)->setFirstResult(($page - 1) * $limit)->getResult();
        $data = [];
        foreach ($documents as $document) {
            $data[] = ['purchase_order_id' => $document->id, 'number' => $document->number, 'status' => $document->status, 'currency' => $document->details['currency'] ?? null, 'created_at' => $document->createdAt->format(DATE_ATOM), 'items' => array_map(static fn ($line) => ['product_id' => $line['product_id'], 'product_variant_id' => $line['product_variant_id'] ?? null, 'unit_cost' => $line['unit_price'], 'quantity' => $line['quantity'], 'received_quantity' => $line['received_quantity'], 'supplier_sku' => $line['supplier_sku'] ?? ''], $document->items)];
        }

        return ['data' => ProductIdentity::flatten($data), 'meta' => ['current_page' => $page, 'per_page' => $limit, 'total' => $this->em->createQuery('SELECT COUNT(h.document) FROM App\Entity\Inventory\PurchaseOrder h WHERE h.vendor = :vendor')->setParameter('vendor', $supplier)->getSingleScalarResult()]];
    }

    private function shipOrder(Document $doc, array $data): void
    {
        $this->state($doc, ['processing']);
        $items = $doc->items;
        $shipments = $data['items'] ?? array_map(static fn ($line) => ['id' => $line['id'], 'quantity' => $line['quantity'] - ($line['shipped_quantity'] ?? 0)], array_values(array_filter($items, static fn ($line) => $line['quantity'] > ($line['shipped_quantity'] ?? 0))));
        if (!$shipments || !array_is_list($shipments) || count($shipments) > 500) {
            $this->invalid('Shipment lines are required.');
        }
        $seen = [];
        $resolvedShipments = [];
        foreach ($shipments as $shipment) {
            if (!is_array($shipment)) {
                $this->invalid('Invalid shipment line.');
            }
            $this->fields($shipment, ['id', 'quantity']);
            $id = $this->positive($shipment, 'id');
            if (!isset($items[$id - 1]) || isset($seen[$id])) {
                $this->invalid('Unknown or duplicate shipment line.');
            }
            $seen[$id] = true;
            $line = &$items[$id - 1];
            $quantity = $this->positive($shipment, 'quantity');
            if ($quantity > $line['quantity'] - ($line['shipped_quantity'] ?? 0)) {
                $this->invalid('Shipment exceeds outstanding quantity.');
            }
            $line['shipped_quantity'] = ($line['shipped_quantity'] ?? 0) + $quantity;
            $resolvedShipments[] = $shipment;
            unset($line);
        }
        $doc->items = $items;
        $doc->details['shipments'][] = ['items' => $resolvedShipments, 'tracking_number' => $data['tracking_number'] ?? '', 'carrier' => $data['carrier'] ?? '', 'created_at' => (new \DateTimeImmutable())->format(DATE_ATOM)];
        $doc->status = array_filter($items, static fn ($line) => $line['quantity'] !== ($line['shipped_quantity'] ?? 0)) ? 'processing' : 'shipped';
    }

    private function payment(Document $doc, string $action, array $data): void
    {
        $amount = \Brick\Math\BigDecimal::of($this->money($data['amount'] ?? '0'));
        if (!$amount->isPositive()) {
            $this->invalid('Payment amount must be positive.');
        }
        $payments = $doc->details['payments'] ?? [];
        $net = \Brick\Math\BigDecimal::of('0.00');
        foreach ($payments as $payment) {
            if (!empty($data['reference']) && $payment['reference'] === $data['reference']) {
                $this->invalid('Duplicate payment reference.');
            }
            $net = 'pay' === $payment['type'] ? $net->plus($payment['amount']) : $net->minus($payment['amount']);
        }
        if ('refund' === $action && $amount->isGreaterThan($net)) {
            $this->invalid('Refund exceeds payments received.');
        }
        if ('pay' === $action && 'cancelled' === $doc->status) {
            $this->invalid('Cannot pay a cancelled order.');
        }
        $payments[] = ['id' => count($payments) + 1, 'type' => $action, 'amount' => (string) $amount, 'reference' => $data['reference'] ?? '', 'method' => $data['method'] ?? '', 'notes' => $data['notes'] ?? '', 'created_at' => (new \DateTimeImmutable())->format(DATE_ATOM)];
        $doc->details['payments'] = $payments;
    }

    private function loadLineProducts(array $lines): void
    {
        $ids = [];
        foreach ($lines as $line) {
            $id = is_array($line) ? ($line['product_variant_id'] ?? $line['product_id'] ?? null) : null;
            if (is_int($id) && $id > 0 && false === $this->em->getUnitOfWork()->tryGetById($id, Product::class)) {
                $ids[$id] = $id;
            }
        }
        foreach (array_chunk(array_values($ids), 500) as $batch) {
            $this->em->getRepository(Product::class)->findBy(['id' => $batch]);
        }
    }

    private function stockProduct(array $line): Product
    {
        return $this->getProduct(isset($line['product_variant_id']) ? $this->positive($line, 'product_variant_id') : $this->positive($line, 'product_id'));
    }

    private function lines(array $lines, string $resource = 'orders'): array
    {
        if (!$lines || (!in_array($resource, ['purchase-orders', 'orders'], true) && count($lines) > 500) || !array_is_list($lines)) {
            $this->invalid('purchase-orders' === $resource ? 'At least one purchase-order line is required.' : 'Between 1 and 500 line items are required.');
        }
        if (in_array($resource, ['purchase-orders', 'orders'], true)) {
            $this->loadLineProducts($lines);
        }
        $result = [];
        foreach ($lines as $i => $line) {
            if (!is_array($line)) {
                $this->invalid('Invalid line item.');
            }
            $this->fields($line, ['product_id', 'quantity', 'unit_price', 'unit_cost', 'tax', 'discount_type', 'discount_value', 'supplier_sku']);

            $product = $this->getProduct($this->positive($line, 'product_id'));
            if (!$product->isActive) {
                $this->invalid('Inactive product.');
            }
            if (isset($line['supplier_sku']) && (!is_string($line['supplier_sku']) || strlen($line['supplier_sku']) > 255)) {
                $this->invalid('Invalid supplier SKU.');
            }
            $result[] = ['id' => $i + 1, 'product_id' => $product->id, 'quantity' => $this->positive($line, 'quantity'), 'received_quantity' => 0, 'tax' => $this->money($line['tax'] ?? '0'), 'discount_type' => $line['discount_type'] ?? 'fixed', 'discount_value' => $this->money($line['discount_value'] ?? '0'), 'supplier_sku' => $line['supplier_sku'] ?? '', 'unit_price' => $this->money($line['unit_price'] ?? $line['unit_cost'] ?? ('purchase-orders' === $resource ? $product->cost : $product->price))];
        }

        return $result;
    }

    private function stockOperationLocations(string $resource, array $data): array
    {
        $fields = match ($resource) {
            'stock-transfers' => ['from_stock_location_id' => 'from_location_id', 'to_stock_location_id' => 'to_location_id'],
            'stock-adjustments', 'stock-audits' => ['stock_location_id' => 'location_id'],
            default => [],
        };
        foreach ($fields as $field => $postingField) {
            if (!isset($data[$field])) {
                continue;
            }
            if (isset($data[$postingField])) {
                $this->invalid('Select just one location for each stock operation.');
            }
            $data[$postingField] = $this->locationPostingPoint($this->positive($data, $field))->id;
            unset($data[$field]);
        }

        return $data;
    }

    private function orderLocationPayload(string $resource, array $data, ?Document $order = null): array
    {
        if (!isset($data['stock_location_id']) || !in_array($resource, ['orders', 'purchase-orders'], true)) {
            return $data;
        }
        if (array_intersect_key($data, array_flip(['warehouse_id', 'location_id']))) {
            $this->invalid('Select just one order location.');
        }
        $id = $this->positive($data, 'stock_location_id');
        if ('purchase-orders' === $resource) {
            $data['warehouse_id'] = $id;
            if ($order && !isset($order->details['stock_location_id']) && !empty($order->details['receipts'])) {
                unset($data['stock_location_id']);
            }

            return $data;
        }
        $existing = isset($order?->details['location_id']) ? $this->em->find(Location::class, $order->details['location_id']) : null;
        if ($existing?->warehouse?->id === $id && !empty($order->details['shipments'])) {
            $data['location_id'] = $existing->id;

            return $data;
        }
        $data['location_id'] = $this->locationPostingPoint($id)->id;

        return $data;
    }

    public function locationPostingPoint(int $id): Location
    {
        $site = $this->em->find(Warehouse::class, $id)
            ?? throw new NotFoundHttpException('The selected location does not exist.');

        return $this->purchaseOrderWarehouse->postingLocation($site);
    }

    private function selectBin(int $id): Location
    {
        $bin = $this->em->find(Location::class, $id, LockMode::PESSIMISTIC_WRITE);
        if (!$bin) {
            throw new NotFoundHttpException('The selected bin does not exist.');
        }
        for ($node = $bin; $node; $node = $node->parent) {
            if ($node !== $bin) {
                $this->em->refresh($node, LockMode::PESSIMISTIC_WRITE);
            }
            if ($node->warehouse) {
                $this->em->refresh($node->warehouse, LockMode::PESSIMISTIC_WRITE);
            }
        }
        if (!$bin->isSelectable()) {
            $this->invalid('Choose an active bin at an active location.');
        }

        return $bin;
    }

    private function purchaseDestination(Document $po, array $input, array $before): void
    {
        $keys = ['warehouse_id', 'location_id'];
        $after = array_replace(array_intersect_key($before, array_flip($keys)), array_intersect_key($input, array_flip($keys)));
        $changed = array_filter($keys, static fn ($key) => ($before[$key] ?? null) !== ($after[$key] ?? null));
        if (!$changed) {
            return;
        }
        // The editor displays the inferred location on legacy POs.
        if ($po->id && !isset($before['warehouse_id']) && ['warehouse_id'] === array_values($changed) && $after['warehouse_id'] === $this->purchaseOrderWarehouse->warehouse($po)?->id) {
            return;
        }
        if (!empty($po->details['receipts']) || array_sum(array_column($po->items, 'received_quantity')) > 0) {
            $this->invalid('The purchase-order location cannot change after receiving starts.');
        }
        $warehouse = null;
        if (isset($after['warehouse_id'])) {
            $warehouse = $this->em->find(Warehouse::class, $this->positive($after, 'warehouse_id'), LockMode::PESSIMISTIC_WRITE);
            if (!$warehouse) {
                throw new NotFoundHttpException('The selected purchase-order location does not exist.');
            }
            if (!$warehouse->isActive) {
                $this->invalid('Choose an active purchase-order location.');
            }
        }
        $legacyBin = isset($after['location_id']) && (!$warehouse || isset($input['location_id'])) ? $this->selectBin($this->positive($after, 'location_id')) : null;
        $warehouse ??= $legacyBin?->warehouse;
        if ($warehouse && $legacyBin && $legacyBin->warehouse?->id !== $warehouse->id) {
            $this->invalid('The legacy bin must belong to the purchase-order location.');
        }
        if ($po->id) {
            $po->details['location_history'][] = [
                'action' => 'location_changed',
                'before' => array_intersect_key($before, array_flip($keys)),
                'after' => $after,
                'actor' => $this->security->getUser()?->getUserIdentifier(),
                'created_at' => (new \DateTimeImmutable())->format(DATE_ATOM),
            ];
        }
    }

    private function protectOpenDestinations(Location|Warehouse $record): void
    {
        $db = $this->em->getConnection();
        $warehouseId = $record instanceof Warehouse ? $record->id : null;
        $ids = $db->fetchFirstColumn('WITH RECURSIVE bins(id) AS (
            SELECT id FROM inv_location WHERE '.($warehouseId ? 'warehouse_id' : 'id').' = ?
            UNION SELECT b.id FROM inv_location b JOIN bins parent ON parent.id = b.parent_id
        ) SELECT id FROM bins', [$record->id]);
        $bins = array_fill_keys($ids, true);
        $orders = $this->em->createQuery('SELECT d FROM '.Document::class.' d WHERE d.status IN (:statuses) AND d.kind IN (:kinds)')
            ->setParameter('statuses', ['pending', 'processing', 'pending_fulfillment', 'partially_fulfilled', 'pending_receipt', 'partially_received'])
            ->setParameter('kinds', ['orders', 'purchase-orders'])
            ->setLockMode(LockMode::PESSIMISTIC_READ)
            ->toIterable();
        foreach ($orders as $order) {
            $details = $order->details;
            if (isset($bins[$details['location_id'] ?? 0])
                || ($warehouseId && 'purchase-orders' === $order->kind && $this->purchaseOrderWarehouse->warehouse($order)?->id === $warehouseId)) {
                $this->invalid('An open order uses this location or bin. Change or close the order first.');
            }
        }
    }

    private function editMaster(object $record, array $data): void
    {
        if ($record instanceof Carrier) {
            $this->fields($data, ['name']);
            $name = trim($data['name'] ?? $record->name);
            if ('' === $name || mb_strlen($name) > 255) {
                $this->invalid('Enter a carrier name of at most 255 characters.');
            }
            $same = $this->em->createQuery('SELECT c.id FROM '.Carrier::class.' c WHERE LOWER(c.name) = :name')->setParameter('name', mb_strtolower($name))->getSingleColumnResult();
            if (array_diff($same, [$record->id])) {
                throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('A carrier with this name already exists.');
            }
            $record->name = $name;

            return;
        }
        $allowed = $record instanceof SalesChannel ? ['name', 'is_active'] : ($record instanceof Product ? ['name', 'sku', 'description', 'price', 'cost', 'is_active', 'barcode', 'preferred_vendor_id', 'min_stock', 'unit', 'metadata', 'reorder_point', 'reorder_quantity', 'max_stock'] : ($record instanceof Location ? ['name', 'code', 'warehouse_id', 'parent_id', 'aisle', 'shelf', 'bin', 'is_active'] : ($record instanceof Warehouse ? ['name', 'metadata', 'is_active'] : ['name', 'email', 'phone', 'company_name', 'contact_name', 'billing_address', 'shipping_address', 'address', 'city', 'country', 'tax_id', 'payment_terms', 'currency', 'notes', 'is_active', 'code', 'state', 'zip_code', 'website', 'rating', 'metadata', 'billing_city', 'billing_state', 'billing_zip_code', 'billing_country', 'shipping_city', 'shipping_state', 'shipping_zip_code', 'shipping_country', 'credit_limit'])));
        if (array_diff(array_keys($data), $allowed)) {
            $this->invalid('Unsupported fields: '.implode(', ', array_diff(array_keys($data), $allowed)));
        }
        if ($record->id && ($record instanceof Location || $record instanceof Warehouse)) {
            $activeChange = false === ($data['is_active'] ?? null) && $record->isActive;
            $binMove = $record instanceof Location && (
                (isset($data['warehouse_id']) && $data['warehouse_id'] !== $record->warehouse?->id)
                || (isset($data['parent_id']) && $data['parent_id'] !== $record->parent?->id)
            );
            if ($activeChange || $binMove) {
                $this->protectOpenDestinations($record);
            }
        }
        foreach ($data as $field => $value) {
            $property = 'is_active' === $field ? 'isActive' : $field;
            if ('code' === $field && $record instanceof Supplier) {
                if (!is_string($value) || strlen($value) > 255) {
                    $this->invalid('Invalid contact code.');
                }
                $record->code = trim($value) ?: null;
            } elseif ('credit_limit' === $field) {
                $record->details[$field] = $this->money($value);
            } elseif (in_array($field, ['warehouse_id', 'parent_id'], true)) {
                $resource = 'warehouse_id' === $field ? 'warehouses' : 'locations';
                $target = $this->get($resource, $this->positive($data, $field));
                if ('parent_id' === $field) {
                    for ($ancestor = $target; $ancestor; $ancestor = $ancestor->parent) {
                        if ($ancestor === $record) {
                            $this->invalid('Hierarchy cannot contain a cycle.');
                        }
                    }
                }
                $property = substr($field, 0, -3);
                $record->$property = $target;
            } elseif (in_array($field, ['reorder_point', 'reorder_quantity', 'max_stock'], true)) {
                $value = $this->integer($data, $field);
                if ($value < 0) {
                    $this->invalid($field.' cannot be negative.');
                }
                $record->details[$field] = $value;
            } elseif ('preferred_vendor_id' === $field) {
                $value = trim($value);
                if (strlen($value) > 100 || ('' !== $value && !ctype_digit($value))) {
                    $this->invalid('Preferred vendor ID must contain only digits.');
                }
                $record->preferredVendorId = '' === $value ? null : $value;
            } elseif ('min_stock' === $field) {
                $value = $this->integer($data, $field);
                if ($value < 0) {
                    $this->invalid('min_stock cannot be negative.');
                }
                $record->minStock = $value;
            } elseif ('isActive' === $property) {
                if (!is_bool($value)) {
                    $this->invalid('is_active must be boolean.');
                } $record->isActive = $value;
            } elseif (property_exists($record, $property)) {
                if (!is_string($value) || strlen($value) > ('description' === $property ? 10000 : 255)) {
                    $this->invalid('Invalid '.$field.'.');
                }
                $record->$property = in_array($field, ['price', 'cost'], true) ? $this->money($value) : trim($value);
            } elseif ('metadata' === $field) {
                if (!is_array($value)) {
                    $this->invalid('metadata must be an object.');
                }
                $record->details[$field] = $value;
            } elseif ('rating' === $field) {
                if (!is_int($value) || $value < 1 || $value > 5) {
                    $this->invalid('rating must be between 1 and 5.');
                }
                $record->details[$field] = $value;
            } else {
                if (!is_string($value)) {
                    $this->invalid('Invalid '.$field.'.');
                } $record->details[$field] = $value;
            }
        }
        if ($record instanceof Product && isset($record->details['max_stock']) && $record->details['max_stock'] < ($record->details['reorder_point'] ?? $record->minStock)) {
            $this->invalid('max_stock must be at least the reorder point.');
        }
        if (property_exists($record, 'details')) {
            $this->validateDetails($record->details);
        }
        if ('' === $record->name) {
            $this->invalid('name is required.');
        }
        if ($record instanceof SalesChannel) {
            $same = $this->em->createQuery('SELECT c.id FROM '.SalesChannel::class.' c WHERE LOWER(c.name) = :name')->setParameter('name', mb_strtolower($record->name))->getSingleColumnResult();
            if (array_diff($same, [$record->id])) {
                throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('A sales channel with this name already exists.');
            }
        }
        if ($record instanceof Product && ('' === $record->sku || strlen($record->sku) > 100)) {
            $this->invalid('sku is required and must be at most 100 characters.');
        }
        if ($record instanceof Location && ('' === $record->code || strlen($record->code) > 100)) {
            $this->invalid('code is required and must be at most 100 characters.');
        }
        if (property_exists($record, 'email') && '' !== $record->email && !filter_var($record->email, FILTER_VALIDATE_EMAIL)) {
            $this->invalid('Invalid email.');
        }
        if ($record instanceof Product) {
            $record->price = $this->money($record->price ?: '0');
            $record->cost = $this->money($record->cost ?: '0');
        }
    }

    private function normalizeMoneyDetails(array &$details): void
    {
        foreach (['tax', 'shipping', 'discount_value'] as $field) {
            if (isset($details[$field])) {
                $details[$field] = $this->money($details[$field]);
            }
        }
    }

    private function validateDetails(array $data): void
    {
        foreach (['order_date', 'expected_date'] as $field) {
            if (!isset($data[$field])) {
                continue;
            }
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $data[$field]);
            if (!$date || $date->format('Y-m-d') !== $data[$field]) {
                $this->invalid($field.' must be YYYY-MM-DD.');
            }
        }
        if (isset($data['order_date'], $data['expected_date']) && $data['expected_date'] < $data['order_date']) {
            $this->invalid('expected_date precedes order_date.');
        }
        if (isset($data['currency']) && !preg_match('/^[A-Z]{3}$/D', $data['currency'])) {
            $this->invalid('currency must be a three-letter uppercase code.');
        }
        if (!empty($data['customer_email']) && !filter_var($data['customer_email'], FILTER_VALIDATE_EMAIL)) {
            $this->invalid('Invalid customer email.');
        }
        if (!empty($data['website']) && (!filter_var($data['website'], FILTER_VALIDATE_URL) || !in_array(parse_url($data['website'], PHP_URL_SCHEME), ['http', 'https'], true))) {
            $this->invalid('Invalid website.');
        }
    }

    private function fields(array $data, array $allowed): void
    {
        $unknown = array_diff(array_keys($data), $allowed);
        if ($unknown) {
            $this->invalid('Unsupported fields: '.implode(', ', $unknown));
        }
    }

    private function money(mixed $value): string
    {
        return $this->totals->money($value);
    }

    private function integer(array $data, string $field): int
    {
        if (!isset($data[$field]) || !is_int($data[$field]) || abs($data[$field]) > 1000000000) {
            $this->invalid($field.' must be an integer within +/- 1000000000.');
        }

        return $data[$field];
    }

    private function positive(array $data, string $field): int
    {
        $n = $this->integer($data, $field);
        if ($n < 1) {
            $this->invalid($field.' must be positive.');
        }

        return $n;
    }

    private function state(Document $doc, array $allowed): void
    {
        if (!in_array($doc->status, $allowed, true)) {
            $this->invalid('Action is not allowed in status '.$doc->status.'.');
        }
    }

    private function invalid(string $message): never
    {
        throw new UnprocessableEntityHttpException($message);
    }

    public function view(object $record): array
    {
        $result = [];
        foreach (get_object_vars($record) as $key => $value) {
            if ('vendorNumberKey' === $key || ($record instanceof Product && 'parent' === $key)) {
                continue;
            }
            $key = strtolower(preg_replace('/[A-Z]/', '_$0', $key));
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format(DATE_ATOM);
            } elseif (null === $value && in_array($key, ['parent', 'warehouse', 'supplier', 'product', 'location', 'item_receipt'], true)) {
                $key .= '_id';
            } elseif (is_object($value)) {
                $key .= '_id';
                $value = $value->id;
            }
            $result[$key] = $value;
        }
        if ($record instanceof Warehouse) {
            foreach (['stock_posting_location_id', 'address', 'city', 'state', 'zip_code', 'country', 'phone', 'email', 'notes'] as $field) {
                unset($result['details'][$field]);
            }
        }
        if ($record instanceof SalesChannel) {
            $result['is_selectable'] = $record->isActive;
        }
        if ($record instanceof Location) {
            $result['is_selectable'] = $record->isSelectable();
            $result['warehouse_name'] = $record->warehouse?->name;
        }
        if ($record instanceof Balance) {
            $result['reserved_quantity'] = $this->ledger->reserved($record->product, $record->location);
            $result['available_quantity'] = $record->quantity - $result['reserved_quantity'];
        }
        if ($record instanceof Product) {
            unset($result['details']['tracking'], $result['details']['options'], $result['details']['attributes'], $result['details']['_legacy_variation']);
            $result['stock'] = (int) $this->em->createQuery('SELECT SUM(b.quantity) FROM App\\Entity\\Inventory\\Balance b JOIN b.product p WHERE p = :product')->setParameter('product', $record)->getSingleScalarResult();
        }
        if ($record instanceof Document && 'purchase-orders' === $record->kind) {
            $result['order_date'] = $record->details['order_date'] ?? $record->createdAt->format('Y-m-d');
            $warehouse = $this->purchaseOrderWarehouse->warehouse($record);
            $result['warehouse_id'] = $warehouse?->id;
            $result['warehouse'] = $warehouse?->name;
            $result['stock_location_id'] = $warehouse?->id;
            $result['edit_token'] = PurchaseOrderEditing::token($record);
            unset($result['details']['approval_required'], $result['details']['approval_status'], $result['details']['approval_reason'], $result['details']['vendor_number']);
            foreach ($result['details']['receipts'] ?? [] as $index => $receipt) {
                $result['details']['receipts'][$index]['items'] = array_map(
                    static fn (array $line) => array_diff_key($line, ['receiving_location_id' => true, 'location' => true]),
                    $receipt['items'] ?? [],
                );
            }
            $this->loadLineProducts($record->items);
            $result['items'] = array_map(function ($line) {
                $product = $this->getProduct($line['product_variant_id'] ?? $line['product_id']);

                return $line + ['sku' => $product->sku, 'name' => $product->name, 'description' => $product->description, 'line_amount' => DecimalAmount::value(\Brick\Math\BigDecimal::of($line['unit_price'])->multipliedBy($line['quantity']))];
            }, $record->items);
        }
        if ($record instanceof Document && 'orders' === $record->kind && null !== $record->salesOrderVersion()) {
            $pointId = $record->details['location_id'] ?? null;
            $site = $pointId ? $this->em->find(Location::class, $pointId)?->warehouse : null;
            $result['stock_location_id'] = $site?->id;
            $result['stock_location'] = $site?->name;
            $result['edit_token'] = SalesOrderWorkflow::token($record);
            $result['fulfillment_quantity'] = array_sum(array_column($record->items, 'shipped_quantity'));
            $commitments = [];
            $location = $pointId ? $this->em->find(Location::class, $pointId) : null;
            foreach ($result['items'] as &$line) {
                $productId = $line['product_variant_id'] ?? $line['product_id'];
                $commitments[$productId] ??= $location
                    ? array_column(array_filter(
                        $this->ledger->commitments($this->getProduct($productId), $location),
                        static fn (array $row) => $row['order_number'] === $record->number,
                    ), null, 'line_key')
                    : [];
                $allocation = $commitments[$productId][$line['id']] ?? [];
                $line['committed_quantity'] = $allocation['quantity'] ?? 0;
                $line['backordered_quantity'] = ($allocation['demand'] ?? 0) - $line['committed_quantity'];
            }
            unset($line);
            $result['order_date'] = $record->details['order_date'] ?? $record->createdAt->format('Y-m-d');
            $result['customer_name'] = $record->details['customer_name'] ?? '';
            $result['customer_email'] = $record->details['customer_email'] ?? '';
            $result['customer_address'] = $record->details['customer_address'] ?? '';
            $channelId = $record->details['sales_channel_id'] ?? null;
            $result['sales_channel_id'] = $channelId;
            $result['sales_channel'] = $channelId ? $this->em->find(SalesChannel::class, $channelId)?->name : null;
            $result['channel_order_number'] = $record->details['channel_order_number'] ?? null;
        }
        if ($record instanceof Document) {
            $result = array_replace($result, $this->totals->calculate($record->items, $record->details));
            if ('orders' === $record->kind) {
                $paid = \Brick\Math\BigDecimal::of('0.00');
                foreach ($record->details['payments'] ?? [] as $payment) {
                    $paid = 'pay' === $payment['type'] ? $paid->plus($payment['amount']) : $paid->minus($payment['amount']);
                }
                $result['amount_paid'] = (string) $paid;
                $result['balance_due'] = (string) \Brick\Math\BigDecimal::of($result['total'])->minus($paid);
                $result['payment_status'] = $paid->isZero() ? 'unpaid' : ($paid->isLessThan($result['total']) ? 'partial' : ($paid->isEqualTo($result['total']) ? 'paid' : 'overpaid'));
            }
        }

        if ($record instanceof Document && 'orders' === $record->kind) {
            $result['items'] = array_map(static function (array $line): array {
                unset($line['historical_restocked_quantity']);

                return $line;
            }, $result['items']);
        }

        return $record instanceof Document ? ProductIdentity::flatten($result) : $result;
    }
}
