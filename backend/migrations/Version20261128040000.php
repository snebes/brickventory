<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128040000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Convert fulfillment carrier names to carrier records and drop reference, memo, and shipping method.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'This migration targets MariaDB or MySQL.');
        $table = $this->connection->createSchemaManager()->introspectTableByUnquotedName('inv_item_fulfillment');
        $this->addSql('CREATE TABLE IF NOT EXISTS inv_carrier (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(255) NOT NULL, UNIQUE INDEX UNIQ_5ADA58C55E237E06 (name), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        if (!$table->hasColumn('carrier_id')) {
            $this->addSql('ALTER TABLE inv_item_fulfillment ADD carrier_id INT DEFAULT NULL, ADD INDEX IDX_19070FB921DFC797 (carrier_id), ADD CONSTRAINT FK_19070FB921DFC797 FOREIGN KEY (carrier_id) REFERENCES inv_carrier (id) ON DELETE RESTRICT');
        }
        if ($table->hasColumn('carrier')) {
            $this->addSql(<<<'SQL'
                INSERT INTO inv_carrier (name)
                SELECT MIN(TRIM(carrier)) FROM inv_item_fulfillment
                WHERE TRIM(carrier) <> '' GROUP BY LOWER(TRIM(carrier))
                ON DUPLICATE KEY UPDATE name = inv_carrier.name
                SQL);
            $this->addSql(<<<'SQL'
                UPDATE inv_item_fulfillment f JOIN inv_carrier c ON LOWER(c.name) = LOWER(TRIM(f.carrier))
                SET f.carrier_id = c.id WHERE f.carrier_id IS NULL AND TRIM(f.carrier) <> ''
                SQL);
            $this->addSql('ALTER TABLE inv_item_fulfillment DROP carrier, DROP shipping_method, DROP reference, DROP memo');
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The fulfillment reference, memo, and shipping method columns have been removed.');
    }
}
