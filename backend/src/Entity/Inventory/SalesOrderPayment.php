<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_sales_order_payment')]
#[ORM\UniqueConstraint(name: 'inv_so_payment_sequence', columns: ['sales_order_id', 'sequence'])]
class SalesOrderPayment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SalesOrder::class)]
    #[ORM\JoinColumn(referencedColumnName: 'document_id', nullable: false, onDelete: 'RESTRICT')]
    public SalesOrder $salesOrder;

    #[ORM\Column(type: 'bigint')]
    public int $sequence = 0;

    #[ORM\Column(type: 'string', length: 10)]
    public string $type = '';

    #[ORM\Column(type: 'decimal', precision: 14, scale: 4)]
    public string $amount = '0.0000';

    #[ORM\Column(type: 'string', length: 255)]
    public string $method = '';

    #[ORM\Column(type: 'string', length: 255)]
    public string $reference = '';

    #[ORM\Column(type: 'text')]
    public string $notes = '';

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $createdAt = null;
}
