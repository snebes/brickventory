<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Inventory\SalesChannelOrderNumber;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128020000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Move sales order customer PO numbers into Channel order # and drop Customer PO #.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'This migration targets MariaDB or MySQL.');

        $claimed = [];
        $orders = $this->connection->iterateAssociative("SELECT document_id, sales_channel_id, customer_reference, channel_order_number FROM inv_sales_order WHERE customer_reference <> '' ORDER BY document_id");
        foreach ($orders as $order) {
            $id = (int) $order['document_id'];
            $reference = SalesChannelOrderNumber::normalize($order['customer_reference']);
            if (null === $reference) {
                continue;
            }
            $key = SalesChannelOrderNumber::key($reference);
            $existing = SalesChannelOrderNumber::normalize($order['channel_order_number']);
            $this->abortIf(null !== $existing && SalesChannelOrderNumber::key($existing) !== $key, sprintf('Sales order %d has different Customer PO and Channel order numbers. Resolve both values before retrying.', $id));
            if (null !== $existing) {
                continue;
            }

            $channel = $order['sales_channel_id'];
            if (null !== $channel) {
                $conflict = $claimed[$channel][$key] ?? $this->connection->fetchOne('SELECT document_id FROM inv_sales_order WHERE sales_channel_id = ? AND channel_order_key = ? AND document_id <> ?', [$channel, $key, $id]);
                $this->abortIf(false !== $conflict, sprintf('Sales orders %d and %d would share a Channel order #. Resolve the duplicate before retrying.', $id, $conflict));
                $claimed[$channel][$key] = $id;
            }
            $this->addSql('UPDATE inv_sales_order SET channel_order_number = ?, channel_order_key = ? WHERE document_id = ?', [$reference, $key, $id]);
        }

        $legacy = $this->connection->iterateAssociative(<<<'SQL'
            SELECT d.id, d.details
            FROM inv_document d LEFT JOIN inv_sales_order s ON s.document_id = d.id
            WHERE d.kind = 'orders' AND s.document_id IS NULL
              AND JSON_CONTAINS_PATH(d.details, 'one', '$.customer_reference')
            SQL);
        foreach ($legacy as $order) {
            $details = json_decode($order['details'], true, flags: JSON_THROW_ON_ERROR);
            $reference = SalesChannelOrderNumber::normalize($details['customer_reference']);
            $existing = SalesChannelOrderNumber::normalize($details['channel_order_number'] ?? null);
            $this->abortIf(null !== $reference && null !== $existing && SalesChannelOrderNumber::key($reference) !== SalesChannelOrderNumber::key($existing), sprintf('Legacy sales order %d has different Customer PO and Channel order numbers.', $order['id']));
            if (null !== $reference && null === $existing) {
                $this->addSql("UPDATE inv_document SET details = JSON_SET(details, '$.channel_order_number', ?) WHERE id = ?", [$reference, $order['id']]);
            }
        }

        $this->addSql("UPDATE inv_document SET details = JSON_REMOVE(details, '$.customer_reference') WHERE kind = 'orders' AND JSON_CONTAINS_PATH(details, 'one', '$.customer_reference')");
        $this->addSql('ALTER TABLE inv_sales_order DROP customer_reference');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Migrated Customer PO numbers can no longer be distinguished from existing Channel order numbers.');
    }
}
