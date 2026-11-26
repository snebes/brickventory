<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Inventory\DocumentTotals;
use App\Inventory\PurchaseOrderSchemaBackfill;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Normalizes purchasing only; existing JSON remains an untouched migration archive. */
final class Version20261120053935 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Normalize purchase-order headers/lines, receipt lines/revisions, audit events and stock movement links, preserving IDs and inventory.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function preUp(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform, 'This migration targets MySQL/MariaDB.');
        $report = (new PurchaseOrderSchemaBackfill($this->connection, new DocumentTotals()))->inspect();
        $this->abortIf((bool) $report['issues'], 'Reconcile purchase order data before migration: '.json_encode($report['issues'], JSON_THROW_ON_ERROR));
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS inv_item_receipt_line (id INT AUTO_INCREMENT NOT NULL, receipt_line_key BIGINT NOT NULL, position INT NOT NULL, quantity BIGINT NOT NULL, unit_cost NUMERIC(14, 4) DEFAULT NULL, removed_at DATETIME DEFAULT NULL, snapshot JSON NOT NULL, receipt_id INT NOT NULL, purchase_order_id INT NOT NULL, purchase_order_line_id INT NOT NULL, product_id INT NOT NULL, receiving_location_id INT NOT NULL, UNIQUE INDEX inv_receipt_line_source (receipt_id, purchase_order_line_id), UNIQUE INDEX inv_receipt_line_key (receipt_id, receipt_line_key), UNIQUE INDEX inv_receipt_line_owner (id, receipt_id), INDEX IDX_68603D032B5CA896 (receipt_id), INDEX IDX_68603D03A45D7E6A (purchase_order_id), INDEX IDX_68603D036D136516 (purchase_order_line_id), INDEX IDX_68603D034584665A (product_id), INDEX IDX_68603D03FF632301 (receiving_location_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE IF NOT EXISTS inv_item_receipt_revision (id INT AUTO_INCREMENT NOT NULL, revision BIGINT NOT NULL, created_at DATETIME DEFAULT NULL, request_id VARCHAR(36) DEFAULT NULL, request_hash VARCHAR(64) DEFAULT NULL, payload JSON NOT NULL, receipt_id INT NOT NULL, UNIQUE INDEX UNIQ_CBD1648C427EB8A5 (request_id), UNIQUE INDEX inv_receipt_revision (receipt_id, revision), INDEX IDX_CBD1648C2B5CA896 (receipt_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE IF NOT EXISTS inv_purchase_order (vendor_number VARCHAR(255) NOT NULL, vendor_number_key VARCHAR(64) NOT NULL, order_date DATE DEFAULT NULL, expected_receipt_date DATE DEFAULT NULL, currency_code VARCHAR(3) DEFAULT NULL, payment_terms VARCHAR(255) NOT NULL, memo LONGTEXT NOT NULL, tax_amount NUMERIC(14, 4) NOT NULL, shipping_amount NUMERIC(14, 4) NOT NULL, discount_value NUMERIC(14, 4) NOT NULL, discount_type VARCHAR(10) NOT NULL, subtotal NUMERIC(38, 4) NOT NULL, discount_total NUMERIC(38, 4) NOT NULL, tax_total NUMERIC(38, 4) NOT NULL, total NUMERIC(38, 4) NOT NULL, next_line_key BIGINT NOT NULL, version BIGINT NOT NULL, updated_at DATETIME DEFAULT NULL, extra_details JSON NOT NULL, document_id INT NOT NULL, vendor_id INT NOT NULL, warehouse_id INT DEFAULT NULL, INDEX inv_po_vendor_date (vendor_id, order_date, document_id), INDEX inv_po_warehouse_date (warehouse_id, expected_receipt_date, document_id), UNIQUE INDEX inv_purchase_order_vendor_ref (vendor_id, vendor_number_key), INDEX IDX_ECAD244FF603EE73 (vendor_id), INDEX IDX_ECAD244F5080ECDE (warehouse_id), PRIMARY KEY (document_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE IF NOT EXISTS inv_purchase_order_event (id INT AUTO_INCREMENT NOT NULL, category VARCHAR(30) NOT NULL, sequence INT NOT NULL, event_type VARCHAR(40) NOT NULL, created_at DATETIME DEFAULT NULL, payload JSON NOT NULL, purchase_order_id INT NOT NULL, INDEX inv_po_event_date (purchase_order_id, created_at, id), UNIQUE INDEX inv_po_event_sequence (purchase_order_id, category, sequence), INDEX IDX_64203F5AA45D7E6A (purchase_order_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE IF NOT EXISTS inv_purchase_order_line (id INT AUTO_INCREMENT NOT NULL, line_key BIGINT NOT NULL, position INT NOT NULL, vendor_sku_snapshot VARCHAR(255) NOT NULL, sku_snapshot VARCHAR(255) NOT NULL, name_snapshot VARCHAR(255) NOT NULL, description LONGTEXT NOT NULL, quantity INT NOT NULL, received_quantity BIGINT NOT NULL, rate NUMERIC(14, 4) NOT NULL, tax_amount NUMERIC(14, 4) NOT NULL, discount_value NUMERIC(14, 4) NOT NULL, discount_type VARCHAR(10) NOT NULL, amount NUMERIC(38, 4) NOT NULL, is_closed TINYINT NOT NULL, expected_receipt_date DATE DEFAULT NULL, removed_at DATETIME DEFAULT NULL, tracking_details JSON NOT NULL, purchase_order_id INT NOT NULL, product_id INT NOT NULL, INDEX inv_po_line_position (purchase_order_id, removed_at, position, id), INDEX inv_po_line_incoming (product_id, is_closed, purchase_order_id), UNIQUE INDEX inv_po_line_key (purchase_order_id, line_key), UNIQUE INDEX inv_po_line_owner (id, purchase_order_id), INDEX IDX_5AA941CFA45D7E6A (purchase_order_id), INDEX IDX_5AA941CF4584665A (product_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        if (!isset($schema->getTables()['inv_item_receipt_line']) || !array_filter($this->connection->createSchemaManager()->listTableForeignKeys('inv_item_receipt_line'), static fn ($key) => 'fk_68603d032b5ca896' === strtolower($key->getName()))) {
            $this->addSql('ALTER TABLE inv_item_receipt_line ADD CONSTRAINT FK_68603D032B5CA896 FOREIGN KEY (receipt_id) REFERENCES inv_item_receipt (id) ON DELETE RESTRICT');
        }
        if (!isset($schema->getTables()['inv_item_receipt_line']) || !array_filter($this->connection->createSchemaManager()->listTableForeignKeys('inv_item_receipt_line'), static fn ($key) => 'fk_68603d03a45d7e6a' === strtolower($key->getName()))) {
            $this->addSql('ALTER TABLE inv_item_receipt_line ADD CONSTRAINT FK_68603D03A45D7E6A FOREIGN KEY (purchase_order_id) REFERENCES inv_purchase_order (document_id) ON DELETE RESTRICT');
        }
        if (!isset($schema->getTables()['inv_item_receipt_line']) || !array_filter($this->connection->createSchemaManager()->listTableForeignKeys('inv_item_receipt_line'), static fn ($key) => 'fk_68603d036d136516' === strtolower($key->getName()))) {
            $this->addSql('ALTER TABLE inv_item_receipt_line ADD CONSTRAINT FK_68603D036D136516 FOREIGN KEY (purchase_order_line_id) REFERENCES inv_purchase_order_line (id) ON DELETE RESTRICT');
        }
        if (!isset($schema->getTables()['inv_item_receipt_line']) || !array_filter($this->connection->createSchemaManager()->listTableForeignKeys('inv_item_receipt_line'), static fn ($key) => 'fk_68603d034584665a' === strtolower($key->getName()))) {
            $this->addSql('ALTER TABLE inv_item_receipt_line ADD CONSTRAINT FK_68603D034584665A FOREIGN KEY (product_id) REFERENCES inv_product (id) ON DELETE RESTRICT');
        }
        if (!isset($schema->getTables()['inv_item_receipt_line']) || !array_filter($this->connection->createSchemaManager()->listTableForeignKeys('inv_item_receipt_line'), static fn ($key) => 'fk_68603d03ff632301' === strtolower($key->getName()))) {
            $this->addSql('ALTER TABLE inv_item_receipt_line ADD CONSTRAINT FK_68603D03FF632301 FOREIGN KEY (receiving_location_id) REFERENCES inv_location (id) ON DELETE RESTRICT');
        }
        if (!isset($schema->getTables()['inv_item_receipt_revision']) || !array_filter($this->connection->createSchemaManager()->listTableForeignKeys('inv_item_receipt_revision'), static fn ($key) => 'fk_cbd1648c2b5ca896' === strtolower($key->getName()))) {
            $this->addSql('ALTER TABLE inv_item_receipt_revision ADD CONSTRAINT FK_CBD1648C2B5CA896 FOREIGN KEY (receipt_id) REFERENCES inv_item_receipt (id) ON DELETE RESTRICT');
        }
        if (!isset($schema->getTables()['inv_purchase_order']) || !array_filter($this->connection->createSchemaManager()->listTableForeignKeys('inv_purchase_order'), static fn ($key) => 'fk_ecad244fc33f7837' === strtolower($key->getName()))) {
            $this->addSql('ALTER TABLE inv_purchase_order ADD CONSTRAINT FK_ECAD244FC33F7837 FOREIGN KEY (document_id) REFERENCES inv_document (id) ON DELETE RESTRICT');
        }
        if (!isset($schema->getTables()['inv_purchase_order']) || !array_filter($this->connection->createSchemaManager()->listTableForeignKeys('inv_purchase_order'), static fn ($key) => 'fk_ecad244ff603ee73' === strtolower($key->getName()))) {
            $this->addSql('ALTER TABLE inv_purchase_order ADD CONSTRAINT FK_ECAD244FF603EE73 FOREIGN KEY (vendor_id) REFERENCES inv_supplier (id) ON DELETE RESTRICT');
        }
        if (!isset($schema->getTables()['inv_purchase_order']) || !array_filter($this->connection->createSchemaManager()->listTableForeignKeys('inv_purchase_order'), static fn ($key) => 'fk_ecad244f5080ecde' === strtolower($key->getName()))) {
            $this->addSql('ALTER TABLE inv_purchase_order ADD CONSTRAINT FK_ECAD244F5080ECDE FOREIGN KEY (warehouse_id) REFERENCES inv_warehouse (id) ON DELETE RESTRICT');
        }
        if (!isset($schema->getTables()['inv_purchase_order_event']) || !array_filter($this->connection->createSchemaManager()->listTableForeignKeys('inv_purchase_order_event'), static fn ($key) => 'fk_64203f5aa45d7e6a' === strtolower($key->getName()))) {
            $this->addSql('ALTER TABLE inv_purchase_order_event ADD CONSTRAINT FK_64203F5AA45D7E6A FOREIGN KEY (purchase_order_id) REFERENCES inv_purchase_order (document_id) ON DELETE RESTRICT');
        }
        if (!isset($schema->getTables()['inv_purchase_order_line']) || !array_filter($this->connection->createSchemaManager()->listTableForeignKeys('inv_purchase_order_line'), static fn ($key) => 'fk_5aa941cfa45d7e6a' === strtolower($key->getName()))) {
            $this->addSql('ALTER TABLE inv_purchase_order_line ADD CONSTRAINT FK_5AA941CFA45D7E6A FOREIGN KEY (purchase_order_id) REFERENCES inv_purchase_order (document_id) ON DELETE RESTRICT');
        }
        if (!isset($schema->getTables()['inv_purchase_order_line']) || !array_filter($this->connection->createSchemaManager()->listTableForeignKeys('inv_purchase_order_line'), static fn ($key) => 'fk_5aa941cf4584665a' === strtolower($key->getName()))) {
            $this->addSql('ALTER TABLE inv_purchase_order_line ADD CONSTRAINT FK_5AA941CF4584665A FOREIGN KEY (product_id) REFERENCES inv_product (id) ON DELETE RESTRICT');
        }
        $this->addSql("ALTER TABLE inv_item_receipt ADD COLUMN IF NOT EXISTS warehouse_id INT DEFAULT NULL, ADD COLUMN IF NOT EXISTS currency_code VARCHAR(3) DEFAULT NULL, ADD COLUMN IF NOT EXISTS posting_status VARCHAR(10) NOT NULL DEFAULT 'posted', ADD COLUMN IF NOT EXISTS version BIGINT NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS storage_version INT NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS updated_at DATETIME DEFAULT NULL, ADD COLUMN IF NOT EXISTS snapshot_details JSON NOT NULL DEFAULT '[]'");
        $this->addSql('ALTER TABLE inv_movement ADD COLUMN IF NOT EXISTS item_receipt_line_id INT DEFAULT NULL');
        $this->addSql('CREATE INDEX IF NOT EXISTS inv_document_kind_status ON inv_document (kind, status, id)');
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS inv_receipt_owner ON inv_item_receipt (id, purchase_order_id)');
        $this->addSql('CREATE INDEX IF NOT EXISTS inv_receipt_po_date ON inv_item_receipt (purchase_order_id, received_date, id)');
    }

    public function postUp(Schema $schema): void
    {
        $backfill = new PurchaseOrderSchemaBackfill($this->connection, new DocumentTotals());
        $backfill->apply();
        $this->abortIf((bool) $backfill->verify(), 'Normalized receipt counters did not reconcile.');
        $manager = $this->connection->createSchemaManager();
        // Retarget the existing receipt FK only after all parent headers exist.
        foreach ($manager->listTableForeignKeys('inv_item_receipt') as $key) {
            if (['purchase_order_id'] === $key->getLocalColumns() && 'inv_purchase_order' !== $key->getForeignTableName()) {
                $this->connection->executeStatement('ALTER TABLE inv_item_receipt DROP FOREIGN KEY '.$key->getName());
            }
        }
        $foreignKeys = [
            'inv_item_receipt' => [
                'FK_B88AD953A45D7E6A' => 'FOREIGN KEY (purchase_order_id) REFERENCES inv_purchase_order (document_id) ON DELETE RESTRICT',
                'FK_B88AD9535080ECDE' => 'FOREIGN KEY (warehouse_id) REFERENCES inv_warehouse (id) ON DELETE RESTRICT',
            ],
            'inv_movement' => [
                'FK_BCF1C2EE4F00B1E' => 'FOREIGN KEY (item_receipt_line_id) REFERENCES inv_item_receipt_line (id) ON DELETE RESTRICT',
                'inv_movement_receipt_line_owner' => 'FOREIGN KEY (item_receipt_line_id, item_receipt_id) REFERENCES inv_item_receipt_line (id, receipt_id) ON DELETE RESTRICT',
            ],
            'inv_item_receipt_line' => [
                'inv_receipt_line_receipt_owner' => 'FOREIGN KEY (receipt_id, purchase_order_id) REFERENCES inv_item_receipt (id, purchase_order_id) ON DELETE RESTRICT',
                'inv_receipt_line_po_owner' => 'FOREIGN KEY (purchase_order_line_id, purchase_order_id) REFERENCES inv_purchase_order_line (id, purchase_order_id) ON DELETE RESTRICT',
            ],
        ];
        foreach ($foreignKeys as $table => $constraints) {
            $existing = array_map(static fn ($fk) => strtolower($fk->getName()), $manager->listTableForeignKeys($table));
            foreach ($constraints as $name => $definition) {
                if (!in_array(strtolower($name), $existing, true)) {
                    $this->connection->executeStatement('ALTER TABLE '.$table.' ADD CONSTRAINT '.$name.' '.$definition);
                }
            }
        }
        foreach ([
            'inv_purchase_order_line' => ['inv_po_line_values' => 'quantity > 0 AND received_quantity >= 0 AND rate >= 0 AND tax_amount >= 0 AND discount_value >= 0'],
            'inv_item_receipt_line' => ['inv_receipt_line_values' => 'quantity >= 0 AND (unit_cost IS NULL OR unit_cost >= 0)'],
            'inv_item_receipt' => ['inv_receipt_status_values' => "posting_status IN ('posted', 'voided')"],
            'inv_purchase_order' => ['inv_po_header_values' => 'CHAR_LENGTH(TRIM(vendor_number)) > 0 AND tax_amount >= 0 AND shipping_amount >= 0 AND version > 0'],
        ] as $table => $constraints) {
            foreach ($constraints as $name => $definition) {
                $exists = $this->connection->fetchOne('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?', [$table, $name]);
                if (!$exists) {
                    $this->connection->executeStatement('ALTER TABLE '.$table.' ADD CONSTRAINT '.$name.' CHECK ('.$definition.')');
                }
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(true, 'Normalized purchasing retains audit data. Roll back application writes using a verified reverse projection and backup; this migration never drops purchase/receipt history.');
    }
}
