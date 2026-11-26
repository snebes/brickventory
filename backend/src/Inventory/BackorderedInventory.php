<?php

declare(strict_types=1);

namespace App\Inventory;

final readonly class BackorderedInventory
{
    public const PAGE_SIZE = 20;

    public function __construct(private ReplenishmentService $replenishment)
    {
    }

    public static function item(array $product, int $stock, int $reserved): ?array
    {
        $available = $stock - $reserved;

        return $available < 0 ? ['id' => (int) $product['id'], 'sku' => $product['sku'], 'name' => $product['name'], 'available_quantity' => $available, 'quantity_needed' => -$available] : null;
    }

    public static function emptyPage(int $page = 1, int $perPage = self::PAGE_SIZE): array
    {
        return ['data' => [], 'meta' => ['total' => 0, 'current_page' => $page, 'per_page' => $perPage, 'total_quantity_needed' => 0]];
    }

    public static function append(array &$result, array $item): void
    {
        $index = $result['meta']['total']++;
        $result['meta']['total_quantity_needed'] += $item['quantity_needed'];
        $offset = ($result['meta']['current_page'] - 1) * $result['meta']['per_page'];
        if ($index >= $offset && count($result['data']) < $result['meta']['per_page']) {
            $result['data'][] = $item;
        }
    }

    /** Ordered by product ID; retain no full-catalog result array. */
    public function rows(): \Generator
    {
        foreach ($this->replenishment->catalogBatches() as $batch) {
            foreach ($batch['products'] as $product) {
                $id = (int) $product['id'];
                $item = self::item($product, $batch['stock'][$id] ?? 0, $batch['reserved'][$id] ?? 0);
                if ($item) {
                    yield $item;
                }
            }
        }
    }

    public function page(int $page, int $perPage): array
    {
        $result = self::emptyPage($page, $perPage);
        foreach ($this->rows() as $item) {
            self::append($result, $item);
        }

        return $result;
    }
}
