<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_item_receipt_line')]
#[ORM\UniqueConstraint(name: 'inv_receipt_line_source', columns: ['receipt_id', 'purchase_order_line_id'])]
#[ORM\UniqueConstraint(name: 'inv_receipt_line_key', columns: ['receipt_id', 'receipt_line_key'])]
#[ORM\UniqueConstraint(name: 'inv_receipt_line_owner', columns: ['id', 'receipt_id'])]
class ItemReceiptLine
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ItemReceipt::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public ItemReceipt $receipt;

    #[ORM\ManyToOne(targetEntity: PurchaseOrder::class)]
    #[ORM\JoinColumn(referencedColumnName: 'document_id', nullable: false, onDelete: 'RESTRICT')]
    public PurchaseOrder $purchaseOrder;

    #[ORM\ManyToOne(targetEntity: PurchaseOrderLine::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public PurchaseOrderLine $purchaseOrderLine;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public Product $product;

    #[ORM\ManyToOne(targetEntity: Location::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public Location $receivingLocation;

    #[ORM\Column(type: 'bigint')]
    public int $receiptLineKey = 1;

    #[ORM\Column(type: 'integer')]
    public int $position = 0;

    #[ORM\Column(type: 'bigint')]
    public int $quantity = 0;

    #[ORM\Column(type: 'decimal', precision: 14, scale: 4, nullable: true)]
    public ?string $unitCost = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $removedAt = null;

    #[ORM\Column(type: 'json')]
    public array $snapshot = [];
}
