<?php

declare(strict_types=1);

namespace App\Inventory;

final readonly class BackorderedInventory
{
    public const PAGE_SIZE = 20;

    public function __construct(private ReplenishmentService $replenishment)
    {
    }

    public static function item(array $product, int $stock, int $reserved, int $incoming): ?array
    {
        $available = $stock - $reserved;

        return $available < 0 ? ['id' => (int) $product['id'], 'sku' => $product['sku'], 'name' => $product['name'], 'available_quantity' => $available, 'on_order_quantity' => $incoming, 'quantity_needed' => -$available] : null;
    }

    /** Ordered by product ID; retain no full-catalog result array. */
    public function rows(): \Generator
    {
        foreach ($this->replenishment->catalogBatches() as $batch) {
            foreach ($batch['products'] as $product) {
                $id = (int) $product['id'];
                $item = self::item($product, $batch['stock'][$id] ?? 0, $batch['reserved'][$id] ?? 0, $batch['incoming'][$id] ?? 0);
                if ($item) {
                    yield $item;
                }
            }
        }
    }

    public function page(int $page, int $perPage, string $sort, string $direction): array
    {
        $result = new BackorderPage($page, $perPage, $sort, $direction);
        foreach ($this->rows() as $item) {
            $result->add($item);
        }

        return $result->toArray();
    }
}
