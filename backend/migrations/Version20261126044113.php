<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126044113 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add active status to stock locations and bins and an optional receiving bin to purchase orders.';
    }

    public function isTransactional(): bool
    {
        return !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inv_warehouse ADD is_active BOOLEAN DEFAULT TRUE NOT NULL');
        $this->addSql('ALTER TABLE inv_location ADD is_active BOOLEAN DEFAULT TRUE NOT NULL');
        if ($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $this->addSql('ALTER TABLE inv_purchase_order ADD receiving_bin_id INT DEFAULT NULL, ADD CONSTRAINT FK_INV_PO_RECEIVING_BIN FOREIGN KEY (receiving_bin_id) REFERENCES inv_location (id) ON DELETE RESTRICT');
        } else {
            $this->addSql('ALTER TABLE inv_purchase_order ADD receiving_bin_id INT DEFAULT NULL REFERENCES inv_location (id) ON DELETE RESTRICT');
        }
        $this->addSql('CREATE INDEX IDX_INV_PO_RECEIVING_BIN ON inv_purchase_order (receiving_bin_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(true, 'Retain receiving-bin assignments and activation history on application rollback.');
    }
}
