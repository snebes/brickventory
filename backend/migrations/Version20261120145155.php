<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Inventory\DocumentTotals;
use App\Inventory\SalesOrderSchemaBackfill;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261120145155 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Normalize sales orders, payments and item fulfillments; retain historical preissued stock without posting inventory.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function preUp(Schema $schema): void
    {
        $report = (new SalesOrderSchemaBackfill($this->connection, new DocumentTotals()))->inspect();
        $this->abortIf((bool) $report['issues'], 'Reconcile legacy sales data before migration: '.json_encode($report['issues'], JSON_THROW_ON_ERROR));
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS inv_item_fulfillment (id INT AUTO_INCREMENT NOT NULL, number VARCHAR(100) NOT NULL, fulfillment_key BIGINT NOT NULL, status VARCHAR(15) NOT NULL, fulfillment_date DATE DEFAULT NULL, picked_at DATETIME DEFAULT NULL, packed_at DATETIME DEFAULT NULL, shipped_at DATETIME DEFAULT NULL, created_at DATETIME DEFAULT NULL, updated_at DATETIME DEFAULT NULL, carrier VARCHAR(255) NOT NULL, tracking_number VARCHAR(255) NOT NULL, shipping_method VARCHAR(255) NOT NULL, reference VARCHAR(255) NOT NULL, memo LONGTEXT NOT NULL, version BIGINT NOT NULL, request_id VARCHAR(36) DEFAULT NULL, request_hash VARCHAR(64) DEFAULT NULL, snapshot JSON NOT NULL, sales_order_id INT NOT NULL, location_id INT NOT NULL, UNIQUE INDEX UNIQ_19070FB996901F54 (number), UNIQUE INDEX UNIQ_19070FB9427EB8A5 (request_id), INDEX inv_fulfillment_queue (status, created_at, id), UNIQUE INDEX inv_fulfillment_key (sales_order_id, fulfillment_key), UNIQUE INDEX inv_fulfillment_owner (id, sales_order_id), INDEX IDX_19070FB9C023F51C (sales_order_id), INDEX IDX_19070FB964D218E (location_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE IF NOT EXISTS inv_item_fulfillment_line (id INT AUTO_INCREMENT NOT NULL, line_key BIGINT NOT NULL, position INT NOT NULL, quantity BIGINT NOT NULL, legacy_quantity BIGINT NOT NULL, unit_rate NUMERIC(14, 4) DEFAULT NULL, removed_at DATETIME DEFAULT NULL, tracking_details JSON NOT NULL, fulfillment_id INT NOT NULL, sales_order_id INT NOT NULL, sales_order_line_id INT NOT NULL, product_id INT NOT NULL, location_id INT NOT NULL, INDEX inv_fulfillment_line_stock (product_id, location_id, fulfillment_id), UNIQUE INDEX inv_fulfillment_line_source (fulfillment_id, sales_order_line_id), UNIQUE INDEX inv_fulfillment_line_key (fulfillment_id, line_key), UNIQUE INDEX inv_fulfillment_line_sales_owner (id, sales_order_line_id), UNIQUE INDEX inv_fulfillment_line_owner (id, fulfillment_id), INDEX IDX_57CA01436EA0B6CA (fulfillment_id), INDEX IDX_57CA0143C023F51C (sales_order_id), INDEX IDX_57CA01437E27AABA (sales_order_line_id), INDEX IDX_57CA01434584665A (product_id), INDEX IDX_57CA014364D218E (location_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE IF NOT EXISTS inv_item_fulfillment_package (id INT AUTO_INCREMENT NOT NULL, package_key INT NOT NULL, tracking_number VARCHAR(255) NOT NULL, description VARCHAR(255) NOT NULL, weight NUMERIC(14, 4) NOT NULL, fulfillment_id INT NOT NULL, UNIQUE INDEX inv_fulfillment_package_key (fulfillment_id, package_key), INDEX IDX_E524FEC66EA0B6CA (fulfillment_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE IF NOT EXISTS inv_item_fulfillment_revision (id INT AUTO_INCREMENT NOT NULL, version BIGINT NOT NULL, created_at DATETIME DEFAULT NULL, request_id VARCHAR(36) DEFAULT NULL, request_hash VARCHAR(64) DEFAULT NULL, payload JSON NOT NULL, fulfillment_id INT NOT NULL, UNIQUE INDEX UNIQ_9F3A591B427EB8A5 (request_id), UNIQUE INDEX inv_fulfillment_revision (fulfillment_id, version), INDEX IDX_9F3A591B6EA0B6CA (fulfillment_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE IF NOT EXISTS inv_sales_order (customer_name VARCHAR(255) NOT NULL, customer_email VARCHAR(255) NOT NULL, customer_address LONGTEXT NOT NULL, customer_reference VARCHAR(255) NOT NULL, order_date DATE DEFAULT NULL, expected_ship_date DATE DEFAULT NULL, currency_code VARCHAR(3) DEFAULT NULL, payment_terms VARCHAR(255) NOT NULL, memo LONGTEXT NOT NULL, stock_mode VARCHAR(30) NOT NULL, tax_amount NUMERIC(14, 4) NOT NULL, shipping_amount NUMERIC(14, 4) NOT NULL, discount_value NUMERIC(14, 4) NOT NULL, discount_type VARCHAR(10) NOT NULL, subtotal NUMERIC(38, 4) NOT NULL, discount_total NUMERIC(38, 4) NOT NULL, tax_total NUMERIC(38, 4) NOT NULL, total NUMERIC(38, 4) NOT NULL, next_line_key BIGINT NOT NULL, version BIGINT NOT NULL, updated_at DATETIME DEFAULT NULL, extra_details JSON NOT NULL, document_id INT NOT NULL, customer_id INT DEFAULT NULL, location_id INT NOT NULL, INDEX inv_so_customer_date (customer_id, order_date, document_id), INDEX inv_so_location_date (location_id, expected_ship_date, document_id), INDEX IDX_98CD7E249395C3F3 (customer_id), INDEX IDX_98CD7E2464D218E (location_id), PRIMARY KEY (document_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE IF NOT EXISTS inv_sales_order_event (id INT AUTO_INCREMENT NOT NULL, category VARCHAR(30) NOT NULL, sequence BIGINT NOT NULL, event_type VARCHAR(40) NOT NULL, created_at DATETIME DEFAULT NULL, payload JSON NOT NULL, sales_order_id INT NOT NULL, fulfillment_id INT DEFAULT NULL, INDEX inv_so_event_date (sales_order_id, created_at, id), UNIQUE INDEX inv_so_event_sequence (sales_order_id, category, sequence), INDEX IDX_1C6E2026C023F51C (sales_order_id), INDEX IDX_1C6E20266EA0B6CA (fulfillment_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE IF NOT EXISTS inv_sales_order_line (id INT AUTO_INCREMENT NOT NULL, line_key BIGINT NOT NULL, position INT NOT NULL, sku_snapshot VARCHAR(255) NOT NULL, name_snapshot VARCHAR(255) NOT NULL, quantity INT NOT NULL, picked_quantity BIGINT NOT NULL, packed_quantity BIGINT NOT NULL, shipped_quantity BIGINT NOT NULL, returned_quantity BIGINT NOT NULL, legacy_unshipped_quantity BIGINT NOT NULL, rate NUMERIC(14, 4) NOT NULL, tax_amount NUMERIC(14, 4) NOT NULL, discount_value NUMERIC(14, 4) NOT NULL, discount_type VARCHAR(10) NOT NULL, amount NUMERIC(38, 4) NOT NULL, is_closed TINYINT NOT NULL, removed_at DATETIME DEFAULT NULL, tracking_details JSON NOT NULL, sales_order_id INT NOT NULL, product_id INT NOT NULL, INDEX inv_so_line_position (sales_order_id, removed_at, position, id), INDEX inv_so_line_demand (product_id, is_closed, sales_order_id), UNIQUE INDEX inv_so_line_key (sales_order_id, line_key), UNIQUE INDEX inv_so_line_owner (id, sales_order_id), INDEX IDX_137F9F87C023F51C (sales_order_id), INDEX IDX_137F9F874584665A (product_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE IF NOT EXISTS inv_sales_order_payment (id INT AUTO_INCREMENT NOT NULL, sequence BIGINT NOT NULL, type VARCHAR(10) NOT NULL, amount NUMERIC(14, 4) NOT NULL, method VARCHAR(255) NOT NULL, reference VARCHAR(255) NOT NULL, notes LONGTEXT NOT NULL, created_at DATETIME DEFAULT NULL, sales_order_id INT NOT NULL, UNIQUE INDEX inv_so_payment_sequence (sales_order_id, sequence), INDEX IDX_940BC311C023F51C (sales_order_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->schemaSql('ALTER TABLE inv_item_fulfillment ADD CONSTRAINT FK_19070FB9C023F51C FOREIGN KEY (sales_order_id) REFERENCES inv_sales_order (document_id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_item_fulfillment ADD CONSTRAINT FK_19070FB964D218E FOREIGN KEY (location_id) REFERENCES inv_location (id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_item_fulfillment_line ADD CONSTRAINT FK_57CA01436EA0B6CA FOREIGN KEY (fulfillment_id) REFERENCES inv_item_fulfillment (id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_item_fulfillment_line ADD CONSTRAINT FK_57CA0143C023F51C FOREIGN KEY (sales_order_id) REFERENCES inv_sales_order (document_id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_item_fulfillment_line ADD CONSTRAINT FK_57CA01437E27AABA FOREIGN KEY (sales_order_line_id) REFERENCES inv_sales_order_line (id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_item_fulfillment_line ADD CONSTRAINT FK_57CA01434584665A FOREIGN KEY (product_id) REFERENCES inv_product (id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_item_fulfillment_line ADD CONSTRAINT FK_57CA014364D218E FOREIGN KEY (location_id) REFERENCES inv_location (id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_item_fulfillment_package ADD CONSTRAINT FK_E524FEC66EA0B6CA FOREIGN KEY (fulfillment_id) REFERENCES inv_item_fulfillment (id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_item_fulfillment_revision ADD CONSTRAINT FK_9F3A591B6EA0B6CA FOREIGN KEY (fulfillment_id) REFERENCES inv_item_fulfillment (id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_sales_order ADD CONSTRAINT FK_98CD7E24C33F7837 FOREIGN KEY (document_id) REFERENCES inv_document (id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_sales_order ADD CONSTRAINT FK_98CD7E249395C3F3 FOREIGN KEY (customer_id) REFERENCES inv_customer (id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_sales_order ADD CONSTRAINT FK_98CD7E2464D218E FOREIGN KEY (location_id) REFERENCES inv_location (id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_sales_order_event ADD CONSTRAINT FK_1C6E2026C023F51C FOREIGN KEY (sales_order_id) REFERENCES inv_sales_order (document_id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_sales_order_event ADD CONSTRAINT FK_1C6E20266EA0B6CA FOREIGN KEY (fulfillment_id) REFERENCES inv_item_fulfillment (id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_sales_order_line ADD CONSTRAINT FK_137F9F87C023F51C FOREIGN KEY (sales_order_id) REFERENCES inv_sales_order (document_id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_sales_order_line ADD CONSTRAINT FK_137F9F874584665A FOREIGN KEY (product_id) REFERENCES inv_product (id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_sales_order_payment ADD CONSTRAINT FK_940BC311C023F51C FOREIGN KEY (sales_order_id) REFERENCES inv_sales_order (document_id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_movement ADD sales_order_line_id INT DEFAULT NULL, ADD item_fulfillment_line_id INT DEFAULT NULL');
        $this->schemaSql('ALTER TABLE inv_movement ADD CONSTRAINT FK_BCF1C2E7E27AABA FOREIGN KEY (sales_order_line_id) REFERENCES inv_sales_order_line (id) ON DELETE RESTRICT');
        $this->schemaSql('ALTER TABLE inv_movement ADD CONSTRAINT FK_BCF1C2EBD2F54EC FOREIGN KEY (item_fulfillment_line_id) REFERENCES inv_item_fulfillment_line (id) ON DELETE RESTRICT');
        $this->schemaSql('CREATE INDEX IDX_BCF1C2E7E27AABA ON inv_movement (sales_order_line_id)');
        $this->schemaSql('CREATE INDEX IDX_BCF1C2EBD2F54EC ON inv_movement (item_fulfillment_line_id)');
    }

    private bool $executing = false;

    public function postUp(Schema $schema): void
    {
        $this->executing = true;
        $backfill = new SalesOrderSchemaBackfill($this->connection, new DocumentTotals());
        $backfill->apply();
        $this->abortIf((bool) $backfill->verify(), 'Normalized shipment counters did not reconcile.');
        foreach ([
            'inv_item_fulfillment_line' => [
                'inv_fulfill_line_header_owner' => 'FOREIGN KEY (fulfillment_id,sales_order_id) REFERENCES inv_item_fulfillment (id,sales_order_id) ON DELETE RESTRICT',
                'inv_fulfill_line_source_owner' => 'FOREIGN KEY (sales_order_line_id,sales_order_id) REFERENCES inv_sales_order_line (id,sales_order_id) ON DELETE RESTRICT',
            ],
            'inv_movement' => [
                'inv_fulfill_movement_owner' => 'FOREIGN KEY (item_fulfillment_line_id,sales_order_line_id) REFERENCES inv_item_fulfillment_line (id,sales_order_line_id) ON DELETE RESTRICT',
            ],
        ] as $table => $constraints) {
            foreach ($constraints as $name => $sql) {
                $this->schemaSql('ALTER TABLE '.$table.' ADD CONSTRAINT '.$name.' '.$sql);
            }
        }
        foreach ([
            'inv_sales_order' => ['inv_so_header_values' => 'version>0 AND tax_amount>=0 AND shipping_amount>=0 AND discount_value>=0 AND (customer_id IS NOT NULL OR CHAR_LENGTH(TRIM(customer_name))>0)'],
            'inv_sales_order_line' => ['inv_so_line_values' => 'quantity>0 AND rate>=0 AND shipped_quantity>=0 AND returned_quantity>=0 AND returned_quantity<=shipped_quantity AND legacy_unshipped_quantity>=0 AND picked_quantity>=shipped_quantity AND packed_quantity>=shipped_quantity'],
            'inv_item_fulfillment' => ['inv_fulfill_status_values' => "status IN ('picked','packed','shipped','voided') AND version>0"],
            'inv_item_fulfillment_line' => ['inv_fulfill_line_values' => 'quantity>=0 AND legacy_quantity>=0 AND legacy_quantity<=quantity AND (unit_rate IS NULL OR unit_rate>=0)'],
            'inv_sales_order_payment' => ['inv_so_payment_values' => "type IN ('pay','refund') AND amount>=0"],
        ] as $table => $constraints) {
            foreach ($constraints as $name => $sql) {
                $this->schemaSql('ALTER TABLE '.$table.' ADD CONSTRAINT '.$name.' CHECK ('.$sql.')');
            }
        }
    }

    private function schemaSql(string $sql): void
    {
        $manager = $this->connection->createSchemaManager();
        if (preg_match('/^ALTER TABLE (\w+) ADD CONSTRAINT (\w+)/', $sql, $m) && $manager->tablesExist([$m[1]])) {
            if (str_contains($sql, 'FOREIGN KEY')) {
                foreach ($manager->listTableForeignKeys($m[1]) as $key) {
                    if (0 === strcasecmp($key->getName(), $m[2])) {
                        return;
                    }
                }
            } else {
                if ($this->connection->fetchOne('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME=?', [$m[1], $m[2]])) {
                    return;
                }
            }
        }
        if (preg_match('/^CREATE INDEX (\w+) ON (\w+)/', $sql, $m)) {
            foreach ($manager->listTableIndexes($m[2]) as $index) {
                if (0 === strcasecmp($index->getName(), $m[1])) {
                    return;
                }
            }
        }
        if (str_starts_with($sql, 'ALTER TABLE inv_movement ADD sales_order_line_id')) {
            $columns = $manager->listTableColumns('inv_movement');
            $parts = [];
            foreach (['sales_order_line_id', 'item_fulfillment_line_id'] as $column) {
                if (!isset($columns[$column])) {
                    $parts[] = 'ADD '.$column.' INT DEFAULT NULL';
                }
            }
            if (!$parts) {
                return;
            }$sql = 'ALTER TABLE inv_movement '.implode(', ', $parts);
        }
        if ($this->executing) {
            $this->connection->executeStatement($sql);
        } else {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(true, 'Sales/fulfillment audit data and new shipped stock movements must be preserved. Use a verified reverse projection and backup to roll back.');
    }
}
