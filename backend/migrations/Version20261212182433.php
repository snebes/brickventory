<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212182433 extends AbstractMigration
{
    private const TABLES = [
        'bill_payment',
        'bill_payment_application',
        'cost_layer',
        'inventory_adjustment',
        'inventory_adjustment_line',
        'inventory_balance',
        'inventory_transfer',
        'inventory_transfer_line',
        'item',
        'item_category',
        'item_event',
        'item_fulfillment',
        'item_fulfillment_line',
        'item_receipt',
        'item_receipt_line',
        'landed_cost',
        'landed_cost_allocation',
        'layer_consumption',
        'location',
        'order_event',
        'physical_count',
        'physical_count_line',
        'purchase_order',
        'purchase_order_line',
        'sales_order',
        'sales_order_line',
        'vendor',
        'vendor_bill',
        'vendor_bill_line',
    ];

    public function getDescription(): string
    {
        return 'Drop the empty legacy accounting and inventory tables.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $tables = [];
        foreach (self::TABLES as $name) {
            if (!$schema->hasTable($name)) {
                continue;
            }

            $this->abortIf(
                false !== $this->connection->fetchOne("SELECT 1 FROM `$name` LIMIT 1"),
                sprintf('Legacy table %s contains data. Archive or migrate it before dropping the table.', $name),
            );
            $tables[$name] = $schema->getTable($name);
        }

        // cost_layer and item_receipt_line reference each other.
        foreach ($tables as $name => $table) {
            foreach ($table->getForeignKeys() as $key) {
                $constraint = $key->getObjectName()->toSQL($this->platform);
                $this->addSql($this->platform->getDropForeignKeySQL($constraint, $name));
            }
        }

        foreach (array_keys($tables) as $name) {
            $this->addSql($this->platform->getDropTableSQL($name));
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The legacy accounting and inventory schema has been retired.');
    }
}
