<?php

declare(strict_types=1);

namespace App\Entity\Inventory;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inv_sales_order_line')]
#[ORM\UniqueConstraint(name: 'inv_so_line_key', columns: ['sales_order_id', 'line_key'])]
#[ORM\UniqueConstraint(name: 'inv_so_line_owner', columns: ['id', 'sales_order_id'])]
#[ORM\Index(name: 'inv_so_line_position', columns: ['sales_order_id', 'removed_at', 'position', 'id'])]
#[ORM\Index(name: 'inv_so_line_demand', columns: ['product_id', 'is_closed', 'sales_order_id'])]
class SalesOrderLine
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SalesOrder::class)]
    #[ORM\JoinColumn(referencedColumnName: 'document_id', nullable: false, onDelete: 'RESTRICT')]
    public SalesOrder $salesOrder;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public Product $product;

    #[ORM\Column(type: 'bigint')]
    public int $lineKey = 1;

    #[ORM\Column(type: 'integer')]
    public int $position = 0;

    #[ORM\Column(type: 'string', length: 255)]
    public string $skuSnapshot = '';

    #[ORM\Column(type: 'string', length: 255)]
    public string $nameSnapshot = '';

    #[ORM\Column(type: 'integer')]
    public int $quantity = 1;

    #[ORM\Column(type: 'bigint')]
    public int $pickedQuantity = 0;

    #[ORM\Column(type: 'bigint')]
    public int $packedQuantity = 0;

    #[ORM\Column(type: 'bigint')]
    public int $shippedQuantity = 0;

    #[ORM\Column(type: 'bigint')]
    public int $legacyUnshippedQuantity = 0;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    public int $releasedQuantity = 0;

    // The stock ledger owns this value under the product lock.
    #[ORM\Column(type: 'integer', insertable: false, updatable: false, options: ['default' => 0])]
    private int $committedQuantity = 0;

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

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $removedAt = null;

    #[ORM\Column(type: 'json')]
    public array $trackingDetails = [];
}
