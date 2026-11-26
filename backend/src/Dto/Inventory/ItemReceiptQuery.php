<?php

declare(strict_types=1);

namespace App\Dto\Inventory;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ItemReceiptQuery
{
    public function __construct(
        #[Assert\Positive] public ?int $purchase_order_id = null,
        #[Assert\Length(max: 255)] public string $search = '',
        #[Assert\Range(min: 1, max: 1000000000)] public int $page = 1,
        #[Assert\Range(min: 1, max: 100)] public int $per_page = 20,
        #[Assert\Choice(choices: ['id', 'created_at'])] public string $sort_by = 'id',
        #[Assert\Choice(choices: ['asc', 'desc'])] public string $sort_dir = 'desc',
        #[Assert\Date] public ?string $date_from = null,
        #[Assert\Date] public ?string $date_to = null,
    ) {
    }
}
