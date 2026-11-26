<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_item_fulfillment_line')]
#[ORM\Index(name: 'inv_fulfillment_line_stock', columns: ['product_id', 'location_id', 'fulfillment_id'])]
#[ORM\UniqueConstraint(name: 'inv_fulfillment_line_source', columns: ['fulfillment_id', 'sales_order_line_id'])]
#[ORM\UniqueConstraint(name: 'inv_fulfillment_line_key', columns: ['fulfillment_id', 'line_key'])]
#[ORM\UniqueConstraint(name: 'inv_fulfillment_line_sales_owner', columns: ['id', 'sales_order_line_id'])]
#[ORM\UniqueConstraint(name: 'inv_fulfillment_line_owner', columns: ['id', 'fulfillment_id'])]
class ItemFulfillmentLine
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ItemFulfillment::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public ItemFulfillment $fulfillment;

    #[ORM\ManyToOne(targetEntity: SalesOrder::class)]
    #[ORM\JoinColumn(referencedColumnName: 'document_id', nullable: false, onDelete: 'RESTRICT')]
    public SalesOrder $salesOrder;

    #[ORM\ManyToOne(targetEntity: SalesOrderLine::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public SalesOrderLine $salesOrderLine;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public Product $product;

    #[ORM\ManyToOne(targetEntity: Location::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public Location $location;

    #[ORM\Column(type: 'bigint')]
    public int $lineKey = 1;

    #[ORM\Column(type: 'integer')]
    public int $position = 0;

    #[ORM\Column(type: 'bigint')]
    public int $quantity = 0;

    #[ORM\Column(type: 'bigint')]
    public int $legacyQuantity = 0;

    #[ORM\Column(type: 'decimal', precision: 14, scale: 4, nullable: true)]
    public ?string $unitRate = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $removedAt = null;

    #[ORM\Column(type: 'json')]
    public array $trackingDetails = [];
}
