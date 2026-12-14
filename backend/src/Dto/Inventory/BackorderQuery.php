<?php

declare(strict_types=1);

namespace App\Dto\Inventory;

use App\Inventory\BackorderedInventory;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class BackorderQuery
{
    public function __construct(
        #[Assert\Range(min: 1, max: 1000000000)] public int $page = 1,
        #[Assert\Range(min: 1, max: 100)] public int $per_page = BackorderedInventory::PAGE_SIZE,
        #[Assert\Choice(choices: ['quantity_needed', 'available_quantity', 'on_order_quantity'])] public string $sort = 'quantity_needed',
        #[Assert\Choice(choices: ['asc', 'desc'])] public string $direction = 'desc',
    ) {
    }
}
