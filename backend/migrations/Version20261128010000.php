<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Inventory\DocumentTotals;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove sales order ship dates, terms, notes and discount type, preserving discount amounts.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'This migration targets MariaDB or MySQL.');

        $totals = new DocumentTotals();
        $after = 0;
        do {
            $orders = $this->connection->fetchAllAssociative("SELECT document_id, discount_value FROM inv_sales_order WHERE discount_type = 'percent' AND document_id > ? ORDER BY document_id LIMIT 100", [$after]);
            foreach ($orders as $order) {
                $after = (int) $order['document_id'];
                $items = $this->connection->fetchAllAssociative('SELECT quantity, rate AS unit_price, discount_type, discount_value FROM inv_sales_order_line WHERE sales_order_id = ? AND removed_at IS NULL', [$after]);
                $amount = $totals->calculate($items, $order + ['discount_type' => 'percent'], true)['order_discount_amount'];
                $this->abortIf(BigDecimal::of($amount)->isGreaterThan('9999999999.9999'), sprintf('Sales order %d has a discount amount that exceeds the supported limit.', $after));
                $this->addSql("UPDATE inv_sales_order SET discount_value = ?, discount_type = 'fixed' WHERE document_id = ? AND discount_type = 'percent'", [$amount, $after]);
            }
        } while (100 === count($orders));

        // A legacy JSON order without a normalized header still owns its amounts.
        $after = 0;
        do {
            $orders = $this->connection->fetchAllAssociative(<<<'SQL'
                SELECT d.id, d.details, d.items
                FROM inv_document d LEFT JOIN inv_sales_order s ON s.document_id = d.id
                WHERE d.kind = 'orders' AND s.document_id IS NULL AND d.id > ?
                  AND JSON_UNQUOTE(JSON_EXTRACT(d.details, '$.discount_type')) = 'percent'
                ORDER BY d.id LIMIT 100
                SQL, [$after]);
            foreach ($orders as $order) {
                $after = (int) $order['id'];
                $details = json_decode($order['details'], true, flags: JSON_THROW_ON_ERROR);
                $items = json_decode($order['items'], true, flags: JSON_THROW_ON_ERROR);
                $amount = $totals->calculate($items, $details, true)['order_discount_amount'];
                $this->abortIf(BigDecimal::of($amount)->isGreaterThan('9999999999.9999'), sprintf('Legacy sales order %d has a discount amount that exceeds the supported limit.', $after));
                $this->addSql("UPDATE inv_document SET details = JSON_SET(details, '$.discount_value', ?, '$.discount_type', 'fixed') WHERE id = ?", [$amount, $after]);
            }
        } while (100 === count($orders));

        // Normalized headers are authoritative. Remove any obsolete percentage from their legacy copies.
        $this->addSql(<<<'SQL'
            UPDATE inv_document d JOIN inv_sales_order s ON s.document_id = d.id
            SET d.details = JSON_REMOVE(d.details, '$.discount_value')
            WHERE d.kind = 'orders' AND JSON_UNQUOTE(JSON_EXTRACT(d.details, '$.discount_type')) = 'percent'
            SQL);
        $this->addSql("UPDATE inv_document SET details = JSON_REMOVE(details, '$.notes', '$.expected_ship_date', '$.payment_terms', '$.discount_type') WHERE kind = 'orders'");
        $this->addSql('ALTER TABLE inv_sales_order DROP INDEX inv_so_location_date, DROP expected_ship_date, DROP payment_terms, DROP memo, DROP discount_type');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The retired sales order fields and original discount percentages have been deleted.');
    }
}
