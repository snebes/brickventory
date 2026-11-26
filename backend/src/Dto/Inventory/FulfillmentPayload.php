<?php

declare(strict_types=1);

namespace App\Dto\Inventory;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class FulfillmentPayload
{
    public function __construct(
        #[Assert\NotBlank] #[Assert\Regex('/^[a-f0-9]{64}$/D')] public string $edit_token,
        #[Assert\NotBlank] #[Assert\Uuid] public string $request_id,
        #[Assert\All([new Assert\Collection(fields: [
            'id' => new Assert\Required([new Assert\Type('integer'), new Assert\Positive()]),
            'quantity' => new Assert\Required([new Assert\Type('integer'), new Assert\Range(min: 0, max: 1000000000)]),
        ])])] public ?array $items = null,
        #[Assert\Choice(choices: ['picked', 'packed', 'shipped', 'voided'])] public ?string $status = null,
        #[Assert\Date] public ?string $fulfillment_date = null,
        #[Assert\Length(max: 255)] public ?string $carrier = null,
        #[Assert\Length(max: 255)] public ?string $tracking_number = null,
        #[Assert\Length(max: 255)] public ?string $shipping_method = null,
        #[Assert\Length(max: 255)] public ?string $reference = null,
        #[Assert\Length(max: 4000)] public ?string $memo = null,
        #[Assert\All([new Assert\Collection(fields: [
            'tracking_number' => new Assert\Required([new Assert\Type('string'), new Assert\Length(max: 255)]),
            'description' => new Assert\Optional([new Assert\Type('string'), new Assert\Length(max: 255)]),
            'weight' => new Assert\Optional(),
        ])])] public ?array $packages = null,
    ) {
    }

    public function values(): array
    {
        return array_filter(get_object_vars($this), static fn ($v) => null !== $v);
    }
}
