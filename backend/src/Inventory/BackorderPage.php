<?php

declare(strict_types=1);

namespace App\Inventory;

final class BackorderPage
{
    private \SplPriorityQueue $rows;
    private int $total = 0;
    private int $needed = 0;

    public function __construct(
        private readonly int $page = 1,
        private readonly int $perPage = BackorderedInventory::PAGE_SIZE,
        private readonly string $sort = 'quantity_needed',
        private readonly string $direction = 'desc',
    ) {
        $this->rows = new \SplPriorityQueue();
    }

    public function add(array $item): void
    {
        ++$this->total;
        $this->needed += $item['quantity_needed'];

        // Evict the last-ranked row first, breaking ties by ascending product ID.
        $value = $item[$this->sort];
        $this->rows->insert($item, ['desc' === $this->direction ? -$value : $value, $item['id']]);
        if ($this->rows->count() > $this->page * $this->perPage) {
            $this->rows->extract();
        }
    }

    public function toArray(): array
    {
        $rows = clone $this->rows;
        $offset = ($this->page - 1) * $this->perPage;
        $data = [];
        while ($rows->count() > $offset) {
            $data[] = $rows->extract();
        }

        return ['data' => array_reverse($data), 'meta' => [
            'total' => $this->total,
            'current_page' => $this->page,
            'per_page' => $this->perPage,
            'total_quantity_needed' => $this->needed,
        ]];
    }
}
