<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_pick_a_brick_price')]
class PickABrickPrice
{
    #[ORM\Id]
    #[ORM\Column(length: 100)]
    public string $elementId;

    #[ORM\Column(nullable: true)]
    public ?string $colorFamily = null;

    #[ORM\Column(nullable: true)]
    public ?string $partName = null;

    #[ORM\Column(nullable: true)]
    public ?string $category = null;

    #[ORM\Column(nullable: true)]
    public ?string $subcategory = null;

    #[ORM\ManyToOne(targetEntity: PickABrickColor::class)]
    public ?PickABrickColor $color = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $designId = null;

    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $imageUrl = null;

    #[ORM\Column]
    public int $usdCents;

    #[ORM\Column(length: 32)]
    public string $availability;

    #[ORM\Column]
    public \DateTimeImmutable $fetchedAt;
}
