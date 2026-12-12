<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212183120 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove receipt backfill defaults and align the warehouse index name with Doctrine.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE inv_item_receipt
                ALTER COLUMN posting_status DROP DEFAULT,
                ALTER COLUMN version DROP DEFAULT,
                ALTER COLUMN snapshot_details DROP DEFAULT,
                RENAME INDEX FK_B88AD9535080ECDE TO IDX_B88AD9535080ECDE
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE inv_item_receipt
                ALTER COLUMN posting_status SET DEFAULT 'posted',
                ALTER COLUMN version SET DEFAULT 0,
                ALTER COLUMN snapshot_details SET DEFAULT '[]',
                RENAME INDEX IDX_B88AD9535080ECDE TO FK_B88AD9535080ECDE
            SQL);
    }
}
