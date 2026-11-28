<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Existing orders keep their customer link and get no sales channel or Channel Order # (both NULL),
 * because that information was never recorded. Blank order snapshot fields are filled from a linked
 * customer record; non-blank snapshots are never overwritten and customer records are not modified.
 */
final class Version20261128000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add sales channels and Channel Order # to sales orders; copy missing customer details from linked customers onto the order snapshot.';
    }

    public function isTransactional(): bool
    {
        return !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        $createTable = !$schemaManager->tablesExist(['inv_sales_channel']);
        $addColumns = !$schemaManager->introspectTableByUnquotedName('inv_sales_order')->hasColumn('sales_channel_id');
        $this->abortIf(($createTable || $addColumns) && !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'This migration targets MariaDB or MySQL.');

        if ($createTable) {
            $this->addSql('CREATE TABLE inv_sales_channel (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(255) NOT NULL, is_active TINYINT DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, UNIQUE INDEX UNIQ_34329CD25E237E06 (name), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        }
        if ($addColumns) {
            $this->addSql('ALTER TABLE inv_sales_order ADD channel_order_number VARCHAR(255) DEFAULT NULL, ADD channel_order_key VARCHAR(64) DEFAULT NULL, ADD sales_channel_id INT DEFAULT NULL');
            $this->addSql('ALTER TABLE inv_sales_order ADD CONSTRAINT FK_98CD7E247DC916C6 FOREIGN KEY (sales_channel_id) REFERENCES inv_sales_channel (id) ON DELETE RESTRICT');
            $this->addSql('CREATE UNIQUE INDEX inv_so_channel_order_unique ON inv_sales_order (sales_channel_id, channel_order_key)');
            $this->addSql('CREATE INDEX IDX_98CD7E247DC916C6 ON inv_sales_order (sales_channel_id)');
        }

        $rows = $this->connection->fetchAllAssociative("SELECT so.document_id, so.customer_name, so.customer_email, so.customer_address, c.name, c.email, c.details FROM inv_sales_order so JOIN inv_customer c ON c.id = so.customer_id WHERE TRIM(so.customer_name) = '' OR TRIM(so.customer_email) = '' OR TRIM(so.customer_address) = '' ORDER BY so.document_id");
        $filled = 0;
        foreach ($rows as $row) {
            $address = json_decode($row['details'] ?: '[]', true, flags: JSON_THROW_ON_ERROR)['shipping_address'] ?? '';
            $values = array_filter([
                'customer_name' => '' === trim($row['customer_name']) ? trim($row['name']) : '',
                'customer_email' => '' === trim($row['customer_email']) ? trim($row['email']) : '',
                'customer_address' => '' === trim($row['customer_address']) && is_string($address) ? trim($address) : '',
            ], static fn (string $value) => '' !== $value);
            if (!$values) {
                continue;
            }
            $this->addSql('UPDATE inv_sales_order SET '.implode(', ', array_map(static fn ($column) => $column.' = ?', array_keys($values))).' WHERE document_id = ?', [...array_values($values), $row['document_id']]);
            ++$filled;
        }
        $this->write(sprintf('Filling blank customer snapshot fields on %d sales order(s) from their linked customer.', $filled));
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM inv_sales_order WHERE sales_channel_id IS NOT NULL OR channel_order_number IS NOT NULL LIMIT 1'), 'Sales orders reference sales channels. Retain channel data on application rollback.');
        $this->addSql('ALTER TABLE inv_sales_order DROP FOREIGN KEY FK_98CD7E247DC916C6');
        $this->addSql('DROP INDEX inv_so_channel_order_unique ON inv_sales_order');
        $this->addSql('DROP INDEX IDX_98CD7E247DC916C6 ON inv_sales_order');
        $this->addSql('ALTER TABLE inv_sales_order DROP channel_order_number, DROP channel_order_key, DROP sales_channel_id');
        $this->addSql('DROP TABLE inv_sales_channel');
    }
}
