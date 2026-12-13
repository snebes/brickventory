<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Dto\Inventory\PurchaseOrderPastePayload;

final readonly class PurchaseOrderPasteValidator
{
    public function __construct(private PurchaseOrderItemLookup $lookup, private DocumentTotals $money, private SalesOrderItemLookup $salesLookup)
    {
    }

    public function validate(PurchaseOrderPastePayload $payload, bool $salesOrder = false): array
    {
        if (!array_is_list($payload->rows)) {
            throw new \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException('Pasted rows must be a list.');
        }
        $matches = $salesOrder ? $this->salesLookup->exactMatches(array_column($payload->rows, 'item'), array_column($payload->rows, 'product_id')) : $this->lookup->exactMatches(array_column($payload->rows, 'item'), $payload->supplier_id, $payload->currency, array_column($payload->rows, 'product_id'));
        $data = [];
        foreach ($payload->rows as $row) {
            $errors = [];
            $match = $matches[mb_strtolower(trim($row['item']))] ?? null;
            $item = null;
            if (!$match) {
                $errors['item'] = $salesOrder ? 'No active item matches this SKU, LEGO element ID, or exact name.' : 'No active item matches this SKU, LEGO element ID, or the selected vendor\'s SKU.';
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
            $validRate = (bool) preg_match('/^(?:\d{1,10}(?:\.\d{1,10})?|\.\d{1,10})$/D', $rate);
            if (!$validRate) {
                $errors['rate'] = 'Enter a non-negative rate with at most 10 decimal places.';
            }
            $normalized = null;
            if ($validRate) {
                try {
                    $normalized = $this->money->money($rate);
                } catch (\Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException $error) {
                    $errors['rate'] = $error->getMessage();
                }
            }
            $data[] = ['valid' => !$errors, 'item' => $item, 'quantity' => $validQuantity ? (int) $quantity : null, 'rate' => $normalized, 'errors' => $errors];
        }

        return ['data' => $data, 'valid' => !array_filter($data, static fn ($row) => !$row['valid'])];
    }
}
