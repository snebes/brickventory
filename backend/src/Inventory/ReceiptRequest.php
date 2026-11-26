<?php

declare(strict_types=1);

namespace App\Inventory;

final class ReceiptRequest
{
    public static function hash(int $poId, array $data): string
    {
        $value = ['purchase_order_id' => $poId, 'items' => $data['items'] ?? [], 'received_date' => $data['received_date'] ?? null, 'reference' => trim($data['reference'] ?? ''), 'notes' => $data['notes'] ?? '', 'confirm_over_receipt' => $data['confirm_over_receipt'] ?? false];

        return hash('sha256', json_encode(self::canonical($value), JSON_THROW_ON_ERROR));
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
