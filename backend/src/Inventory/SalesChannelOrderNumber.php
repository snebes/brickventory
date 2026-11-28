<?php

declare(strict_types=1);

namespace App\Inventory;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class SalesChannelOrderNumber
{
    /** Blank values mean "not supplied" and are stored as NULL so they never collide. */
    public static function normalize(mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }
        if (!is_string($value) || mb_strlen(trim($value)) > 255) {
            throw new UnprocessableEntityHttpException('Channel order # must be text of at most 255 characters.');
        }

        return '' === trim($value) ? null : trim($value);
    }

    public static function key(?string $value): ?string
    {
        return null === $value ? null : hash('sha256', mb_strtolower(trim($value)));
    }
}
