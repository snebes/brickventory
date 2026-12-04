<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Dto\Inventory\ItemReceiptQuery;
use App\Entity\Inventory\Document;
use App\Entity\Inventory\ItemReceipt;
use App\Entity\Inventory\Product;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ItemReceipts
{
    public function __construct(private ManagerRegistry $registry, private PurchaseOrderWarehouse $purchaseOrderWarehouse)
    {
    }

    private function manager(): EntityManagerInterface
    {
        $em = $this->registry->getManager();

        return $em->isOpen() ? $em : $this->registry->resetManager();
    }

    private function purchaseOrder(int $id): Document
    {
        $em = $this->manager();
        $po = $em->getRepository(Document::class)->findOneBy(['id' => $id, 'kind' => 'purchase-orders']) ?? throw new NotFoundHttpException('Purchase order not found.');
        $em->refresh($po);

        return $po;
    }

    public function draft(int $id): array
    {
        $po = $this->purchaseOrder($id);
        if (!in_array($po->status, ['pending_receipt', 'partially_received'], true)) {
            throw new ConflictHttpException('This purchase order is not open for receiving.');
        }
        $warehouse = $this->purchaseOrderWarehouse->warehouse($po) ?? throw new ConflictHttpException('Select a location on the purchase order before receiving.');
        if (!$warehouse->isActive) {
            throw new ConflictHttpException('The receiving location is inactive.');
        }
        $items = [];
        $ids = array_unique(array_map(static fn ($line) => $line['product_variant_id'] ?? $line['product_id'], $po->items));
        $products = [];
        foreach (array_chunk(array_values($ids), 500) as $batch) {
            foreach ($this->manager()->getRepository(Product::class)->createQueryBuilder('p')->addSelect('parent')->leftJoin('p.parent', 'parent')->where('p.id IN (:ids)')->setParameter('ids', $batch)->getQuery()->getResult() as $product) {
                $products[$product->id] = $product;
            }
        }
        foreach ($po->items as $line) {
            $remaining = $line['quantity'] - $line['received_quantity'];
            if (!empty($line['closed']) || $remaining <= 0) {
                continue;
            }
            $product = $products[$line['product_variant_id'] ?? $line['product_id']] ?? throw new ConflictHttpException('A purchase-order item no longer exists. Review the purchase order before receiving.');
            $items[] = ['id' => $line['id'], 'product_id' => $product->id, 'sku' => $product->sku, 'name' => $product->name, 'ordered_quantity' => $line['quantity'], 'received_quantity' => $line['received_quantity'], 'remaining_quantity' => $remaining, 'quantity_to_receive' => $remaining];
        }

        return ['purchase_order_id' => $po->id, 'purchase_order_number' => $po->number, 'vendor_number' => $po->vendorNumber, 'supplier' => $po->supplier?->name, 'edit_token' => PurchaseOrderEditing::token($po), 'received_date' => date('Y-m-d'), 'warehouse_id' => $warehouse->id, 'warehouse' => $warehouse->name, 'items' => $items];
    }

    public function listing(ItemReceiptQuery $query, ?int $poId = null): array
    {
        $poId ??= $query->purchase_order_id;
        if ($poId) {
            $this->purchaseOrder($poId);
        }
        $qb = $this->manager()->getRepository(ItemReceipt::class)->createQueryBuilder('r')->addSelect('po', 'header')->join('r.purchaseOrderRecord', 'header')->join('header.document', 'po');
        if ($poId) {
            $qb->andWhere('po.id = :po')->setParameter('po', $poId);
        }
        if ('' !== trim($query->search)) {
            $qb->andWhere('(LOWER(r.number) LIKE :q OR LOWER(r.reference) LIKE :q OR LOWER(po.number) LIKE :q OR LOWER(header.vendorNumber) LIKE :q)')->setParameter('q', '%'.mb_strtolower(trim($query->search)).'%');
        }
        if ($query->date_from) {
            $qb->andWhere('r.createdAt >= :from')->setParameter('from', new \DateTimeImmutable($query->date_from));
        }
        if ($query->date_to) {
            $qb->andWhere('r.createdAt < :to')->setParameter('to', (new \DateTimeImmutable($query->date_to))->modify('+1 day'));
        }
        $total = (int) (clone $qb)->select('COUNT(r.id)')->getQuery()->getSingleScalarResult();
        $rows = $qb->orderBy('r.'.('created_at' === $query->sort_by ? 'createdAt' : 'id'), strtoupper($query->sort_dir))->addOrderBy('r.id', strtoupper($query->sort_dir))->setFirstResult(($query->page - 1) * $query->per_page)->setMaxResults($query->per_page)->getQuery()->getResult();

        return ['data' => array_map($this->view(...), $rows), 'meta' => ['total' => $total, 'current_page' => $query->page, 'per_page' => $query->per_page]];
    }

    public function get(int $id): ItemReceipt
    {
        return $this->manager()->find(ItemReceipt::class, $id) ?? throw new NotFoundHttpException('Item receipt not found.');
    }

    public function view(ItemReceipt $receipt): array
    {
        $poLines = array_column($receipt->purchaseOrder->items, null, 'id');
        $items = array_map(static function ($line) use ($poLines) {
            unset($line['receiving_location_id'], $line['location']);
            $poLine = $poLines[$line['id']] ?? [];

            return $line + ['po_quantity' => $poLine['quantity'] ?? 0, 'other_received_quantity' => max(0, ($poLine['received_quantity'] ?? 0) - $line['quantity_to_receive'])];
        }, ProductIdentity::flatten($receipt->items));
        $history = array_map(static function (array $entry): array {
            $entry = array_intersect_key($entry, array_flip(['created_at', 'before', 'after', 'movement_ids', 'over_receipt_confirmed']));
            foreach (['before', 'after'] as $stage) {
                $entry[$stage] = array_map(static fn (array $line) => array_diff_key($line, ['receiving_location_id' => true, 'location' => true]), $entry[$stage] ?? []);
            }

            return $entry;
        }, $receipt->details['edit_history'] ?? []);

        return ['id' => $receipt->id, 'number' => $receipt->number, 'edit_token' => ItemReceiptEditing::token($receipt), 'can_edit' => (bool) $receipt->items, 'revision' => $receipt->details['revision'] ?? 0, 'updated_at' => $receipt->details['updated_at'] ?? null, 'history' => $history, 'status' => !empty($receipt->details['voided']) ? 'voided' : 'posted', 'warehouse_id' => $receipt->details['warehouse_id'] ?? null, 'warehouse' => $receipt->warehouse?->name ?? $receipt->details['warehouse_name'] ?? null, 'purchase_order_id' => $receipt->purchaseOrder->id, 'purchase_order_number' => $receipt->details['purchase_order_number'] ?? $receipt->purchaseOrder->number, 'vendor_number' => $receipt->details['vendor_number'] ?? null, 'supplier' => $receipt->details['supplier_name'] ?? null, 'received_date' => $receipt->receivedDate->format('Y-m-d'), 'created_at' => $receipt->createdAt->format(DATE_ATOM), 'reference' => $receipt->reference, 'notes' => $receipt->notes, 'currency' => $receipt->details['currency'] ?? null, 'total_quantity' => array_sum(array_column($receipt->items, 'quantity_to_receive')), 'items' => $items, 'legacy' => $receipt->details['legacy'] ?? false, 'over_receipt_confirmed' => $receipt->details['over_receipt_confirmed'] ?? false];
    }
}
