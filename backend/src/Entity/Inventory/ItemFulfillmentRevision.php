<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_item_fulfillment_revision')]
#[ORM\UniqueConstraint(name: 'inv_fulfillment_revision', columns: ['fulfillment_id', 'version'])]
class ItemFulfillmentRevision
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ItemFulfillment::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public ItemFulfillment $fulfillment;

    #[ORM\Column(type: 'bigint')]
    public int $version = 1;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(length: 36, nullable: true, unique: true)]
    public ?string $requestId = null;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $requestHash = null;

    #[ORM\Column(type: 'json')]
    public array $payload = [];
}
