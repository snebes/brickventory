<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:inventory:import-element-ids', description: 'Copy LEGO element IDs from BrickLink color codes into matching inventory SKUs.')]
final readonly class ImportElementIdsCommand
{
    public function __construct(private Connection $db)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $last = $updated = $matched = 0;
        while ($products = $this->db->fetchAllAssociative('SELECT id, sku, element_ids, preferred_vendor_id FROM inv_product WHERE id > ? ORDER BY id LIMIT 1000', [$last])) {
            $last = (int) end($products)['id'];
            $ids = [];
            $rows = $this->db->executeQuery(
                'SELECT p.id, b.element_ids FROM inv_product p JOIN bricklink_color_codes b ON b.item_id = p.sku WHERE p.id BETWEEN ? AND ?',
                [$products[0]['id'], $last]
            );
            foreach ($rows->iterateAssociative() as $row) {
                foreach (json_decode($row['element_ids'], true, flags: JSON_THROW_ON_ERROR) as $value) {
                    $code = trim((string) $value);
                    if (ctype_digit($code)) {
                        $ids[$row['id']][$code] = $code;
                    }
                }
            }

            $matched += count($ids);
            $updated += $this->db->transactional(function (Connection $db) use ($products, $ids): int {
                $changes = 0;
                foreach ($products as $product) {
                    $codes = array_values($ids[$product['id']] ?? []);
                    sort($codes, SORT_STRING);
                    $default = 1 === count($codes) ? $codes[0] : null;
                    $previous = json_decode($product['element_ids'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
                    if (!$codes || ($codes === $previous && (null === $default || null !== $product['preferred_vendor_id']))) {
                        continue;
                    }
                    $changes += $db->executeStatement(
                        'UPDATE inv_product SET element_ids = ?, preferred_vendor_id = COALESCE(preferred_vendor_id, ?) WHERE id = ? AND sku = ?',
                        [json_encode($codes, JSON_THROW_ON_ERROR), $default, $product['id'], $product['sku']]
                    );
                }

                return $changes;
            });
        }

        $io->success(sprintf('Matched %d products, updated %d.', $matched, $updated));

        return 0;
    }
}
