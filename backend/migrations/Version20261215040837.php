<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215040837 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store US LEGO Pick-A-Brick prices by element ID.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE inv_pick_a_brick_price (element_id VARCHAR(100) NOT NULL PRIMARY KEY, usd_cents INT NOT NULL, availability VARCHAR(32) NOT NULL, fetched_at DATETIME NOT NULL)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE inv_pick_a_brick_price');
    }
}
