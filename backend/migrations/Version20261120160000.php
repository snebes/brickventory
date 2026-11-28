<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Inventory\InventoryBuckets;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261120160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Expose live product inventory buckets by warehouse, including open sales demand and purchase supply.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE VIEW inv_product_warehouse_inventory AS '.InventoryBuckets::selectSql($this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform, false));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP VIEW inv_product_warehouse_inventory');
    }
}
