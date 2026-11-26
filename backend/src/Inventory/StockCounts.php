<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Inventory;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class StockCounts
{
    use TransactionalInventory;

    public function __construct(private EntityManagerInterface $em, private ManagerRegistry $registry, private InventoryService $inventory)
    {
    }

    public function count(int $id, int $lineId, array $data, bool $review): array
    {
        if (array_diff(array_keys($data), $review ? [] : ['quantity', 'notes'])) {
            throw new UnprocessableEntityHttpException('Unexpected count fields.');
        }

        return $this->transaction(function () use ($id, $lineId, $data, $review) {
            $d = $this->inventory->get('stock-audits', $id);
            $this->em->refresh($d, LockMode::PESSIMISTIC_WRITE);
            if ('draft' !== $d->status) {
                throw new UnprocessableEntityHttpException('Only draft counts can be changed.');
            }
            $index = array_search($lineId, array_column($d->items, 'id'), true);
            if (false === $index) {
                throw new NotFoundHttpException('Count line not found.');
            }
            if ($review) {
                if (empty($d->details['count_history'][(string) $lineId])) {
                    throw new UnprocessableEntityHttpException('Record a count before reviewing it.');
                }
                $d->details['count_reviews'][(string) $lineId] = hash('sha256', json_encode($d->items[$index], JSON_THROW_ON_ERROR));
            } else {
                $qty = $data['quantity'] ?? null;
                if (!is_int($qty) || $qty < 0 || $qty > 1000000000) {
                    throw new UnprocessableEntityHttpException('Count must be a nonnegative integer.');
                }
                $d->items[$index]['quantity'] = $qty;
                $d->details['count_history'][(string) $lineId][] = ['quantity' => $qty, 'notes' => $data['notes'] ?? '', 'created_at' => (new \DateTimeImmutable())->format(DATE_ATOM)];
                unset($d->details['count_reviews'][(string) $lineId]);
            }

            return $this->inventory->view($d);
        });
    }
}
