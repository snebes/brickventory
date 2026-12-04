<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Entity\Inventory\Movement;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final readonly class ProductRelatedRecords
{
    public function __construct(private Connection $db)
    {
    }

    public function listing(int $productId, int $page, int $limit): array
    {
        // Transfers and stock counts still store their item lines as JSON.
        $documentQuantity = $this->db->getDatabasePlatform() instanceof SQLitePlatform
            ? "SELECT SUM(CAST(json_extract(j.value, '$.quantity') AS INTEGER) - CASE WHEN d.kind = 'stock-audits' THEN CAST(COALESCE(json_extract(j.value, '$.expected_quantity'), json_extract(j.value, '$.quantity')) AS INTEGER) ELSE 0 END)
                FROM json_each(d.items) j WHERE CAST(COALESCE(json_extract(j.value, '$.product_variant_id'), json_extract(j.value, '$.product_id')) AS INTEGER) = ?"
            : "SELECT SUM(j.quantity - CASE WHEN d.kind = 'stock-audits' THEN COALESCE(j.expected_quantity, j.quantity) ELSE 0 END)
                FROM JSON_TABLE(d.items, '$[*]' COLUMNS(product_id INT PATH '$.product_id', variant_id INT PATH '$.product_variant_id', quantity BIGINT PATH '$.quantity', expected_quantity BIGINT PATH '$.expected_quantity')) j
                WHERE COALESCE(j.variant_id, j.product_id) = ?";

        $reversalType = Movement::ADJUSTMENT_REVERSAL;
        $adjustmentReference = $this->db->getDatabasePlatform()->getConcatExpression("'".Movement::ADJUSTMENT_REFERENCE_PREFIX."'", 'm.id');

        $records = <<<SQL
            SELECT 'orders' AS resource, d.id, d.number, d.status, COALESCE(s.order_date, d.created_at) AS record_date,
                (SELECT -SUM(l.quantity) FROM inv_sales_order_line l
                    WHERE l.sales_order_id = s.document_id AND l.product_id = ? AND l.removed_at IS NULL) AS quantity
            FROM inv_document d JOIN inv_sales_order s ON s.document_id = d.id
            UNION ALL
            SELECT 'purchase-orders', d.id, d.number, d.status, COALESCE(p.order_date, d.created_at),
                (SELECT SUM(l.quantity) FROM inv_purchase_order_line l
                    WHERE l.purchase_order_id = p.document_id AND l.product_id = ? AND l.removed_at IS NULL)
            FROM inv_document d JOIN inv_purchase_order p ON p.document_id = d.id
            UNION ALL
            SELECT d.kind, d.id, d.number, d.status, d.created_at, ($documentQuantity)
            FROM inv_document d
            WHERE d.kind IN ('stock-audits', 'stock-transfers')
            UNION ALL
            SELECT CASE WHEN m.type = '$reversalType' OR EXISTS (
                    SELECT 1 FROM inv_movement reversal
                    WHERE reversal.product_id = m.product_id AND reversal.type = '$reversalType'
                        AND reversal.reference = $adjustmentReference
                ) THEN 'stock-movements' ELSE 'stock-adjustments' END,
                m.id, NULL, NULL, m.created_at, m.quantity
            FROM inv_movement m
            WHERE m.product_id = ? AND (
                (m.reference = '' AND m.type IN ('manual', 'count', 'damage', 'return')) OR m.type = '$reversalType'
            )
            UNION ALL
            SELECT 'item-fulfillments', f.id, f.number, f.status, COALESCE(f.fulfillment_date, f.created_at),
                (SELECT -SUM(l.quantity) FROM inv_item_fulfillment_line l
                    WHERE l.fulfillment_id = f.id AND l.product_id = ? AND l.removed_at IS NULL AND l.quantity > 0)
            FROM inv_item_fulfillment f
            WHERE f.status <> 'voided'
            UNION ALL
            SELECT 'item-receipts', r.id, r.number, r.posting_status, r.received_date,
                (SELECT SUM(l.quantity) FROM inv_item_receipt_line l
                    WHERE l.receipt_id = r.id AND l.product_id = ? AND l.removed_at IS NULL AND l.quantity > 0)
            FROM inv_item_receipt r
            SQL;

        $parameters = array_fill(0, 6, $productId);
        $types = array_fill(0, 6, ParameterType::INTEGER);
        $total = (int) $this->db->fetchOne("SELECT COUNT(*) FROM ($records) records WHERE quantity IS NOT NULL", $parameters, $types);
        $rows = [];
        if ($total && $page - 1 <= intdiv($total - 1, $limit)) {
            $sql = $this->db->getDatabasePlatform()->modifyLimitQuery(
                "SELECT * FROM ($records) records WHERE quantity IS NOT NULL ORDER BY record_date DESC, resource ASC, id DESC",
                $limit,
                ($page - 1) * $limit,
            );
            $rows = $this->db->fetchAllAssociative($sql, $parameters, $types);
        }

        return [
            'data' => array_map(static fn (array $row) => [
                'resource' => $row['resource'],
                'id' => (int) $row['id'],
                'number' => $row['number'],
                'status' => $row['status'],
                'quantity' => (int) $row['quantity'],
                'date' => null === $row['record_date'] ? null : substr($row['record_date'], 0, 10),
            ], $rows),
            'meta' => ['total' => $total, 'current_page' => $page, 'per_page' => $limit],
        ];
    }
}
