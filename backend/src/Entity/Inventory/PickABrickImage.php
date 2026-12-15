<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_pick_a_brick_image')]
class PickABrickImage
{
    #[ORM\Id]
    #[ORM\Column(length: 100)]
    public string $elementId;

    #[ORM\Column(type: 'text', length: 4294967295)]
    public string $imageDataUri;
}
