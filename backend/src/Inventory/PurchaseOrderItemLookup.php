<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Dto\Inventory\PurchaseOrderItemQuery;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class PurchaseOrderItemLookup
{
    public function __construct(
        private EntityManagerInterface $em,
        private InventoryService $inventory,
        private DocumentTotals $money,
        #[Autowire(env: 'default:dashboard_default_currency:INVENTORY_CURRENCY')]
        private string $currency,
    ) {
    }

    public function search(PurchaseOrderItemQuery $query): array
    {
        if (null !== $query->supplier_id) {
            $this->inventory->get('suppliers', $query->supplier_id);
        }
        $currency = $query->currency ?? (preg_match('/^[A-Z]{3}$/D', $this->currency) ? $this->currency : 'USD');
        $qb = $this->em->getConnection()->createQueryBuilder()->from('inv_product', 'p')
            ->leftJoin('p', 'inv_product_supplier', 'link', 'link.product_id = p.id AND link.supplier_id = :supplier')
            ->setParameter('supplier', $query->supplier_id ?? 0);
        if (null !== $query->ids) {
            // Batch resolution also includes inactive items already present on historical POs.
            $qb->where('p.id IN (:ids)')->setParameter('ids', array_unique(array_map('intval', explode(',', $query->ids))), ArrayParameterType::INTEGER);
        } else {
            $qb->where('p.is_active = :active')->setParameter('active', true);
        }
        if ('' !== trim($query->search)) {
            $qb->andWhere("(LOWER(p.sku) LIKE :search ESCAPE '!' OR LOWER(p.name) LIKE :search ESCAPE '!' OR LOWER(link.supplier_sku) LIKE :search ESCAPE '!'".(ctype_digit(trim($query->search)) ? " OR p.element_ids LIKE :search" : "").")")
                ->setParameter('search', '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($query->search))).'%');
        }
        $total = (int) (clone $qb)->select('COUNT(p.id)')->fetchOne();
        $limit = null !== $query->ids ? 500 : $query->per_page;
        $rows = $qb->select('p.id', 'p.sku', 'p.name', 'p.cost', 'p.is_active', 'link.supplier_sku', 'link.cost_price', 'link.currency')
            ->orderBy('p.sku')->addOrderBy('p.id')->setFirstResult(null !== $query->ids ? 0 : ($query->page - 1) * $limit)->setMaxResults($limit)->fetchAllAssociative();
        $data = array_map(fn ($row) => $this->item($row, $currency), $rows);

        return ['data' => $data, 'meta' => ['total' => $total, 'current_page' => null !== $query->ids ? 1 : $query->page, 'per_page' => $limit]];
    }

    /** Bounded memory even when many products share a vendor SKU. */
    public function exactMatches(array $identifiers, ?int $supplierId, ?string $currency, array $selectedIds): array
    {
        if (null !== $supplierId) {
            $this->inventory->get('suppliers', $supplierId);
        }
        $currency ??= preg_match('/^[A-Z]{3}$/D', $this->currency) ? $this->currency : 'USD';
        $codes = array_values(array_unique(array_filter(array_map(static fn ($code) => mb_strtolower(trim($code)), $identifiers), static fn ($code) => '' !== $code)));
        if (!$codes) {
            return [];
        }
        $selected = array_fill_keys($selectedIds, true);
        $matches = [];
        foreach (array_chunk($codes, 500) as $batch) {
            $wanted = array_fill_keys($batch, true);
            $query = $this->em->getConnection()->createQueryBuilder()->select('p.id', 'p.element_ids', 'p.sku', 'p.name', 'p.cost', 'p.is_active', 'link.supplier_sku', 'link.cost_price', 'link.currency')->from('inv_product', 'p')
                ->leftJoin('p', 'inv_product_supplier', 'link', 'link.product_id = p.id AND link.supplier_id = :supplier')
                ->where('p.is_active = :active')->andWhere('(LOWER(TRIM(p.sku)) IN (:codes) OR LOWER(TRIM(link.supplier_sku)) IN (:codes) OR '.ElementIdLookup::predicate($this->em->getConnection(), $batch).')')
                ->setParameter('supplier', $supplierId ?? 0)->setParameter('active', true)->setParameter('codes', $batch, ArrayParameterType::STRING);
            foreach ($query->executeQuery()->iterateAssociative() as $row) {
                $item = $this->item($row, $currency);
                foreach (array_unique([mb_strtolower(trim($item['sku'])), mb_strtolower(trim($item['supplier_sku'])), ...json_decode($row['element_ids'] ?? '[]', true, flags: JSON_THROW_ON_ERROR)]) as $code) {
                    if (!isset($wanted[$code])) {
                        continue;
                    }
                    $matches[$code] ??= ['count' => 0, 'item' => $item, 'selected' => []];
                    ++$matches[$code]['count'];
                    if (isset($selected[$item['id']])) {
                        $matches[$code]['selected'][$item['id']] = $item;
                    }
                }
            }
        }

        return $matches;
    }

    private function item(array $row, string $currency): array
    {
        $vendorRate = null !== $row['cost_price'] && $row['currency'] === $currency;

        return ['id' => (int) $row['id'], 'sku' => $row['sku'], 'name' => $row['name'], 'supplier_sku' => $row['supplier_sku'] ?? '', 'is_active' => (bool) $row['is_active'], 'default_rate' => $this->money->money($vendorRate ? $row['cost_price'] : $row['cost']), 'rate_source' => $vendorRate ? 'vendor' : 'item'];
    }
}
