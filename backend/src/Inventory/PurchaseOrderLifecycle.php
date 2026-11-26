<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Entity\Inventory\Document;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class PurchaseOrderLifecycle
{
    public static function status(array $items): string
    {
        $open = array_filter($items, static fn ($l) => empty($l['closed']) && $l['quantity'] > $l['received_quantity']);
        if (!$open) {
            return array_filter($items, static fn ($l) => $l['received_quantity'] < $l['quantity']) ? 'closed' : 'received';
        }

        return array_sum(array_column($items, 'received_quantity')) > 0 ? 'partially_received' : 'pending_receipt';
    }

    public static function change(Document $po, string $action, array $data): void
    {
        if ('reopen' === $action) {
            if ('closed' !== $po->status) {
                throw new UnprocessableEntityHttpException('Only closed purchase orders can be reopened.');
            }
            foreach ($po->items as &$line) {
                unset($line['closed']);
            }
            unset($line);
            $po->status = self::status($po->items);
        } else {
            if ('closed' === $po->status) {
                return;
            }
            if (isset($data['items'])) {
                foreach ($data['items'] as $item) {
                    if (!is_array($item) || array_keys($item) !== ['id']) {
                        throw new UnprocessableEntityHttpException('Close lines require only a line id.');
                    }
                }
            }
            $ids = isset($data['items']) ? array_column($data['items'], 'id') : array_column($po->items, 'id');
            if (!$ids || count($ids) !== count(array_unique($ids)) || array_diff($ids, array_column($po->items, 'id'))) {
                throw new UnprocessableEntityHttpException('Choose valid, unique purchase-order lines.');
            }
            foreach ($ids as $id) {
                if (!is_int($id) || $id < 1) {
                    throw new UnprocessableEntityHttpException('Invalid line identifier.');
                }
            }
            $selected = array_fill_keys($ids, true);
            foreach ($po->items as &$line) {
                if (isset($selected[$line['id']])) {
                    $line['closed'] = true;
                }
            }
            unset($line);
            $po->status = count($ids) === count($po->items) ? 'closed' : self::status($po->items);
        }
        $po->details['lifecycle_history'][] = ['action' => $action, 'items' => $data['items'] ?? null, 'reason' => $data['reason'] ?? '', 'created_at' => (new \DateTimeImmutable())->format(DATE_ATOM)];
    }
}
