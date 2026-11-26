<?php

declare(strict_types=1);

namespace App\Dto\Inventory;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ItemReceiptEditPayload
{
    public function __construct(
        #[Assert\All([new Assert\Collection(fields: [
            'id' => new Assert\Required([new Assert\Type('integer'), new Assert\Positive()]),
            'quantity_to_receive' => new Assert\Required([new Assert\Type('integer'), new Assert\Range(min: 0, max: 1000000000)]),
        ])])]
        public array $items,
        #[Assert\NotBlank] #[Assert\Regex('/^[a-f0-9]{64}$/D')] public string $edit_token,
        #[Assert\NotBlank] #[Assert\Uuid] public string $request_id,
        public bool $confirm_over_receipt = false,
    ) {
    }

    public function values(): array
    {
        return get_object_vars($this);
    }
}
