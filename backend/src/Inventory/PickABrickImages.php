<?php

declare(strict_types=1);

namespace App\Inventory;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final readonly class PickABrickImages
{
    public function __construct(private Connection $db, private HttpClientInterface $http)
    {
    }

    public static function url(string $elementId, ?string $imageUrl): string
    {
        return $imageUrl ?: sprintf('https://www.lego.com/cdn/product-assets/element.img.lod5photo.192x192/%s.jpg', $elementId);
    }

    /** @return \Generator<string, bool> */
    public function downloadMissing(): \Generator
    {
        $missing = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT p.element_id, p.image_url, i.element_id AS existing_id
            FROM inv_pick_a_brick_price p
            LEFT JOIN inv_pick_a_brick_image i ON i.element_id = p.element_id
            WHERE i.image_data_uri IS NULL OR i.image_data_uri = ''
            ORDER BY p.element_id
            SQL);
        foreach (array_chunk($missing, 24) as $batch) {
            $requests = [];
            foreach ($batch as $row) {
                $url = self::url($row['element_id'], $row['image_url']);
                if (!str_starts_with($url, 'https://www.lego.com/cdn/')) {
                    $url = self::url($row['element_id'], null);
                }
                $requests[] = $this->request($url);
            }
            foreach ($requests as $index => $response) {
                $row = $batch[$index];
                $id = $row['element_id'];
                $uri = $this->dataUri($response);
                $fallback = self::url($id, null);
                if (null === $uri && $row['image_url'] && $row['image_url'] !== $fallback) {
                    $uri = $this->dataUri($this->request($fallback));
                }
                if (null === $uri) {
                    yield $id => false;
                    continue;
                }
                if (null === $row['existing_id']) {
                    try {
                        $this->db->insert('inv_pick_a_brick_image', ['element_id' => $id, 'image_data_uri' => $uri]);
                    } catch (UniqueConstraintViolationException) {
                        // A concurrent import already filled this element.
                    }
                } else {
                    $this->db->executeStatement("UPDATE inv_pick_a_brick_image SET image_data_uri = ? WHERE element_id = ? AND image_data_uri = ''", [$uri, $id]);
                }
                yield $id => true;
            }
        }
    }

    private function request(string $url): ResponseInterface
    {
        return $this->http->request('GET', $url, [
            'max_redirects' => 0, 'max_duration' => 20,
            'on_progress' => static function (int $bytes): void {
                if ($bytes > 4000000) {
                    throw new \RuntimeException('Oversized LEGO image.');
                }
            },
        ]);
    }

    private function dataUri(ResponseInterface $response): ?string
    {
        try {
            $status = $response->getStatusCode();
            if (429 === $status || 403 === $status) {
                throw new \RuntimeException("LEGO returned HTTP $status. Retry later.");
            }
            if (200 !== $status) {
                return null;
            }
            $body = $response->getContent();
        } catch (TransportExceptionInterface) {
            return null;
        }
        $mime = '' === $body ? null : (@getimagesizefromstring($body)['mime'] ?? null);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($body);
    }
}
