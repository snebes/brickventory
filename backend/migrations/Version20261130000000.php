<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Use stock locations for receiving and fulfillment; remove purchase-order receiving-bin overrides.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'This migration targets MariaDB or MySQL.');
        $schemaManager = $this->connection->createSchemaManager();
        if (!$schemaManager->introspectTableByUnquotedName('inv_item_fulfillment')->hasColumn('warehouse_id')) {
            $this->addSql('ALTER TABLE inv_item_fulfillment ADD warehouse_id INT DEFAULT NULL, ADD INDEX IDX_19070FB95080ECDE (warehouse_id), ADD CONSTRAINT FK_19070FB95080ECDE FOREIGN KEY (warehouse_id) REFERENCES inv_warehouse (id) ON DELETE RESTRICT');
        }
        $this->addSql('UPDATE inv_item_fulfillment f JOIN inv_location p ON p.id=f.location_id SET f.warehouse_id=p.warehouse_id WHERE f.warehouse_id IS NULL AND p.warehouse_id IS NOT NULL');
        $this->addSql(<<<'SQL'
            UPDATE inv_item_receipt r
            JOIN (
                SELECT rl.receipt_id, MIN(l.warehouse_id) AS warehouse_id
                FROM inv_item_receipt_line rl JOIN inv_location l ON l.id=rl.receiving_location_id
                GROUP BY rl.receipt_id
                HAVING COUNT(l.warehouse_id)=COUNT(*) AND COUNT(DISTINCT l.warehouse_id)=1
            ) source ON source.receipt_id=r.id
            SET r.warehouse_id=source.warehouse_id
            WHERE r.warehouse_id IS NULL
            SQL);

        $this->addSql(<<<'SQL'
            UPDATE inv_warehouse w JOIN inv_location p
              ON p.id=JSON_UNQUOTE(JSON_EXTRACT(w.details, '$.receiving_location_id')) AND p.warehouse_id=w.id
            SET w.details=JSON_SET(w.details, '$.stock_posting_location_id', p.id)
            WHERE JSON_EXTRACT(w.details, '$.stock_posting_location_id') IS NULL
            SQL);
        $this->addSql("UPDATE inv_warehouse SET details=JSON_REMOVE(details, '$.receiving_location_id') WHERE JSON_CONTAINS_PATH(details, 'one', '$.receiving_location_id')");
        $this->addSql(<<<'SQL'
            UPDATE inv_location p JOIN inv_warehouse w ON w.id=p.warehouse_id
            SET p.name=w.name, p.details=JSON_SET(JSON_REMOVE(p.details, '$.warehouse_receiving'), '$.managed_stock_posting', 1)
            WHERE JSON_CONTAINS_PATH(p.details, 'one', '$.warehouse_receiving')
            SQL);

        foreach ($this->connection->iterateAssociative('SELECT document_id, extra_details FROM inv_purchase_order') as $row) {
            $details = json_decode($row['extra_details'], true, flags: JSON_THROW_ON_ERROR);
            $updated = $details;
            unset($updated['receiving_bin_id'], $updated['use_default_receiving_bin']);
            if (isset($updated['_fields'])) {
                $updated['_fields'] = array_values(array_diff($updated['_fields'], ['receiving_bin_id', 'use_default_receiving_bin']));
            }
            if ($updated !== $details) {
                $this->addSql('UPDATE inv_purchase_order SET extra_details = ? WHERE document_id = ?', [json_encode($updated, JSON_THROW_ON_ERROR), $row['document_id']]);
            }
        }
        $this->addSql("UPDATE inv_document SET details=JSON_REMOVE(details, '$.receiving_bin_id', '$.use_default_receiving_bin') WHERE kind='purchase-orders' AND JSON_CONTAINS_PATH(details, 'one', '$.receiving_bin_id', '$.use_default_receiving_bin')");
        if ($schemaManager->introspectTableByUnquotedName('inv_purchase_order')->hasColumn('receiving_bin_id')) {
            $this->addSql('ALTER TABLE inv_purchase_order DROP FOREIGN KEY FK_INV_PO_RECEIVING_BIN, DROP INDEX IDX_INV_PO_RECEIVING_BIN, DROP COLUMN receiving_bin_id');
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Purchase-order receiving-bin overrides and location configuration were removed.');
    }
}
