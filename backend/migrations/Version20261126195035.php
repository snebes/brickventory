<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126195035 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create database-backed user accounts, single-use password reset credentials, and revocable login sessions.';
    }

    public function isTransactional(): bool
    {
        return !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $users = $schema->createTable('account_user');
        $users->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $users->addColumn('email', Types::STRING, ['length' => 180]);
        $users->addColumn('name', Types::STRING, ['length' => 120]);
        $users->addColumn('password_hash', Types::STRING, ['length' => 255]);
        $users->addColumn('admin', Types::BOOLEAN);
        $users->addColumn('must_change_password', Types::BOOLEAN);
        $users->addColumn('reset_token_hash', Types::STRING, ['length' => 64, 'notnull' => false]);
        $users->addColumn('reset_expires_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $users->setPrimaryKey(['id']);
        $users->addUniqueIndex(['email']);
        $users->addUniqueIndex(['reset_token_hash']);

        $sessions = $schema->createTable('account_session');
        $sessions->addColumn('token_hash', Types::STRING, ['length' => 64]);
        $sessions->addColumn('expires_at', Types::DATETIME_IMMUTABLE);
        $sessions->addColumn('user_id', Types::INTEGER);
        $sessions->setPrimaryKey(['token_hash']);
        $sessions->addIndex(['expires_at'], 'account_session_expiry');
        $sessions->addForeignKeyConstraint($users->getName(), ['user_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Retain user account and session tables when rolling back the application.');
    }
}
