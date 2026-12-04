<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove inventory categories and product category assignments.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'This migration targets MariaDB or MySQL.');
        $products = $this->connection->createSchemaManager()->introspectTableByUnquotedName('inv_product');
        if ($products->hasColumn('category_id')) {
            $this->addSql('ALTER TABLE inv_product DROP FOREIGN KEY FK_CEA9AD7412469DE2, DROP INDEX IDX_CEA9AD7412469DE2, DROP COLUMN category_id');
        }
        $this->addSql('DROP TABLE IF EXISTS inv_category');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Inventory categories and their product assignments have been removed.');
    }
}
