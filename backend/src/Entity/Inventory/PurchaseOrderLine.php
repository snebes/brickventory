<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_purchase_order_line')]
#[ORM\UniqueConstraint(name: 'inv_po_line_key', columns: ['purchase_order_id', 'line_key'])]
#[ORM\UniqueConstraint(name: 'inv_po_line_owner', columns: ['id', 'purchase_order_id'])]
#[ORM\Index(name: 'inv_po_line_position', columns: ['purchase_order_id', 'removed_at', 'position', 'id'])]
#[ORM\Index(name: 'inv_po_line_incoming', columns: ['product_id', 'is_closed', 'purchase_order_id'])]
class PurchaseOrderLine
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(targetEntity: PurchaseOrder::class)]
    #[ORM\JoinColumn(referencedColumnName: 'document_id', nullable: false, onDelete: 'RESTRICT')]
    public PurchaseOrder $purchaseOrder;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public Product $product;

    #[ORM\Column(type: 'bigint')]
    public int $lineKey = 1;

    #[ORM\Column(type: 'integer')]
    public int $position = 0;

    #[ORM\Column(type: 'string', length: 255)]
    public string $vendorSkuSnapshot = '';

    #[ORM\Column(type: 'string', length: 255)]
    public string $skuSnapshot = '';

    #[ORM\Column(type: 'string', length: 255)]
    public string $nameSnapshot = '';

    #[ORM\Column(type: 'text')]
    public string $description = '';

    #[ORM\Column(type: 'integer')]
    public int $quantity = 1;

    #[ORM\Column(type: 'bigint')]
    public int $receivedQuantity = 0;

    #[ORM\Column(type: 'decimal', precision: 14, scale: 4)]
    public string $rate = '0.0000';

    #[ORM\Column(type: 'decimal', precision: 14, scale: 4)]
    public string $taxAmount = '0.0000';

    #[ORM\Column(type: 'decimal', precision: 14, scale: 4)]
    public string $discountValue = '0.0000';

    #[ORM\Column(type: 'string', length: 10)]
    public string $discountType = 'fixed';

    #[ORM\Column(type: 'decimal', precision: 38, scale: 4)]
    public string $amount = '0.0000';

    #[ORM\Column(type: 'boolean')]
    public bool $isClosed = false;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $expectedReceiptDate = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $removedAt = null;

    #[ORM\Column(type: 'json')]
    public array $trackingDetails = [];
}
