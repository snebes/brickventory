<?php

declare(strict_types=1);

namespace App\Dto\Inventory;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ItemReceiptPayload
{
    public function __construct(
        #[Assert\Count(min: 1)] public array $items,
        #[Assert\NotBlank] #[Assert\Uuid] public string $request_id,
        #[Assert\NotBlank] #[Assert\Regex('/^[a-f0-9]{64}$/D')] public string $edit_token,
        #[Assert\Date] public ?string $received_date = null,
        #[Assert\Length(max: 255)] public string $reference = '',
        #[Assert\Length(max: 4000)] public string $notes = '',
        public bool $confirm_over_receipt = false,
    ) {
    }

    public function values(): array
    {
        return array_filter(get_object_vars($this), static fn ($value) => null !== $value);
    }
}
