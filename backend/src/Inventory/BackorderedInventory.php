<?php

declare(strict_types=1);

namespace App\Inventory;

final readonly class BackorderedInventory
{
    public const PAGE_SIZE = 20;

    public function __construct(private ReplenishmentService $replenishment)
    {
    }

    public static function item(array $product, int $stock, int $reserved, int $incoming): ?array
    {
        $available = $stock - $reserved;

        return $available < 0 ? ['id' => (int) $product['id'], 'sku' => $product['sku'], 'name' => $product['name'], 'available_quantity' => $available, 'on_order_quantity' => $incoming, 'quantity_needed' => max(0, -$available - $incoming)] : null;
    }

    /** Ordered by product ID; retain no full-catalog result array. */
    public function rows(bool $includePreferredVendorId = false): \Generator
    {
        foreach ($this->replenishment->catalogBatches() as $batch) {
            foreach ($batch['products'] as $product) {
                $id = (int) $product['id'];
                $item = self::item($product, $batch['stock'][$id] ?? 0, $batch['reserved'][$id] ?? 0, $batch['incoming'][$id] ?? 0);
                if ($item) {
                    if ($includePreferredVendorId) {
                        $item['preferred_vendor_id'] = $product['preferred_vendor_id'];
                    }
                    yield $item;
                }
            }
        }
    }

    public function writePickABrickCsv(): void
    {
        $stream = fopen('php://output', 'wb');
        fputcsv($stream, ['elementId', 'quantity'], escape: '', eol: "\r\n");
        foreach ($this->rows(includePreferredVendorId: true) as $item) {
            if (0 === $item['quantity_needed']) {
                continue;
            }

            $code = trim((string) $item['preferred_vendor_id']);
            if (ctype_digit($code) && '' !== ltrim($code, '0')) {
                fputcsv($stream, [$code, $item['quantity_needed']], escape: '', eol: "\r\n");
            }
        }
        fclose($stream);
    }

    public function writeWantedList(): void
    {
        $xml = new \XMLWriter();
        $xml->openUri('php://output');
        $xml->setIndent(true);
        $xml->startElement('INVENTORY');
        foreach ($this->rows() as $item) {
            if (0 === $item['quantity_needed']) {
                continue;
            }

            // BrickLink color codes use the SKU format "%s-%02d".
            $hasColor = preg_match('/^(.+)-([0-9]{2,})$/D', $item['sku'], $parts);
            $xml->startElement('ITEM');
            $xml->writeElement('ITEMTYPE', 'P');
            $xml->writeElement('ITEMID', $hasColor ? $parts[1] : $item['sku']);
            if ($hasColor) {
                $xml->writeElement('COLOR', (string) (int) $parts[2]);
            }
            $xml->writeElement('MINQTY', (string) $item['quantity_needed']);
            $xml->endElement();
        }
        $xml->endElement();
        $xml->flush();
    }

    public function page(int $page, int $perPage, string $sort, string $direction): array
    {
        $result = new BackorderPage($page, $perPage, $sort, $direction);
        foreach ($this->rows() as $item) {
            $result->add($item);
        }

        return $result->toArray();
    }
}
