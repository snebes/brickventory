<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215041842 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add LEGO part names, categories and shared Pick-A-Brick colors.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE inv_pick_a_brick_color (id VARCHAR(32) NOT NULL PRIMARY KEY, name VARCHAR(255) DEFAULT NULL, color_hex VARCHAR(16) DEFAULT NULL, color_family VARCHAR(255) DEFAULT NULL)');
        $this->addSql('ALTER TABLE inv_pick_a_brick_price ADD part_name VARCHAR(255) DEFAULT NULL, ADD category VARCHAR(255) DEFAULT NULL, ADD subcategory VARCHAR(255) DEFAULT NULL, ADD color_id VARCHAR(32) DEFAULT NULL, ADD CONSTRAINT fk_pab_color FOREIGN KEY (color_id) REFERENCES inv_pick_a_brick_color (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inv_pick_a_brick_price DROP FOREIGN KEY fk_pab_color, DROP color_id, DROP part_name, DROP category, DROP subcategory');
        $this->addSql('DROP TABLE inv_pick_a_brick_color');
    }
}
