<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_item_receipt')]
#[ORM\UniqueConstraint(name: 'inv_receipt_owner', columns: ['id', 'purchase_order_id'])]
#[ORM\Index(name: 'inv_receipt_po_date', columns: ['purchase_order_id', 'received_date', 'id'])]
class ItemReceipt
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 100, unique: true)]
    public string $number;

    #[ORM\ManyToOne(targetEntity: PurchaseOrder::class)]
    #[ORM\JoinColumn(name: 'purchase_order_id', referencedColumnName: 'document_id', nullable: false, onDelete: 'RESTRICT')]
    public PurchaseOrder $purchaseOrderRecord;

    public Document $purchaseOrder;

    #[ORM\Column(type: 'date_immutable')]
    public \DateTimeImmutable $receivedDate;

    #[ORM\Column(length: 255)]
    public string $reference = '';

    #[ORM\Column(type: 'text')]
    public string $notes = '';

    #[ORM\Column(name: 'items', type: 'json')]
    private array $legacyItems = [];

    /** Compatibility working view; normalized PO/receipt tables own persistence. */
    public array $items = [];

    #[ORM\Column(name: 'details', type: 'json')]
    private array $legacyDetails = [];

    /** Compatibility working view; normalized PO/receipt tables own persistence. */
    public array $details = [];

    #[ORM\Column(length: 36, nullable: true, unique: true)]
    public ?string $requestId = null;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $requestHash = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne(targetEntity: Warehouse::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    public ?Warehouse $warehouse = null;

    #[ORM\Column(length: 3, nullable: true)]
    public ?string $currencyCode = null;

    #[ORM\Column(length: 10)]
    public string $postingStatus = 'posted';

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    public int $storageVersion = 0;

    #[ORM\Column(type: 'bigint')]
    public int $version = 0;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(type: 'json')]
    public array $snapshotDetails = [];

    public function __construct()
    {
        $this->number = 'IR-'.strtoupper(bin2hex(random_bytes(6)));
        $this->createdAt = new \DateTimeImmutable();
        $this->receivedDate = new \DateTimeImmutable('today');
    }

    public function loadLegacyState(): void
    {
        $this->items = $this->legacyItems;
        $this->details = $this->legacyDetails;
    }

    public function saveLegacyState(): void
    {
        $this->legacyItems = $this->items;
        $this->legacyDetails = $this->details;
    }
}
