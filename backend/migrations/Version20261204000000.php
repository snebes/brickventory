<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store stock commitments on sales order lines.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inv_sales_order_line ADD committed_quantity INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inv_sales_order_line DROP COLUMN committed_quantity');
    }
}
