<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261119045903 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add required vendor purchase-order references with vendor-scoped uniqueness; preserve existing PO numbers.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $rows = $this->connection->fetchAllAssociative("SELECT id, supplier_id, number, details FROM inv_document WHERE kind = 'purchase-orders'");
        $seen = [];
        foreach ($rows as &$row) {
            $details = json_decode($row['details'], true, flags: JSON_THROW_ON_ERROR);
            $legacy = $details['vendor_number'] ?? null;
            $reference = is_string($legacy) || is_int($legacy) ? trim((string) $legacy) : '';
            $row['vendor_number'] = '' !== $reference && mb_strlen($reference) <= 255 ? $reference : $row['number'];
            $row['vendor_number_key'] = hash('sha256', mb_strtolower($row['vendor_number']));
            $key = $row['supplier_id'].':'.$row['vendor_number_key'];
            $this->abortIf(isset($seen[$key]), 'Existing duplicate vendor references must be corrected before this migration can run.');
            $seen[$key] = true;
        }
        unset($row);
        $this->addSql('ALTER TABLE inv_document ADD vendor_number VARCHAR(255) DEFAULT NULL, ADD vendor_number_key VARCHAR(64) DEFAULT NULL');
        foreach ($rows as $row) {
            $this->addSql('UPDATE inv_document SET vendor_number = ?, vendor_number_key = ? WHERE id = ?', [$row['vendor_number'], $row['vendor_number_key'], $row['id']]);
        }
        $this->addSql('CREATE UNIQUE INDEX inv_po_vendor_number_unique ON inv_document (supplier_id, vendor_number_key)');
    }

    public function down(Schema $schema): void
    {
        foreach ($this->connection->fetchAllAssociative("SELECT id, details, vendor_number FROM inv_document WHERE kind = 'purchase-orders'") as $row) {
            $details = json_decode($row['details'], true, flags: JSON_THROW_ON_ERROR);
            $details['vendor_number'] = $row['vendor_number'];
            $this->addSql('UPDATE inv_document SET details = ? WHERE id = ?', [json_encode($details, JSON_THROW_ON_ERROR), $row['id']]);
        }
        $this->addSql('DROP INDEX inv_po_vendor_number_unique ON inv_document');
        $this->addSql('ALTER TABLE inv_document DROP vendor_number, DROP vendor_number_key');
    }
}
