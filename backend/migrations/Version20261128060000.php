<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Preserve customer contact snapshots on orders, then remove the standalone Customer table and links.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(!$platform instanceof AbstractMySQLPlatform, 'This migration targets MariaDB or MySQL.');
        $manager = $this->connection->createSchemaManager();
        $orderLink = $manager->introspectTableByUnquotedName('inv_sales_order')->hasColumn('customer_id');
        $documentLink = $manager->introspectTableByUnquotedName('inv_document')->hasColumn('customer_id');

        if ($orderLink || $documentLink) {
            $link = match (true) {
                $orderLink && $documentLink => 'COALESCE(s.customer_id, d.customer_id)',
                $orderLink => 's.customer_id',
                default => 'd.customer_id',
            };
            $orders = $this->connection->iterateAssociative(<<<SQL
                SELECT d.id, d.details, s.document_id, s.customer_name, s.customer_email, s.customer_address,
                       s.extra_details, c.name AS linked_name, c.email AS linked_email, c.details AS linked_details
                FROM inv_document d
                LEFT JOIN inv_sales_order s ON s.document_id = d.id
                LEFT JOIN inv_customer c ON c.id = {$link}
                WHERE d.kind = 'orders'
                ORDER BY d.id
                SQL);
            foreach ($orders as $order) {
                $details = json_decode($order['details'], true, flags: JSON_THROW_ON_ERROR);
                $contact = $this->contactValues($order, $details);
                $this->abortIf('' === trim($contact['customer_name']), sprintf('Order %d has no recoverable customer name.', $order['id']));
                if (null === $order['document_id']) {
                    $updated = array_replace($details, $contact);
                    unset($updated['customer_id']);
                    if ($updated !== $details) {
                        $this->addSql('UPDATE inv_document SET details = ? WHERE id = ?', [json_encode($updated, JSON_THROW_ON_ERROR), $order['id']]);
                    }
                    continue;
                }

                $extra = json_decode($order['extra_details'], true, flags: JSON_THROW_ON_ERROR);
                $updated = $extra;
                unset($updated['customer_id']);
                if (isset($updated['_fields'])) {
                    $updated['_fields'] = array_values(array_diff($updated['_fields'], ['customer_id']));
                }
                if ($updated !== $extra || array_intersect_key($order, $contact) !== $contact) {
                    $this->addSql('UPDATE inv_sales_order SET customer_name = ?, customer_email = ?, customer_address = ?, extra_details = ? WHERE document_id = ?', [...array_values($contact), json_encode($updated, JSON_THROW_ON_ERROR), $order['id']]);
                }
            }
        }

        $this->addSql("UPDATE inv_document SET details = JSON_REMOVE(details, '$.customer_id') WHERE JSON_CONTAINS_PATH(details, 'one', '$.customer_id')");
        if ($orderLink) {
            $dropCheck = $platform instanceof MariaDBPlatform ? 'DROP CONSTRAINT' : 'DROP CHECK';
            $this->addSql('ALTER TABLE inv_sales_order '.$dropCheck.' inv_so_header_values, DROP FOREIGN KEY FK_98CD7E249395C3F3, DROP INDEX inv_so_customer_date, DROP INDEX IDX_98CD7E249395C3F3, DROP COLUMN customer_id, ADD CONSTRAINT inv_so_header_values CHECK (version>0 AND tax_amount>=0 AND shipping_amount>=0 AND discount_value>=0 AND CHAR_LENGTH(TRIM(customer_name))>0)');
        }
        if ($documentLink) {
            $this->addSql('ALTER TABLE inv_document DROP FOREIGN KEY FK_277B03AF9395C3F3, DROP INDEX IDX_277B03AF9395C3F3, DROP COLUMN customer_id');
        }
        $this->addSql('DROP TABLE IF EXISTS inv_customer');
    }

    private function contactValues(array $order, array $details): array
    {
        $linked = json_decode($order['linked_details'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $contact = [];
        foreach ([
            'customer_name' => $order['linked_name'],
            'customer_email' => $order['linked_email'],
            'customer_address' => $linked['shipping_address'] ?? null,
        ] as $key => $fallback) {
            foreach ([$order[$key], $details[$key] ?? null, $fallback] as $candidate) {
                if (is_string($candidate) && '' !== trim($candidate)) {
                    $contact[$key] = $candidate;
                    break;
                }
            }
            $contact[$key] ??= '';
        }

        return $contact;
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The standalone Customer table and links have been removed.');
    }
}
