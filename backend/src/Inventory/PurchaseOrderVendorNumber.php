<?php

declare(strict_types=1);

namespace App\Inventory;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class PurchaseOrderVendorNumber
{
    public static function normalize(mixed $value): string
    {
        if (!is_string($value) || '' === trim($value) || mb_strlen(trim($value)) > 255) {
            throw new UnprocessableEntityHttpException('Vendor # is required and must be at most 255 characters.');
        }

        return trim($value);
    }

    public static function key(string $value): string
    {
        return hash('sha256', mb_strtolower(trim($value)));
    }
}
