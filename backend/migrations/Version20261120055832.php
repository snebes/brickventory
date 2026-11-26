<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261120055832 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Link purchase-order audit events to their receipts and backfill receipt creation history.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inv_purchase_order_event ADD receipt_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE inv_purchase_order_event ADD CONSTRAINT FK_64203F5A2B5CA896 FOREIGN KEY (receipt_id) REFERENCES inv_item_receipt (id) ON DELETE RESTRICT');
        $this->addSql('CREATE INDEX IDX_64203F5A2B5CA896 ON inv_purchase_order_event (receipt_id)');
        $this->addSql("UPDATE inv_purchase_order_event e JOIN inv_item_receipt r ON r.id = CAST(JSON_UNQUOTE(JSON_EXTRACT(e.payload, '$.receipt_id')) AS UNSIGNED) AND r.purchase_order_id = e.purchase_order_id SET e.receipt_id = r.id WHERE e.receipt_id IS NULL");
        $this->addSql("INSERT INTO inv_purchase_order_event (purchase_order_id, receipt_id, category, sequence, event_type, created_at, payload) SELECT r.purchase_order_id, r.id, 'receipt_history', r.id, 'receipt_created', r.created_at, JSON_OBJECT('action', 'receipt_created', 'receipt_id', r.id, 'receipt_number', r.number, 'created_at', DATE_FORMAT(r.created_at, '%Y-%m-%dT%H:%i:%s+00:00')) FROM inv_item_receipt r WHERE NOT EXISTS (SELECT 1 FROM inv_purchase_order_event e WHERE e.purchase_order_id = r.purchase_order_id AND e.category = 'receipt_history' AND e.sequence = r.id)");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(true, 'Receipt audit links are retained; use the documented verified purchasing reverse projection for rollback.');
    }
}
