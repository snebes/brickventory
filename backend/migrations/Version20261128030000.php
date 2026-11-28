<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Inventory\InventoryBuckets;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128030000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track sales demand released when an item fulfillment is voided.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'This migration targets MariaDB or MySQL.');
        if (!$this->connection->createSchemaManager()->introspectTableByUnquotedName('inv_sales_order_line')->hasColumn('released_quantity')) {
            $this->addSql('ALTER TABLE inv_sales_order_line ADD released_quantity BIGINT DEFAULT 0 NOT NULL');
        }
        $this->addSql('CREATE OR REPLACE VIEW inv_product_warehouse_inventory AS '.InventoryBuckets::selectSql());
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM inv_sales_order_line WHERE released_quantity <> 0 LIMIT 1'), 'Released quantities must be resolved before rollback.');
        $this->addSql('CREATE OR REPLACE VIEW inv_product_warehouse_inventory AS '.InventoryBuckets::selectSql(false, false));
        $this->addSql('ALTER TABLE inv_sales_order_line DROP released_quantity');
    }
}
