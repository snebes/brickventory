<?php

declare(strict_types=1);

namespace App\Inventory;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class PickABrickCatalog
{
    private const PAGE_SIZE = 400;
    private const QUERY = <<<'GRAPHQL'
        query PickABrickQuery($input: ElementQueryInput!) {
            searchElements(input: $input) {
                results {
                    id designId imageUrl name colorHex availability
                    price { centAmount currencyCode }
                    facets {
                        color { key name }
                        colorFamily { name }
                        category { name }
                        subcategory { name }
                    }
                }
                total count
            }
        }
        GRAPHQL;

    public function __construct(private Connection $db, private HttpClientInterface $http)
    {
    }

    public function forProduct(array $product): array
    {
        $ids = $product['element_ids'] ?? [];
        if ($product['preferred_vendor_id'] ?? null) {
            $ids[] = $product['preferred_vendor_id'];
        }

        $parts = $ids ? $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT p.element_id, p.design_id, p.image_url, i.image_data_uri, p.usd_cents, p.availability, p.fetched_at,
                       p.part_name, p.category, p.subcategory, p.color_id, c.name AS color_name, c.color_hex, p.color_family
                FROM inv_pick_a_brick_price p
                LEFT JOIN inv_pick_a_brick_color c ON c.id = p.color_id
                LEFT JOIN inv_pick_a_brick_image i ON i.element_id = p.element_id
                WHERE p.element_id IN (?) ORDER BY p.element_id
                SQL,
            [$ids], [ArrayParameterType::STRING]
        ) : [];
        foreach ($parts as $index => $part) {
            $parts[$index]['image_url'] = PickABrickImages::url($part['element_id'], $part['image_url']);
        }

        return $parts;
    }

    public function refresh(): int
    {
        $prices = [];
        $colors = [];
        $total = null;
        $timestamp = gmdate('Y-m-d H:i:s');
        for ($page = 1; ; ++$page) {
            $response = $this->http->request('POST', 'https://www.lego.com/api/graphql/PickABrickQuery', [
                'headers' => ['x-locale' => 'en-US'],
                'json' => [
                    'operationName' => 'PickABrickQuery',
                    'query' => self::QUERY,
                    'variables' => ['input' => [
                        'page' => $page, 'perPage' => self::PAGE_SIZE,
                        'sort' => ['key' => 'RELEVANCE', 'direction' => 'DESC'],
                        'availability' => ['AVAILABLE', 'OUT_OF_STOCK'], 'fetchSiblings' => false,
                    ]],
                ],
            ])->toArray();
            $data = $response['data']['searchElements'] ?? [];
            $total ??= $data['total'] ?? 0;
            if (!empty($response['errors']) || !is_int($total) || $total < 1 || $total !== $data['total']
                || !is_array($data['results'] ?? null) || count($data['results']) !== min(self::PAGE_SIZE, $total - count($prices))) {
                throw new \UnexpectedValueException("Incomplete LEGO catalog on page $page.");
            }
            foreach ($data['results'] as $row) {
                $id = (string) ($row['id'] ?? '');
                $price = $row['price'] ?? [];
                if (!array_key_exists('designId', $row) || !array_key_exists('imageUrl', $row)
                    || !ctype_digit($id) || isset($prices[$id]) || 'USD' !== ($price['currencyCode'] ?? null)
                    || !is_int($price['centAmount'] ?? null) || $price['centAmount'] < 0
                    || !in_array($row['availability'] ?? null, ['AVAILABLE', 'OUT_OF_STOCK'], true)) {
                    throw new \UnexpectedValueException("Invalid or duplicate LEGO listing on page $page.");
                }
                $facets = $row['facets'] ?? [];
                $colorId = $facets['color']['key'] ?? null;
                if (null !== $colorId) {
                    $color = [$colorId, $facets['color']['name'] ?? null, $row['colorHex'] ?? null];
                    if (isset($colors[$colorId]) && $colors[$colorId] !== $color) {
                        throw new \UnexpectedValueException("Conflicting LEGO color data for $colorId on page $page.");
                    }
                    $colors[$colorId] = $color;
                }
                $prices[$id] = [
                    $id, $row['designId'], $row['imageUrl'], $price['centAmount'], $row['availability'], $timestamp,
                    $row['name'] ?? null, $facets['category']['name'] ?? null, $facets['subcategory']['name'] ?? null, $colorId,
                    // LEGO assigns different families to some elements of the same color.
                    $facets['colorFamily']['name'] ?? null,
                ];
            }
            if (count($prices) === $total) {
                break;
            }
            usleep(450000);
        }

        // Publish only a complete snapshot, retiring listings that LEGO removed.
        $this->db->transactional(static function (Connection $db) use ($prices, $colors): void {
            $db->executeStatement('DELETE FROM inv_pick_a_brick_price');
            $db->executeStatement('DELETE FROM inv_pick_a_brick_color');
            foreach ($colors as $color) {
                $db->executeStatement('INSERT INTO inv_pick_a_brick_color (id, name, color_hex) VALUES (?, ?, ?)', $color);
            }
            foreach (array_chunk($prices, 90) as $batch) {
                $values = implode(',', array_fill(0, count($batch), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));
                $db->executeStatement('INSERT INTO inv_pick_a_brick_price (element_id, design_id, image_url, usd_cents, availability, fetched_at, part_name, category, subcategory, color_id, color_family) VALUES '.$values, array_merge(...$batch));
            }
        });

        return $total;
    }
}
