<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_purchase_order_event')]
#[ORM\UniqueConstraint(name: 'inv_po_event_sequence', columns: ['purchase_order_id', 'category', 'sequence'])]
#[ORM\Index(name: 'inv_po_event_date', columns: ['purchase_order_id', 'created_at', 'id'])]
class PurchaseOrderEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(targetEntity: PurchaseOrder::class)]
    #[ORM\JoinColumn(referencedColumnName: 'document_id', nullable: false, onDelete: 'RESTRICT')]
    public PurchaseOrder $purchaseOrder;

    #[ORM\ManyToOne(targetEntity: ItemReceipt::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    public ?ItemReceipt $receipt = null;

    #[ORM\Column(type: 'string', length: 30)]
    public string $category = '';

    #[ORM\Column(type: 'integer')]
    public int $sequence = 0;

    #[ORM\Column(type: 'string', length: 40)]
    public string $eventType = '';

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(type: 'json')]
    public array $payload = [];
}
