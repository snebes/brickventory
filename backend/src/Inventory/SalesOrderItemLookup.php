<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Dto\Inventory\PurchaseOrderItemQuery;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

final readonly class SalesOrderItemLookup
{
    public function __construct(private EntityManagerInterface $em, private DocumentTotals $money)
    {
    }

    /** Exact, bounded lookups keep a pasted name's ambiguity visible instead of guessing. */
    public function exactMatches(array $identifiers, array $selectedIds): array
    {
        $codes = array_values(array_unique(array_filter(array_map(static fn ($code) => mb_strtolower(trim($code)), $identifiers), static fn ($code) => '' !== $code)));
        $selected = array_fill_keys($selectedIds, true);
        $matches = [];
        foreach (array_chunk($codes, 500) as $batch) {
            $wanted = array_fill_keys($batch, true);
            $query = $this->em->getConnection()->createQueryBuilder()->select('p.id', 'p.element_ids', 'p.sku', 'p.name', 'p.price', 'p.is_active')->from('inv_product', 'p')->where('p.is_active=1')->andWhere('(LOWER(TRIM(p.sku)) IN (:codes) OR LOWER(TRIM(p.name)) IN (:codes) OR '.ElementIdLookup::predicate($this->em->getConnection(), $batch).')')->setParameter('codes', $batch, ArrayParameterType::STRING);
            foreach ($query->executeQuery()->iterateAssociative() as $row) {
                $item = ['id' => (int) $row['id'], 'sku' => $row['sku'], 'name' => $row['name'], 'supplier_sku' => '', 'is_active' => true, 'default_rate' => $this->money->money($row['price']), 'rate_source' => 'item'];
                foreach (array_unique([mb_strtolower(trim($row['sku'])), mb_strtolower(trim($row['name'])), ...json_decode($row['element_ids'] ?? '[]', true, flags: JSON_THROW_ON_ERROR)]) as $code) {
                    if (isset($wanted[$code])) {
                        $matches[$code] ??= ['count' => 0, 'item' => $item, 'selected' => []];
                        ++$matches[$code]['count'];
                        if (isset($selected[$item['id']])) {
                            $matches[$code]['selected'][$item['id']] = $item;
                        }
                    }
                }
            }
        }

        return $matches;
    }

    public function search(PurchaseOrderItemQuery $query): array
    {
        $qb = $this->em->getConnection()->createQueryBuilder()->from('inv_product', 'p');
        if (null !== $query->ids) {
            $qb->where('p.id IN (:ids)')->setParameter('ids', array_unique(array_map('intval', explode(',', $query->ids))), ArrayParameterType::INTEGER);
        } else {
            $qb->where('p.is_active=1');
        }
        if ('' !== trim($query->search)) {
            $qb->andWhere("(LOWER(p.sku) LIKE :q ESCAPE '!' OR LOWER(p.name) LIKE :q ESCAPE '!'".(ctype_digit(trim($query->search)) ? " OR p.element_ids LIKE :q" : "").")")->setParameter('q', '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($query->search))).'%');
        }
        $total = (int) (clone $qb)->select('COUNT(p.id)')->fetchOne();
        $limit = $query->ids ? 500 : $query->per_page;
        $rows = $qb->select('p.id', 'p.sku', 'p.name', 'p.price', 'p.is_active')->orderBy('p.sku')->addOrderBy('p.id')->setFirstResult($query->ids ? 0 : ($query->page - 1) * $limit)->setMaxResults($limit)->fetchAllAssociative();

        return ['data' => array_map(fn ($p) => ['id' => (int) $p['id'], 'sku' => $p['sku'], 'name' => $p['name'], 'supplier_sku' => '', 'is_active' => (bool) $p['is_active'], 'default_rate' => $this->money->money($p['price']), 'rate_source' => 'item'], $rows), 'meta' => ['total' => $total, 'current_page' => $query->page, 'per_page' => $limit]];
    }
}
