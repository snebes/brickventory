<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215042053 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the LEGO color family per listing because it can vary for a single color ID.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inv_pick_a_brick_price ADD color_family VARCHAR(255) DEFAULT NULL');
        $this->addSql('UPDATE inv_pick_a_brick_price p JOIN inv_pick_a_brick_color c ON p.color_id = c.id SET p.color_family = c.color_family');
        $this->addSql('ALTER TABLE inv_pick_a_brick_color DROP color_family');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inv_pick_a_brick_color ADD color_family VARCHAR(255) DEFAULT NULL');
        $this->addSql('UPDATE inv_pick_a_brick_color c SET color_family = (SELECT p.color_family FROM inv_pick_a_brick_price p WHERE p.color_id = c.id GROUP BY p.color_family ORDER BY COUNT(*) DESC, p.color_family LIMIT 1)');
        $this->addSql('ALTER TABLE inv_pick_a_brick_price DROP color_family');
    }
}
