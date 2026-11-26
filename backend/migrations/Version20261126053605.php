<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126053605 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove the unused legacy bin tables after verifying both are empty.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'This migration targets MariaDB or MySQL.');
        $this->abortIf(
            false !== $this->connection->fetchOne('SELECT 1 FROM bin LIMIT 1')
            || false !== $this->connection->fetchOne('SELECT 1 FROM bin_inventory LIMIT 1'),
            'Legacy bin data exists. Map it to Locations and verify the transfer before dropping these tables.',
        );

        $this->addSql('DROP TABLE bin_inventory');
        $this->addSql('DROP TABLE bin');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE TABLE bin (id INT AUTO_INCREMENT NOT NULL, uuid VARCHAR(36) NOT NULL, bin_code VARCHAR(50) NOT NULL, bin_name VARCHAR(255) DEFAULT NULL, bin_type VARCHAR(50) NOT NULL, zone VARCHAR(50) DEFAULT NULL, aisle VARCHAR(20) DEFAULT NULL, row VARCHAR(20) DEFAULT NULL, shelf VARCHAR(20) DEFAULT NULL, level VARCHAR(20) DEFAULT NULL, active TINYINT NOT NULL, capacity NUMERIC(10, 2) DEFAULT NULL, current_utilization NUMERIC(10, 2) NOT NULL, allow_mixed_items TINYINT NOT NULL, allow_mixed_lots TINYINT NOT NULL, notes LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, location_id INT NOT NULL, UNIQUE INDEX UNIQ_AA275AEDD17F50A6 (uuid), INDEX IDX_AA275AED64D218E (location_id), INDEX idx_bin_location_code (location_id, bin_code), INDEX idx_bin_location_active (location_id, active), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE bin_inventory (id INT AUTO_INCREMENT NOT NULL, uuid VARCHAR(36) NOT NULL, lot_number VARCHAR(100) DEFAULT NULL, serial_numbers JSON DEFAULT NULL, expiration_date DATE DEFAULT NULL, quantity INT NOT NULL, quality_status VARCHAR(50) NOT NULL, last_movement_date DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, item_id INT NOT NULL, location_id INT NOT NULL, bin_id INT NOT NULL, UNIQUE INDEX UNIQ_C9B9416DD17F50A6 (uuid), INDEX IDX_C9B9416D126F525E (item_id), INDEX IDX_C9B9416D64D218E (location_id), INDEX idx_bin_inv_item_location_bin (item_id, location_id, bin_id), INDEX idx_bin_inv_bin (bin_id), UNIQUE INDEX uniq_bin_inv (item_id, location_id, bin_id, lot_number), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE bin ADD CONSTRAINT FK_AA275AED64D218E FOREIGN KEY (location_id) REFERENCES location (id)');
        $this->addSql('ALTER TABLE bin_inventory ADD CONSTRAINT FK_C9B9416D126F525E FOREIGN KEY (item_id) REFERENCES item (id)');
        $this->addSql('ALTER TABLE bin_inventory ADD CONSTRAINT FK_C9B9416D64D218E FOREIGN KEY (location_id) REFERENCES location (id)');
        $this->addSql('ALTER TABLE bin_inventory ADD CONSTRAINT FK_C9B9416D222586DC FOREIGN KEY (bin_id) REFERENCES bin (id)');
    }
}
