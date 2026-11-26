<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261119052116 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create immutable purchase-order item receipts, backfill legacy receipt history, and link new stock movements.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE inv_item_receipt (id INT AUTO_INCREMENT NOT NULL, number VARCHAR(100) NOT NULL, received_date DATE NOT NULL, reference VARCHAR(255) NOT NULL, notes LONGTEXT NOT NULL, items JSON NOT NULL, details JSON NOT NULL, request_id VARCHAR(36) DEFAULT NULL, request_hash VARCHAR(64) DEFAULT NULL, created_at DATETIME NOT NULL, purchase_order_id INT NOT NULL, UNIQUE INDEX UNIQ_B88AD95396901F54 (number), UNIQUE INDEX UNIQ_B88AD953427EB8A5 (request_id), INDEX IDX_B88AD953A45D7E6A (purchase_order_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE inv_item_receipt ADD CONSTRAINT FK_B88AD953A45D7E6A FOREIGN KEY (purchase_order_id) REFERENCES inv_document (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE inv_movement ADD item_receipt_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE inv_movement ADD CONSTRAINT FK_BCF1C2E96ED809C FOREIGN KEY (item_receipt_id) REFERENCES inv_item_receipt (id) ON DELETE RESTRICT');
        $this->addSql('CREATE INDEX IDX_BCF1C2E96ED809C ON inv_movement (item_receipt_id)');

        // Existing receipt history becomes independent records without posting stock again.
        foreach ($this->connection->iterateAssociative("SELECT d.*, s.name AS supplier_name FROM inv_document d LEFT JOIN inv_supplier s ON s.id = d.supplier_id WHERE d.kind = 'purchase-orders'") as $po) {
            $details = json_decode($po['details'], true, flags: JSON_THROW_ON_ERROR);
            $lines = json_decode($po['items'], true, flags: JSON_THROW_ON_ERROR);
            foreach ($details['receipts'] ?? [] as $index => $legacy) {
                $createdAt = new \DateTimeImmutable($legacy['created_at'] ?? $po['created_at']);
                $items = [];
                foreach ($legacy['items'] ?? [] as $item) {
                    $matches = array_values(array_filter($lines, static fn ($line) => ($line['id'] ?? null) === ($item['id'] ?? null)));
                    $line = $matches[0] ?? [];
                    $productId = $item['product_id'] ?? $line['product_variant_id'] ?? $line['product_id'] ?? null;
                    $product = $productId ? $this->connection->fetchAssociative('SELECT sku, name FROM inv_product WHERE id = ?', [$productId]) : [];
                    $location = isset($item['receiving_location_id']) ? $this->connection->fetchOne('SELECT name FROM inv_location WHERE id = ?', [$item['receiving_location_id']]) : null;
                    // Missing historical prices are deliberately left unknown.
                    $items[] = $item + ['product_id' => $productId, 'sku' => $product['sku'] ?? '', 'name' => $product['name'] ?? '', 'location' => $location ?: '', 'unit_cost' => null];
                }
                $snapshot = ['legacy' => true, 'purchase_order_number' => $po['number'], 'vendor_number' => $po['vendor_number'], 'supplier_id' => $po['supplier_id'], 'supplier_name' => $po['supplier_name'], 'currency' => $details['currency'] ?? null, 'inferred_identity' => true];
                $this->addSql('INSERT INTO inv_item_receipt (number, purchase_order_id, received_date, reference, notes, items, details, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
                    'IR-LEGACY-'.$po['id'].'-'.($index + 1), $po['id'], $legacy['received_date'] ?? $createdAt->format('Y-m-d'), $legacy['reference'] ?? '', $legacy['notes'] ?? '', json_encode($items, JSON_THROW_ON_ERROR), json_encode($snapshot, JSON_THROW_ON_ERROR), $createdAt->format('Y-m-d H:i:s'),
                ]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((int) $this->connection->fetchOne('SELECT COUNT(*) FROM inv_item_receipt') > 0, 'Item receipts are audit records. Export and preserve them before removing receipt support.');
        $this->addSql('ALTER TABLE inv_movement DROP FOREIGN KEY FK_BCF1C2E96ED809C');
        $this->addSql('DROP INDEX IDX_BCF1C2E96ED809C ON inv_movement');
        $this->addSql('ALTER TABLE inv_movement DROP item_receipt_id');
        $this->addSql('ALTER TABLE inv_item_receipt DROP FOREIGN KEY FK_B88AD953A45D7E6A');
        $this->addSql('DROP TABLE inv_item_receipt');
    }
}
