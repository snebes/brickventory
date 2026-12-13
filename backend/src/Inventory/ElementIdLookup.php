<?php

declare(strict_types=1);

namespace App\Inventory;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final class ElementIdLookup
{
    public static function predicate(Connection $db, array $codes): string
    {
        if (!array_any($codes, static fn (string $code): bool => ctype_digit($code))) {
            return '1 = 0';
        }

        $elements = $db->getDatabasePlatform() instanceof SQLitePlatform
            ? 'json_each(p.element_ids)'
            : "JSON_TABLE(p.element_ids, '$[*]' COLUMNS (value VARCHAR(100) PATH '$'))";

        return "EXISTS (SELECT 1 FROM $elements e WHERE e.value IN (:codes))";
    }
}
