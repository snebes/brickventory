<?php

declare(strict_types=1);

namespace App\Dto\Inventory;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class PurchaseOrderPastePayload
{
    public function __construct(
        #[Assert\Count(min: 1, max: 500)]
        #[Assert\All([new Assert\Collection(fields: [
            'item' => new Assert\Required([new Assert\Type('string'), new Assert\Length(max: 255)]),
            'quantity' => new Assert\Required([new Assert\Type('string'), new Assert\Length(max: 100)]),
            'rate' => new Assert\Required([new Assert\Type('string'), new Assert\Length(max: 100)]),
            'product_id' => new Assert\Optional([new Assert\Type('integer'), new Assert\Positive()]),
        ])])]
        public array $rows = [],
        #[Assert\Positive] public ?int $supplier_id = null,
        #[Assert\Regex('/^[A-Z]{3}$/D')] public ?string $currency = null,
    ) {
    }
}
