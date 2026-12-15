<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215042314 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep official LEGO image data independent of catalog refreshes.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE inv_pick_a_brick_image (element_id VARCHAR(100) NOT NULL PRIMARY KEY, image_data_uri LONGTEXT NOT NULL)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE inv_pick_a_brick_image');
    }
}
