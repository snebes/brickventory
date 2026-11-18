<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261118030000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Migrate purchase-order statuses, preserving original states and all receipts.';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->connection->fetchAllAssociative("SELECT id, status, items, details FROM inv_document WHERE kind = 'purchase-orders'") as $row) {
            if (!in_array($row['status'], ['draft', 'sent', 'partial', 'received', 'cancelled'], true)) {
                continue;
            }
            $items = json_decode($row['items'], true, flags: JSON_THROW_ON_ERROR);
            $details = json_decode($row['details'], true, flags: JSON_THROW_ON_ERROR);
            $details['legacy_po_status'] = $row['status'];
            unset($details['status']);
            $remaining = array_filter($items, static fn ($l) => $l['quantity'] > $l['received_quantity']);
            $status = 'cancelled' === $row['status'] ? 'closed' : (!$remaining ? 'received' : (array_sum(array_column($items, 'received_quantity')) > 0 ? 'partially_received' : 'pending_receipt'));
            $this->addSql('UPDATE inv_document SET status = ?, details = ? WHERE id = ?', [$status, json_encode($details, JSON_THROW_ON_ERROR), $row['id']]);
        }
    }

    public function down(Schema $schema): void
    {
        foreach ($this->connection->fetchAllAssociative("SELECT id, status, details FROM inv_document WHERE kind = 'purchase-orders'") as $row) {
            $details = json_decode($row['details'], true, flags: JSON_THROW_ON_ERROR);
            $status = match ($row['status']) {
                'pending_receipt' => ($details['legacy_po_status'] ?? '') === 'draft' ? 'draft' : 'sent', 'partially_received' => 'partial', 'closed' => 'cancelled', default => $row['status'],
            };
            unset($details['legacy_po_status']);
            $this->addSql('UPDATE inv_document SET status = ?, details = ? WHERE id = ?', [$status, json_encode($details, JSON_THROW_ON_ERROR), $row['id']]);
        }
    }
}
