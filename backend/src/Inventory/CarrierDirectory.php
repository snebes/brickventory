<?php

declare(strict_types=1);

namespace App\Inventory;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class CarrierDirectory
{
    public static function resolveName(Connection $db, string $name): ?int
    {
        $name = trim($name);
        if ('' === $name) {
            return null;
        }
        if (mb_strlen($name) > 255) {
            throw new UnprocessableEntityHttpException('Carrier name must be at most 255 characters.');
        }

        $query = 'SELECT id FROM inv_carrier WHERE LOWER(name) = LOWER(?)';
        $id = $db->fetchOne($query, [$name]);
        if (false !== $id) {
            return (int) $id;
        }

        try {
            $db->insert('inv_carrier', ['name' => $name]);
        } catch (UniqueConstraintViolationException $error) {
            // A concurrent request may have inserted this name after the initial read.
            $lock = $db->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
            $id = $db->fetchOne($query.$lock, [$name]);
            if (false === $id) {
                throw $error;
            }

            return (int) $id;
        }

        return (int) $db->lastInsertId();
    }
}
