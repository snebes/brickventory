<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215041420 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the LEGO design ID and image URL for each Pick-A-Brick element.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inv_pick_a_brick_price ADD design_id VARCHAR(100) DEFAULT NULL, ADD image_url TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inv_pick_a_brick_price DROP design_id, DROP image_url');
    }
}
