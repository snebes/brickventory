<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261212181718 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE bricklink_categories (id INT NOT NULL, name VARCHAR(255) NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE bricklink_color_codes (id INT AUTO_INCREMENT NOT NULL, item_id VARCHAR(100) NOT NULL, element_ids JSON NOT NULL, part_id INT DEFAULT NULL, color_id INT DEFAULT NULL, INDEX IDX_8528455126F525E (item_id), INDEX IDX_85284554CE34BEC (part_id), INDEX IDX_85284557ADA1FB5 (color_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE bricklink_colors (id INT NOT NULL, name VARCHAR(255) NOT NULL, rgb VARCHAR(10) NOT NULL, type VARCHAR(255) NOT NULL, year_from VARCHAR(5) NOT NULL, year_to VARCHAR(5) NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE bricklink_parts (id INT AUTO_INCREMENT NOT NULL, type VARCHAR(10) NOT NULL, part VARCHAR(100) NOT NULL, name LONGTEXT NOT NULL, alt_ids JSON NOT NULL, weight DOUBLE PRECISION NOT NULL, dimension_x DOUBLE PRECISION NOT NULL, dimension_y DOUBLE PRECISION NOT NULL, dimension_z DOUBLE PRECISION NOT NULL, category_id INT DEFAULT NULL, INDEX IDX_B6446C19490F70C6 (part), INDEX IDX_B6446C1912469DE2 (category_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE bricklink_color_codes ADD CONSTRAINT FK_85284554CE34BEC FOREIGN KEY (part_id) REFERENCES bricklink_parts (id)');
        $this->addSql('ALTER TABLE bricklink_color_codes ADD CONSTRAINT FK_85284557ADA1FB5 FOREIGN KEY (color_id) REFERENCES bricklink_colors (id)');
        $this->addSql('ALTER TABLE bricklink_parts ADD CONSTRAINT FK_B6446C1912469DE2 FOREIGN KEY (category_id) REFERENCES bricklink_categories (id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE bricklink_color_codes DROP FOREIGN KEY FK_85284554CE34BEC');
        $this->addSql('ALTER TABLE bricklink_color_codes DROP FOREIGN KEY FK_85284557ADA1FB5');
        $this->addSql('ALTER TABLE bricklink_parts DROP FOREIGN KEY FK_B6446C1912469DE2');
        $this->addSql('DROP TABLE bricklink_categories');
        $this->addSql('DROP TABLE bricklink_color_codes');
        $this->addSql('DROP TABLE bricklink_colors');
        $this->addSql('DROP TABLE bricklink_parts');
    }
}
