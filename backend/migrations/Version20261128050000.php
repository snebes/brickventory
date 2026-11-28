<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128050000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove sales return documents and counters while preserving posted stock and reversal safeguards.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(!$platform instanceof AbstractMySQLPlatform, 'This migration targets MariaDB or MySQL.');

        $table = $this->connection->createSchemaManager()->introspectTableByUnquotedName('inv_sales_order_line');
        if ($table->hasColumn('returned_quantity')) {
            $this->addSql(<<<'SQL'
                UPDATE inv_sales_order_line
                SET tracking_details = JSON_SET(
                    CASE WHEN JSON_TYPE(tracking_details) = 'OBJECT' THEN tracking_details ELSE JSON_OBJECT() END,
                    '$.historical_restocked_quantity', returned_quantity
                )
                WHERE returned_quantity > 0
                SQL);
            $this->addSql("UPDATE inv_sales_order_line SET tracking_details = JSON_REMOVE(tracking_details, '$.returned_serials') WHERE JSON_CONTAINS_PATH(tracking_details, 'one', '$.returned_serials')");
            $dropCheck = $platform instanceof MariaDBPlatform ? 'DROP CONSTRAINT' : 'DROP CHECK';
            $this->addSql('ALTER TABLE inv_sales_order_line '.$dropCheck.' inv_so_line_values, DROP COLUMN returned_quantity, ADD CONSTRAINT inv_so_line_values CHECK (quantity>0 AND rate>=0 AND shipped_quantity>=0 AND legacy_unshipped_quantity>=0 AND legacy_unshipped_quantity<=quantity AND picked_quantity>=shipped_quantity AND packed_quantity>=shipped_quantity)');
        }

        foreach ($this->connection->iterateAssociative("SELECT id, items FROM inv_document WHERE kind = 'orders' AND (items LIKE '%\"returned_quantity\"%' OR items LIKE '%\"returned_serials\"%')") as $row) {
            $items = json_decode($row['items'], true, flags: JSON_THROW_ON_ERROR);
            foreach ($items as &$item) {
                if (($item['returned_quantity'] ?? 0) > 0) {
                    $item['historical_restocked_quantity'] = $item['returned_quantity'];
                }
                unset($item['returned_quantity'], $item['returned_serials']);
            }
            unset($item);
            $this->addSql('UPDATE inv_document SET items = ? WHERE id = ?', [json_encode($items, JSON_THROW_ON_ERROR), $row['id']]);
        }

        // Return requests used the shared document table. Posted inventory movements are independent.
        $this->addSql("DELETE FROM inv_document WHERE kind = 'order-returns'");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Sales return documents have been removed.');
    }
}
