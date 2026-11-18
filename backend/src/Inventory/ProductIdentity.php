<?php

declare(strict_types=1);

namespace App\Inventory;

/** Keeps historical document lines tied to their original physical product. */
final class ProductIdentity
{
    public static function flatten(array $value): array
    {
        if (array_key_exists('product_variant_id', $value)) {
            if (null !== $value['product_variant_id']) {
                $value['product_id'] = $value['product_variant_id'];
            }
            unset($value['product_variant_id']);
        }
        foreach ($value as $key => $entry) {
            if (is_array($entry) && 'metadata' !== $key) {
                $value[$key] = self::flatten($entry);
            }
        }

        return $value;
    }
}
