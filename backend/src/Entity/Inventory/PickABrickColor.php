<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_pick_a_brick_color')]
class PickABrickColor
{
    #[ORM\Id]
    #[ORM\Column(length: 32)]
    public string $id;

    #[ORM\Column(nullable: true)]
    public ?string $name = null;

    #[ORM\Column(length: 16, nullable: true)]
    public ?string $colorHex = null;
}
