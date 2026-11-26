<?php

// Opt-in integration check; uses only a dedicated migrated database ending in _test.
$backend = dirname(__DIR__, 2);
require $backend.'/vendor/autoload.php';
$url = getenv('INVENTORY_MYSQL_TEST_URL') ?: throw new RuntimeException('Set INVENTORY_MYSQL_TEST_URL to a dedicated migrated database (Symfony appends _test).');
$_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = $url;
putenv('DATABASE_URL='.$url);
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'test';
putenv('APP_ENV=test');
(new Symfony\Component\Dotenv\Dotenv())->bootEnv($backend.'/.env');
$kernel = new App\Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$connection = $container->get('doctrine')->getConnection();
if (!str_ends_with($connection->getDatabase(), '_test')) {
    throw new RuntimeException('Only dedicated test databases are permitted.');
}
$inventory = $container->get(App\Inventory\InventoryService::class);
$db = $connection;
$stateFile = '/tmp/brickventory-po-schema-'.hash('sha256', $db->getDatabase()).'.json';
function digest(Doctrine\DBAL\Connection $db): string
{
    $hash = hash_init('sha256');
    foreach (['inv_document', 'inv_item_receipt', 'inv_movement', 'inv_balance', 'inv_trace_balance'] as $table) {
        foreach ($db->iterateAssociative('SELECT * FROM '.$table.' ORDER BY id') as $row) {
            foreach (['item_receipt_line_id', 'warehouse_id', 'currency_code', 'posting_status', 'version', 'storage_version', 'updated_at', 'snapshot_details'] as $key) {
                if ('inv_item_receipt' === $table || 'item_receipt_line_id' === $key) {
                    unset($row[$key]);
                }
            }
            // Only explicit receipt-line/header references may be enriched during migration.
            if ('inv_movement' === $table) {
                unset($row['item_receipt_id']);
            }
            hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR));
        }
    }

    return hash_final($hash);
}
function assertThat(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
if (($argv[1] ?? '') === 'before') {
    assertThat(!$db->createSchemaManager()->tablesExist(['inv_purchase_order']), 'Use a dedicated database migrated only to Version20261119052116.');
    $key = bin2hex(random_bytes(5));
    $p = $inventory->create('products', ['sku' => 'NORMALIZE-'.$key, 'name' => 'Migration product', 'cost' => '.1235']);
    $other = $inventory->create('products', ['sku' => 'NORMALIZE-OTHER-'.$key, 'name' => 'Unknown legacy cost']);
    $vendor = $inventory->create('suppliers', ['name' => 'Schema migration vendor']);
    $warehouse = $inventory->create('warehouses', ['name' => 'Schema migration warehouse']);
    $location = $inventory->create('locations', ['warehouse_id' => $warehouse->id, 'name' => 'Original receipt bin', 'code' => 'SCHEMA-'.$key]);
    $moves = [];
    $balances = [];
    foreach ([[$p, 5], [$p, 2], [$p, 3], [$p, -1], [$p, -2], [$other, 1], [$other, -1]] as [$product,$quantity]) {
        $before = $balances[$product->id] ?? 0;
        $balances[$product->id] = $before + $quantity;
        $db->insert('inv_movement', ['product_id' => $product->id, 'location_id' => $location->id, 'quantity' => $quantity, 'quantity_before' => $before, 'quantity_after' => $balances[$product->id], 'type' => $quantity > 0 ? 'purchase' : 'receipt_adjustment', 'reference' => 'Legacy fixture', 'reason' => '', 'details' => '[]', 'created_at' => '2026-01-04 03:04:05']);
        $moves[] = (int) $db->lastInsertId();
    }
    foreach ($balances as $productId => $quantity) {
        $db->insert('inv_balance', ['product_id' => $productId, 'location_id' => $location->id, 'quantity' => $quantity, 'created_at' => '2026-01-04 03:04:05']);
    }
    $items = [
        ['id' => 10, 'product_id' => $p->id, 'quantity' => 5, 'received_quantity' => 7, 'unit_price' => '0.1235', 'supplier_sku' => 'VENDOR-A', 'tax' => '0.00', 'discount_type' => 'fixed', 'discount_value' => '0.00', 'batch' => '', 'serials' => [], 'expires_at' => null],
        ['id' => 20, 'product_id' => $p->id, 'quantity' => 3, 'received_quantity' => 0, 'unit_price' => '0.2345', 'supplier_sku' => 'VENDOR-B', 'tax' => '0.00', 'discount_type' => 'fixed', 'discount_value' => '0.00', 'batch' => '', 'serials' => [], 'expires_at' => null],
        ['id' => 30, 'product_id' => $other->id, 'quantity' => 2, 'received_quantity' => 0, 'unit_price' => '1.00', 'closed' => true],
    ];
    $details = ['warehouse_id' => $warehouse->id, 'order_date' => '2026-01-02', 'expected_date' => '2026-02-03', 'currency' => 'USD', 'payment_terms' => 'Net 30', 'notes' => 'Preserve memo', 'tax' => '0.07', 'shipping' => '0.0035', 'next_line_id' => 40];
    $db->insert('inv_document', ['kind' => 'purchase-orders', 'number' => 'SCHEMA-'.$key, 'status' => 'partially_received', 'supplier_id' => $vendor->id, 'vendor_number' => 'Vendor '.$key, 'vendor_number_key' => App\Inventory\PurchaseOrderVendorNumber::key('Vendor '.$key), 'created_at' => '2026-01-02 03:04:05', 'items' => json_encode($items), 'details' => json_encode($details)]);
    $poId = (int) $db->lastInsertId();
    $snapshot = static fn ($id, $quantity, $product, $cost, $movement) => ['id' => $id, 'quantity_to_receive' => $quantity, 'receiving_location_id' => $location->id, 'ordered_quantity' => 10 === $id ? 5 : (20 === $id ? 3 : 2), 'previously_received_quantity' => 0, 'unit_cost' => $cost, 'product_id' => $product->id, 'sku' => $product->sku, 'name' => $product->name, 'location' => $location->name, 'movement_id' => $movement];
    $original1 = $snapshot(10, 5, $p, '0.1235', $moves[0]);
    $removed = $snapshot(20, 2, $p, '0.2345', $moves[1]);
    $current1 = $snapshot(10, 4, $p, '0.1235', $moves[0]);
    $current1['correction_movement_ids'] = [$moves[3]];
    $original3 = $snapshot(30, 1, $other, null, $moves[5]);
    $history = ['created_at' => '2026-01-05T03:04:05+00:00', 'request_id' => Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'request_hash' => str_repeat('a', 64), 'before' => [$original1, $removed], 'after' => [$current1], 'movement_ids' => [$moves[3], $moves[4]], 'over_receipt_confirmed' => false];
    $receiptIds = [];
    foreach ([[[$current1], [$history], false], [[$snapshot(10, 3, $p, '0.2345', $moves[2])], [], false], [[], [['created_at' => '2026-01-05T03:04:05+00:00', 'before' => [$original3], 'after' => [], 'movement_ids' => [$moves[6]]]], true]] as $i => [$rows,$revisions,$voided]) {
        $meta = ['warehouse_id' => $warehouse->id, 'warehouse_name' => $warehouse->name, 'currency' => 'USD', 'supplier_name' => $vendor->name, 'purchase_order_number' => 'SCHEMA-'.$key, 'edit_history' => $revisions, 'revision' => count($revisions), 'voided' => $voided, 'legacy' => 2 === $i];
        $db->insert('inv_item_receipt', ['number' => 'IR-SCHEMA-'.$key.'-'.$i, 'purchase_order_id' => $poId, 'received_date' => '2026-01-04', 'reference' => 'Delivery '.$i, 'notes' => 'Preserve receipt', 'items' => json_encode($rows), 'details' => json_encode($meta), 'created_at' => '2026-01-04 03:04:05']);
        $receiptIds[] = (int) $db->lastInsertId();
    }
    $backfill = new App\Inventory\PurchaseOrderSchemaBackfill($db, new App\Inventory\DocumentTotals());
    $bad = $items;
    $bad[0]['received_quantity'] = 99;
    $db->update('inv_document', ['items' => json_encode($bad)], ['id' => $poId]);
    assertThat(1 === count($backfill->inspect()['issues']), 'Preflight must detect a mismatched received counter.');
    $db->update('inv_document', ['items' => json_encode($items)], ['id' => $poId]);
    assertThat(!$backfill->inspect()['issues'], 'Valid legacy fixture should pass preflight.');
    file_put_contents($stateFile, json_encode(['po' => $poId, 'receipts' => $receiptIds, 'product' => $p->id, 'warehouse' => $warehouse->id, 'vendor' => $vendor->id, 'digest' => digest($db), 'total' => (new App\Inventory\DocumentTotals())->calculate($items, $details)['total']], JSON_THROW_ON_ERROR));
    echo "Legacy partial/over-received/voided receipts seeded; invalid received counters detected before schema changes.\n";
    exit;
}
$state = json_decode(file_get_contents($stateFile), true, flags: JSON_THROW_ON_ERROR);
assertThat($state['digest'] === digest($db), 'Migration changed legacy JSON, balances or stock movement quantities.');
$poId = $state['po'];
assertThat([10, 20, 30] === array_map('intval', $db->fetchFirstColumn('SELECT line_key FROM inv_purchase_order_line WHERE purchase_order_id = ? ORDER BY position', [$poId])), 'Line keys/order changed.');
assertThat(4 === (int) $db->fetchOne('SELECT COUNT(*) FROM inv_item_receipt_line WHERE purchase_order_id = ?', [$poId]), 'Missing current or removed receipt rows.');
assertThat(2 === (int) $db->fetchOne('SELECT COUNT(*) FROM inv_item_receipt_line WHERE purchase_order_id = ? AND quantity = 0 AND removed_at IS NOT NULL', [$poId]), 'Removed/voided receipt rows were not preserved.');
assertThat(2 === (int) $db->fetchOne('SELECT COUNT(*) FROM inv_item_receipt_revision v JOIN inv_item_receipt r ON r.id = v.receipt_id WHERE r.purchase_order_id = ?', [$poId]), 'Correction revisions missing.');
assertThat(1 === (int) $db->fetchOne('SELECT COUNT(*) FROM inv_item_receipt_line WHERE receipt_id = ? AND unit_cost IS NULL', [$state['receipts'][2]]), 'Unknown historical cost was invented.');
assertThat($state['total'] === App\Inventory\DecimalAmount::value(Brick\Math\BigDecimal::of($db->fetchOne('SELECT total FROM inv_purchase_order WHERE document_id = ?', [$poId]))), 'Purchase-order money changed.');
assertThat(0 === (new App\Inventory\PurchaseOrderSchemaBackfill($db, new App\Inventory\DocumentTotals()))->apply(), 'Backfill retry must be a no-op.');
$po = $inventory->get('purchase-orders', $poId);
assertThat([7, 0, 0] === array_column($po->items, 'received_quantity'), 'Normalized API received quantities differ.');
$receiptService = $container->get(App\Inventory\ItemReceipts::class);
$receipt = $receiptService->get($state['receipts'][0]);
$edited = $container->get(App\Inventory\ItemReceiptEditing::class)->edit($receipt->id, ['edit_token' => App\Inventory\ItemReceiptEditing::token($receipt), 'request_id' => Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'confirm_over_receipt' => false, 'items' => [['id' => 10, 'quantity_to_receive' => 3]]]);
assertThat(2 === $edited->details['revision'], 'Migrated receipt cannot be edited.');
assertThat(6 === (int) $db->fetchOne('SELECT received_quantity FROM inv_purchase_order_line WHERE purchase_order_id = ? AND line_key = 10', [$poId]), 'Receipt correction did not update relational PO quantity.');
assertThat(6 === (int) $db->fetchOne('SELECT SUM(quantity) FROM inv_balance WHERE product_id = ?', [$state['product']]), 'Receipt correction stock incorrect.');
$otherPo = $inventory->create('purchase-orders', ['supplier_id' => $state['vendor'], 'warehouse_id' => $state['warehouse'], 'currency' => 'USD', 'vendor_number' => 'other-schema-'.bin2hex(random_bytes(3)), 'items' => [['product_id' => $state['product'], 'quantity' => 1]]]);
$otherLine = (int) $db->fetchOne('SELECT id FROM inv_purchase_order_line WHERE purchase_order_id = ?', [$otherPo->id]);
$line = (int) $db->fetchOne('SELECT id FROM inv_item_receipt_line WHERE receipt_id = ? AND quantity > 0', [$receipt->id]);
try {
    $db->transactional(fn () => $db->update('inv_item_receipt_line', ['purchase_order_line_id' => $otherLine], ['id' => $line]));
    throw new RuntimeException('Cross-PO receipt line link was accepted.');
} catch (Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException) {
}
try {
    $db->transactional(fn () => $db->update('inv_item_receipt_line', ['quantity' => -1], ['id' => $line]));
    throw new RuntimeException('Negative receipt quantity was accepted.');
} catch (Doctrine\DBAL\Exception\DriverException) {
}
echo "Normalized migration preserved stock, money, IDs and audit history; migrated receipt editing, retry and ownership/quantity constraints pass.\n";
