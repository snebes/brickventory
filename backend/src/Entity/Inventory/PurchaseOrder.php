<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_purchase_order')]
#[ORM\UniqueConstraint(name: 'inv_purchase_order_vendor_ref', columns: ['vendor_id', 'vendor_number_key'])]
#[ORM\Index(name: 'IDX_INV_PO_RECEIVING_BIN', columns: ['receiving_bin_id'])]
#[ORM\Index(name: 'inv_po_vendor_date', columns: ['vendor_id', 'order_date', 'document_id'])]
#[ORM\Index(name: 'inv_po_warehouse_date', columns: ['warehouse_id', 'expected_receipt_date', 'document_id'])]
class PurchaseOrder
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: Document::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public Document $document;

    #[ORM\ManyToOne(targetEntity: Supplier::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public Supplier $vendor;

    #[ORM\ManyToOne(targetEntity: Warehouse::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    public ?Warehouse $warehouse = null;

    #[ORM\ManyToOne(targetEntity: Location::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    public ?Location $receivingBin = null;

    #[ORM\Column(type: 'string', length: 255)]
    public string $vendorNumber = '';

    #[ORM\Column(type: 'string', length: 64)]
    public string $vendorNumberKey = '';

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $orderDate = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $expectedReceiptDate = null;

    #[ORM\Column(length: 3, nullable: true)]
    public ?string $currencyCode = null;

    #[ORM\Column(type: 'string', length: 255)]
    public string $paymentTerms = '';

    #[ORM\Column(type: 'text')]
    public string $memo = '';

    #[ORM\Column(type: 'decimal', precision: 14, scale: 4)]
    public string $taxAmount = '0.0000';

    #[ORM\Column(type: 'decimal', precision: 14, scale: 4)]
    public string $shippingAmount = '0.0000';

    #[ORM\Column(type: 'decimal', precision: 14, scale: 4)]
    public string $discountValue = '0.0000';

    #[ORM\Column(type: 'string', length: 10)]
    public string $discountType = '';

    #[ORM\Column(type: 'decimal', precision: 38, scale: 4)]
    public string $subtotal = '0.0000';

    #[ORM\Column(type: 'decimal', precision: 38, scale: 4)]
    public string $discountTotal = '0.0000';

    #[ORM\Column(type: 'decimal', precision: 38, scale: 4)]
    public string $taxTotal = '0.0000';

    #[ORM\Column(type: 'decimal', precision: 38, scale: 4)]
    public string $total = '0.0000';

    #[ORM\Column(type: 'bigint')]
    public int $nextLineKey = 1;

    #[ORM\Column(type: 'bigint')]
    public int $version = 1;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(type: 'json')]
    public array $extraDetails = [];
}
