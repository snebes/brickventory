<?php

declare(strict_types=1);

namespace App\Inventory;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class DecimalAmount
{
    public static function input(mixed $value, bool $signed = false): string
    {
        $pattern = $signed ? '/^-?(?:\d{1,10}(?:\.\d{1,10})?|\.\d{1,10})$/D' : '/^(?:\d{1,10}(?:\.\d{1,10})?|\.\d{1,10})$/D';
        if ((!is_string($value) && !is_int($value)) || !preg_match($pattern, (string) $value)) {
            throw new UnprocessableEntityHttpException('Enter a '.($signed ? '' : 'nonnegative ').'decimal with at most 10 integer and 10 decimal places.');
        }
        $value = preg_replace('/^(-?)\./', '${1}0.', (string) $value);
        $rounded = self::value(BigDecimal::of($value));
        if (strlen(explode('.', ltrim($rounded, '-'))[0]) > 10) {
            throw new UnprocessableEntityHttpException('The rounded amount exceeds the supported limit.');
        }

        return $rounded;
    }

    public static function value(BigDecimal $value): string
    {
        $rounded = (string) $value->toScale(4, RoundingMode::HalfUp);
        while (str_ends_with($rounded, '0') && strlen(explode('.', $rounded)[1]) > 2) {
            $rounded = substr($rounded, 0, -1);
        }

        return $rounded;
    }

    public static function display(string $value): string
    {
        return (string) BigDecimal::of(self::value(BigDecimal::of($value)))->toScale(2, RoundingMode::HalfUp);
    }
}
