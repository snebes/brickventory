<?php

declare(strict_types=1);

namespace App\Inventory;

use Doctrine\DBAL\Connection;

/** Live, warehouse-scoped inventory projection; no independently editable stock counters. */
final readonly class InventoryBuckets
{
    public function __construct(private Connection $db)
    {
    }

    public static function selectSql(bool $sqlite = false, bool $includeReleasedDemand = true): string
    {
        $transfer = $sqlite
            ? "SELECT CAST(json_extract(j.value,'$.product_id') AS INTEGER) AS product_id, COALESCE(loc.warehouse_id,0) AS warehouse_id, SUM(CAST(json_extract(j.value,'$.quantity') AS INTEGER)) AS quantity FROM inv_document d JOIN json_each(d.items) j JOIN inv_location loc ON loc.id=CAST(json_extract(d.details,'$.from_location_id') AS INTEGER) WHERE d.kind='stock-transfers' AND d.status='prepared' GROUP BY product_id,warehouse_id"
            : "SELECT j.product_id, COALESCE(loc.warehouse_id,0) AS warehouse_id, SUM(j.quantity) AS quantity FROM inv_document d JOIN JSON_TABLE(d.items, '$[*]' COLUMNS(product_id INT PATH '$.product_id', quantity BIGINT PATH '$.quantity')) j ON 1=1 JOIN inv_location loc ON loc.id=CAST(JSON_UNQUOTE(JSON_EXTRACT(d.details,'$.from_location_id')) AS UNSIGNED) WHERE d.kind='stock-transfers' AND d.status='prepared' GROUP BY j.product_id,loc.warehouse_id";

        $remaining = 'l.quantity-l.shipped_quantity-l.legacy_unshipped_quantity'.($includeReleasedDemand ? '-l.released_quantity' : '');

        return "WITH onhand AS (SELECT b.product_id,COALESCE(loc.warehouse_id,0) AS warehouse_id,SUM(b.quantity) AS quantity FROM inv_balance b JOIN inv_location loc ON loc.id=b.location_id GROUP BY b.product_id,loc.warehouse_id),
        demand AS (SELECT l.product_id,COALESCE(loc.warehouse_id,0) AS warehouse_id,SUM(CASE WHEN {$remaining}>0 THEN {$remaining} ELSE 0 END) AS quantity FROM inv_sales_order_line l JOIN inv_sales_order s ON s.document_id=l.sales_order_id JOIN inv_document d ON d.id=s.document_id JOIN inv_location loc ON loc.id=s.location_id WHERE l.removed_at IS NULL AND l.is_closed=0 AND d.status IN ('pending_fulfillment','partially_fulfilled') GROUP BY l.product_id,loc.warehouse_id),
        incoming AS (SELECT l.product_id,COALESCE(p.warehouse_id,0) AS warehouse_id,SUM(CASE WHEN l.quantity>l.received_quantity THEN l.quantity-l.received_quantity ELSE 0 END) AS quantity FROM inv_purchase_order_line l JOIN inv_purchase_order p ON p.document_id=l.purchase_order_id JOIN inv_document d ON d.id=p.document_id WHERE l.removed_at IS NULL AND l.is_closed=0 AND d.status IN ('pending_receipt','partially_received') GROUP BY l.product_id,p.warehouse_id),
        transfers AS ($transfer),
        serialholds AS (SELECT t.product_id,COALESCE(loc.warehouse_id,0) AS warehouse_id,SUM(t.quantity) AS quantity FROM inv_trace_balance t JOIN inv_product_serial s ON s.product_id=t.product_id AND s.serial_number=t.serial JOIN inv_location loc ON loc.id=t.location_id WHERE t.quantity>0 AND t.serial<>'' AND s.status IN ('reserved','damaged') GROUP BY t.product_id,loc.warehouse_id),
        holds AS (SELECT product_id,warehouse_id,SUM(quantity) AS quantity FROM (SELECT * FROM transfers UNION ALL SELECT * FROM serialholds) h GROUP BY product_id,warehouse_id),
        positions AS (SELECT product_id,warehouse_id FROM onhand UNION SELECT product_id,warehouse_id FROM demand UNION SELECT product_id,warehouse_id FROM incoming UNION SELECT product_id,warehouse_id FROM holds),
        totals AS (SELECT p.product_id,p.warehouse_id,COALESCE(o.quantity,0) AS on_hand,COALESCE(d.quantity,0) AS demand,COALESCE(i.quantity,0) AS on_order,COALESCE(h.quantity,0) AS held FROM positions p LEFT JOIN onhand o ON o.product_id=p.product_id AND o.warehouse_id=p.warehouse_id LEFT JOIN demand d ON d.product_id=p.product_id AND d.warehouse_id=p.warehouse_id LEFT JOIN incoming i ON i.product_id=p.product_id AND i.warehouse_id=p.warehouse_id LEFT JOIN holds h ON h.product_id=p.product_id AND h.warehouse_id=p.warehouse_id),
        commitments AS (SELECT *,CASE WHEN on_hand-held<=0 THEN 0 WHEN on_hand-held<demand THEN on_hand-held ELSE demand END AS committed FROM totals)
        SELECT product_id,warehouse_id,on_order AS quantity_on_order,on_hand AS quantity_on_hand,CASE WHEN on_hand-held-committed>0 THEN on_hand-held-committed ELSE 0 END AS quantity_available,demand-committed+CASE WHEN on_hand<0 THEN -on_hand ELSE 0 END AS quantity_back_ordered,committed AS quantity_committed,held AS other_reserved_quantity,on_hand-held-demand AS net_available_quantity FROM commitments";
    }

    public function forProduct(int $productId): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT * FROM inv_product_warehouse_inventory WHERE product_id=? ORDER BY warehouse_id', [$productId]);

        return array_map(self::view(...), $rows);
    }

    public function enrich(array $products, ?int $warehouseId = null, bool $includeWarehouses = false): array
    {
        if (!$products) {
            return [];
        }
        $grouped = [];
        foreach (array_chunk(array_column($products, 'id'), 500) as $ids) {
            $rows = $this->db->fetchAllAssociative('SELECT * FROM inv_product_warehouse_inventory WHERE product_id IN (?)'.(null !== $warehouseId ? ' AND warehouse_id='.(int) $warehouseId : ''), [$ids], [\Doctrine\DBAL\ArrayParameterType::INTEGER]);
            foreach ($rows as $row) {
                $grouped[(int) $row['product_id']][] = self::view($row);
            }
        }
        foreach ($products as &$product) {
            foreach (['quantityOnOrder', 'quantityOnHand', 'quantityAvailable', 'quantityBackOrdered', 'quantityCommitted'] as $key) {
                $product[$key] = array_sum(array_column($grouped[$product['id']] ?? [], $key));
            }
            if ($includeWarehouses) {
                $product['warehouse_inventory'] = $grouped[$product['id']] ?? [];
            }
        }unset($product);

        return $products;
    }

    public static function view(array $row): array
    {
        $out = ['product_id' => (int) $row['product_id'], 'warehouse_id' => (int) $row['warehouse_id'] ?: null];
        foreach (['quantityOnOrder' => 'quantity_on_order', 'quantityOnHand' => 'quantity_on_hand', 'quantityAvailable' => 'quantity_available', 'quantityBackOrdered' => 'quantity_back_ordered', 'quantityCommitted' => 'quantity_committed', 'other_reserved_quantity' => 'other_reserved_quantity', 'net_available_quantity' => 'net_available_quantity'] as $key => $column) {
            $out[$key] = (int) $row[$column];
        }

        return $out;
    }
}
