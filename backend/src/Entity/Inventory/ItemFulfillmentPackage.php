<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_item_fulfillment_package')]
#[ORM\UniqueConstraint(name: 'inv_fulfillment_package_key', columns: ['fulfillment_id', 'package_key'])]
class ItemFulfillmentPackage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ItemFulfillment::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public ItemFulfillment $fulfillment;

    #[ORM\Column(type: 'integer')]
    public int $packageKey = 1;

    #[ORM\Column(type: 'string', length: 255)]
    public string $trackingNumber = '';

    #[ORM\Column(type: 'string', length: 255)]
    public string $description = '';

    #[ORM\Column(type: 'decimal', precision: 14, scale: 4)]
    public string $weight = '0.0000';
}
