<?php

declare(strict_types=1);

namespace App\Dto\Inventory;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class FulfillmentQuery
{
    public function __construct(
        #[Assert\Positive] public int $page = 1,
        #[Assert\Range(min: 1, max: 100)] public int $per_page = 25,
        #[Assert\Length(max: 255)] public string $search = '',
        #[Assert\Choice(choices: ['', 'picked', 'packed', 'shipped', 'voided'])] public string $status = '',
        #[Assert\Positive] public ?int $order_id = null,
    ) {
    }
}
