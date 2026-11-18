<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261118195439 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Promote legacy variants to independent products without changing stock or transaction identities.';
    }

    public function up(Schema $schema): void
    {
        $rows = $this->connection->fetchAllAssociative('SELECT p.id, p.parent_id, p.category_id, p.details, parent.category_id AS inherited_category_id, parent.details AS inherited_details FROM inv_product p LEFT JOIN inv_product parent ON parent.id = p.parent_id WHERE p.parent_id IS NOT NULL');
        foreach ($rows as $row) {
            $details = json_decode($row['details'], true, flags: JSON_THROW_ON_ERROR);
            $inherited = json_decode($row['inherited_details'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $details['_legacy_variation'] = ['parent_id' => (int) $row['parent_id'], 'attributes' => $details['attributes'] ?? []];
            $details['tracking'] ??= $inherited['tracking'] ?? 'none';
            unset($details['attributes']);
            $this->addSql('UPDATE inv_product SET parent_id = NULL, category_id = ?, details = ? WHERE id = ?', [$row['category_id'] ?? $row['inherited_category_id'], json_encode($details, JSON_THROW_ON_ERROR), $row['id']]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Products can acquire independent stock and transactions after promotion; restoring their former hierarchy would change inventory meaning. Archived relationship metadata is retained for audit.');
    }
}
