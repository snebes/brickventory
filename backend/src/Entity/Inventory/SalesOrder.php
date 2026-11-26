<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_sales_order')]
#[ORM\Index(name: 'inv_so_customer_date', columns: ['customer_id', 'order_date', 'document_id'])]
#[ORM\Index(name: 'inv_so_location_date', columns: ['location_id', 'expected_ship_date', 'document_id'])]
class SalesOrder
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: Document::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public Document $document;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    public ?Customer $customer = null;

    #[ORM\ManyToOne(targetEntity: Location::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public Location $location;

    #[ORM\Column(type: 'string', length: 255)]
    public string $customerName = '';

    #[ORM\Column(type: 'string', length: 255)]
    public string $customerEmail = '';

    #[ORM\Column(type: 'text')]
    public string $customerAddress = '';

    #[ORM\Column(type: 'string', length: 255)]
    public string $customerReference = '';

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $orderDate = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $expectedShipDate = null;

    #[ORM\Column(length: 3, nullable: true)]
    public ?string $currencyCode = null;

    #[ORM\Column(type: 'string', length: 255)]
    public string $paymentTerms = '';

    #[ORM\Column(type: 'text')]
    public string $memo = '';

    #[ORM\Column(type: 'string', length: 30)]
    public string $stockMode = 'shipment';

    #[ORM\Column(type: 'decimal', precision: 14, scale: 4)]
    public string $taxAmount = '0.0000';

    #[ORM\Column(type: 'decimal', precision: 14, scale: 4)]
    public string $shippingAmount = '0.0000';

    #[ORM\Column(type: 'decimal', precision: 14, scale: 4)]
    public string $discountValue = '0.0000';

    #[ORM\Column(type: 'string', length: 10)]
    public string $discountType = 'fixed';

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
