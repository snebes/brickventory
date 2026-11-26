<?php

// SPDX-License-Identifier: AGPL-3.0-only
// Adapted from Inventoros; see docs/upstream/Inventoros-NOTICE.

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_document')]
#[ORM\Index(name: 'inv_document_kind_status', columns: ['kind', 'status', 'id'])]
#[ORM\UniqueConstraint(name: 'inv_po_vendor_number_unique', columns: ['supplier_id', 'vendor_number_key'])]
class Document
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\Column(type: 'string', length: 30)]
    public string $kind = '';

    #[ORM\Column(type: 'string', length: 100, unique: true)]
    public string $number = '';

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $vendorNumber = null;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $vendorNumberKey = null;

    #[ORM\Column(type: 'string', length: 30)]
    public string $status = '';

    #[ORM\Column(name: 'details', type: 'json')]
    private array $legacyDetails = [];

    /** Compatibility working view; normalized PO/receipt tables own persistence. */
    public array $details = [];

    #[ORM\Column(name: 'items', type: 'json')]
    private array $legacyItems = [];

    /** Compatibility working view; normalized PO/receipt tables own persistence. */
    public array $items = [];

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    public ?Customer $customer = null;

    #[ORM\ManyToOne(targetEntity: Supplier::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    public ?Supplier $supplier = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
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

    private ?int $normalizedVersion = null;
    private ?int $salesVersion = null;

    public function salesOrderVersion(): ?int
    {
        return $this->salesVersion;
    }

    public function setSalesOrderVersion(int $version): void
    {
        $this->salesVersion = $version;
    }

    public function purchaseOrderVersion(): ?int
    {
        return $this->normalizedVersion;
    }

    public function setPurchaseOrderVersion(int $version): void
    {
        $this->normalizedVersion = $version;
    }
}
