<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_item_fulfillment')]
#[ORM\UniqueConstraint(name: 'inv_fulfillment_key', columns: ['sales_order_id', 'fulfillment_key'])]
#[ORM\UniqueConstraint(name: 'inv_fulfillment_owner', columns: ['id', 'sales_order_id'])]
#[ORM\Index(name: 'inv_fulfillment_queue', columns: ['status', 'created_at', 'id'])]
class ItemFulfillment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SalesOrder::class)]
    #[ORM\JoinColumn(referencedColumnName: 'document_id', nullable: false, onDelete: 'RESTRICT')]
    public SalesOrder $salesOrder;

    #[ORM\ManyToOne(targetEntity: Location::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public Location $location;

    #[ORM\Column(type: 'string', length: 100, unique: true)]
    public string $number = '';

    #[ORM\Column(type: 'bigint')]
    public int $fulfillmentKey = 1;

    #[ORM\Column(type: 'string', length: 15)]
    public string $status = 'picked';

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $fulfillmentDate = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $pickedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $packedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $shippedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(type: 'string', length: 255)]
    public string $carrier = '';

    #[ORM\Column(type: 'string', length: 255)]
    public string $trackingNumber = '';

    #[ORM\Column(type: 'string', length: 255)]
    public string $shippingMethod = '';

    #[ORM\Column(type: 'string', length: 255)]
    public string $reference = '';

    #[ORM\Column(type: 'text')]
    public string $memo = '';

    #[ORM\Column(type: 'bigint')]
    public int $version = 1;

    #[ORM\Column(length: 36, nullable: true, unique: true)]
    public ?string $requestId = null;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $requestHash = null;

    #[ORM\Column(type: 'json')]
    public array $snapshot = [];
}
