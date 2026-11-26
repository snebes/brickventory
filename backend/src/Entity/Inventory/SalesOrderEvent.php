<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_sales_order_event')]
#[ORM\UniqueConstraint(name: 'inv_so_event_sequence', columns: ['sales_order_id', 'category', 'sequence'])]
#[ORM\Index(name: 'inv_so_event_date', columns: ['sales_order_id', 'created_at', 'id'])]
class SalesOrderEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SalesOrder::class)]
    #[ORM\JoinColumn(referencedColumnName: 'document_id', nullable: false, onDelete: 'RESTRICT')]
    public SalesOrder $salesOrder;

    #[ORM\ManyToOne(targetEntity: ItemFulfillment::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    public ?ItemFulfillment $fulfillment = null;

    #[ORM\Column(type: 'string', length: 30)]
    public string $category = '';

    #[ORM\Column(type: 'bigint')]
    public int $sequence = 0;

    #[ORM\Column(type: 'string', length: 40)]
    public string $eventType = '';

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(type: 'json')]
    public array $payload = [];
}
