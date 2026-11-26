<?php

declare(strict_types=1);

namespace App\Dto\Inventory;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class PurchaseOrderItemQuery
{
    public function __construct(
        #[Assert\Length(max: 255)] public string $search = '',
        #[Assert\Positive] public ?int $supplier_id = null,
        #[Assert\Regex('/^[A-Z]{3}$/D')] public ?string $currency = null,
        #[Assert\Range(min: 1, max: 1000000000)] public int $page = 1,
        #[Assert\Range(min: 1, max: 100)] public int $per_page = 20,
        #[Assert\Length(max: 5499)]
        #[Assert\Regex('/^[1-9]\d{0,9}(?:,[1-9]\d{0,9}){0,499}$/D')]
        public ?string $ids = null,
        #[Assert\Positive] public ?int $stock_location_id = null,
    ) {
    }
}
