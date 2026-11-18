<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Dto\Inventory\PurchaseOrderPastePayload;

final readonly class PurchaseOrderPasteValidator
{
    public function __construct(private PurchaseOrderItemLookup $lookup, private DocumentTotals $money)
    {
    }

    public function validate(PurchaseOrderPastePayload $payload): array
    {
        if (!array_is_list($payload->rows)) {
            throw new \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException('Pasted rows must be a list.');
        }
        $matches = $this->lookup->exactMatches(array_column($payload->rows, 'item'), $payload->supplier_id, $payload->currency, array_column($payload->rows, 'product_id'));
        $data = [];
        foreach ($payload->rows as $row) {
            $errors = [];
            $match = $matches[mb_strtolower(trim($row['item']))] ?? null;
            $item = null;
            if (!$match) {
                $errors['item'] = 'No active item matches this SKU or the selected vendor\'s SKU.';
            } elseif (isset($row['product_id'])) {
                $item = $match['selected'][$row['product_id']] ?? null;
                if (!$item) {
                    $errors['item'] = 'The selected item does not match this identifier. Choose the item again.';
                }
            } elseif ($match['count'] > 1) {
                $errors['item'] = 'More than one item matches. Choose the intended item from the dropdown.';
            } else {
                $item = $match['item'];
            }
            $quantity = trim($row['quantity']);
            $validQuantity = preg_match('/^\d{1,10}$/D', $quantity) && (int) $quantity >= 1 && (int) $quantity <= 1000000000;
            if (!$validQuantity) {
                $errors['quantity'] = 'Enter a whole-number quantity from 1 to 1000000000.';
            }
            $rate = trim($row['rate']);
            $validRate = (bool) preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $rate);
            if (!$validRate) {
                $errors['rate'] = 'Enter a non-negative rate with at most two decimal places.';
            }
            $data[] = ['valid' => !$errors, 'item' => $item, 'quantity' => $validQuantity ? (int) $quantity : null, 'rate' => $validRate ? $this->money->money($rate) : null, 'errors' => $errors];
        }

        return ['data' => $data, 'valid' => !array_filter($data, static fn ($row) => !$row['valid'])];
    }
}
