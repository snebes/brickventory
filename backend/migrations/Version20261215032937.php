<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215032937 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Default the preferred vendor ID for products with exactly one LEGO element ID.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inv_product ADD preferred_vendor_id VARCHAR(100) DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE inv_product
            SET preferred_vendor_id = JSON_UNQUOTE(JSON_EXTRACT(element_ids, '$[0]'))
            WHERE JSON_LENGTH(element_ids) = 1
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inv_product DROP preferred_vendor_id');
    }
}
