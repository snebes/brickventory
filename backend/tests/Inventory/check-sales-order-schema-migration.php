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

$stateFile = '/tmp/brickventory-sales-schema-'.hash('sha256', $db->getDatabase()).'.json';
function assertThat(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function digest($db): string
{
    $hash = hash_init('sha256');
    foreach (['inv_document', 'inv_movement', 'inv_balance', 'inv_trace_balance'] as $table) {
        foreach ($db->iterateAssociative('SELECT * FROM '.$table.' ORDER BY id') as $row) {
            unset($row['sales_order_line_id'],$row['item_fulfillment_line_id']);
            if ('inv_document' === $table) {
                unset($row['status']);
            }hash_update($hash, json_encode($row));
        }
    }

    return hash_final($hash);
}
if (($argv[1] ?? '') === 'before') {
    assertThat(!$db->createSchemaManager()->tablesExist(['inv_sales_order']), 'Use a fresh database migrated to the purchase-order schema.');
    $key = bin2hex(random_bytes(5));
    $p = $inventory->create('products', ['sku' => 'LEGACY-SO-'.$key, 'name' => 'Legacy sales item', 'price' => '.1235']);
    $w = $inventory->create('warehouses', ['name' => 'Legacy sales warehouse']);
    $loc = $inventory->create('locations', ['name' => 'Legacy sales bin', 'code' => 'SO-'.$key, 'warehouse_id' => $w->id]);
    $ids = [];
    foreach (['partial', 'cancel', 'reverted'] as $mode) {
        $line = ['id' => 10, 'product_id' => $p->id, 'quantity' => 10, 'unit_price' => '.1235', 'shipped_quantity' => 'partial' === $mode ? 3 : 0, 'returned_quantity' => 0, 'serials' => [], 'batch' => ''];
        $details = ['customer_name' => 'Legacy buyer', 'location_id' => $loc->id, 'order_date' => '2026-01-02', 'currency' => 'USD', 'shipments' => 'partial' === $mode ? [['items' => [['id' => 10, 'quantity' => 3]], 'carrier' => 'Legacy', 'tracking_number' => 'LEGACY-TRACK', 'created_at' => '2026-01-03T00:00:00+00:00']] : ('reverted' === $mode ? [['items' => [['id' => 10, 'quantity' => 2]], 'created_at' => '2026-01-03T00:00:00+00:00']] : [])];
        $db->insert('inv_document', ['kind' => 'orders', 'number' => 'SO-'.$key.'-'.$mode, 'status' => 'partial' === $mode ? 'processing' : 'pending', 'items' => json_encode([$line]), 'details' => json_encode($details), 'created_at' => '2026-01-02 00:00:00']);
        $ids[$mode] = (int) $db->lastInsertId();
    }
    $db->insert('inv_balance', ['product_id' => $p->id, 'location_id' => $loc->id, 'quantity' => 5, 'created_at' => '2026-01-02 00:00:00']);
    $db->insert('inv_movement', ['product_id' => $p->id, 'location_id' => $loc->id, 'quantity' => -10, 'quantity_before' => 15, 'quantity_after' => 5, 'type' => 'sale', 'reference' => 'SO-'.$key.'-partial', 'reason' => 'Legacy allocation', 'details' => '[]', 'created_at' => '2026-01-02 00:00:00']);
    $b = new App\Inventory\SalesOrderSchemaBackfill($db, new App\Inventory\DocumentTotals());
    assertThat(!$b->inspect()['issues'], 'Legacy fixtures must reconcile.');
    file_put_contents($stateFile, json_encode(['ids' => $ids, 'p' => $p->id, 'loc' => $loc->id, 'digest' => digest($db)]));
    echo "Legacy partial, open and reverted shipments seeded.\n";
    exit;
}
$s = json_decode(file_get_contents($stateFile), true);
assertThat($s['digest'] === digest($db), 'Migration changed stock or legacy JSON.');
$b = new App\Inventory\SalesOrderSchemaBackfill($db, new App\Inventory\DocumentTotals());
assertThat(!$b->verify(), 'Counters failed reconciliation.');
assertThat(0 === $b->apply(), 'Backfill retry changed data.');
$partial = $inventory->get('orders', $s['ids']['partial']);
assertThat('partially_fulfilled' === $partial->status, 'Status mapping failed.');
assertThat(7 === $partial->items[0]['legacy_unshipped_quantity'], 'Preissued credit is missing.');
assertThat(1 === (int) $db->fetchOne('SELECT COUNT(*) FROM inv_item_fulfillment_line WHERE sales_order_id=? AND unit_rate IS NULL', [$partial->id]), 'Unknown historical price must stay unknown.');
assertThat('voided' === $db->fetchOne('SELECT status FROM inv_item_fulfillment WHERE sales_order_id=?', [$s['ids']['reverted']]), 'Reverted historical shipment was reposted.');
$f = $container->get(App\Inventory\ItemFulfillments::class);
$uuid = fn () => Symfony\Component\Uid\Uuid::v4()->toRfc4122();
$record = $f->create($partial->id, ['edit_token' => App\Inventory\SalesOrderWorkflow::token($partial), 'request_id' => $uuid(), 'items' => [['id' => 10, 'quantity' => 7]], 'status' => 'shipped']);
assertThat(5 === (int) $db->fetchOne('SELECT quantity FROM inv_balance WHERE product_id=?', [$s['p']]), 'Legacy fulfillment deducted preissued stock twice.');
$f->update($record->id, ['edit_token' => App\Inventory\ItemFulfillments::token($record), 'request_id' => $uuid(), 'items' => [['id' => 10, 'quantity' => 5]]]);
assertThat(7 === (int) $db->fetchOne('SELECT quantity FROM inv_balance WHERE product_id=?', [$s['p']]), 'Legacy shipment correction must restore stock.');
$inventory->action('orders', $s['ids']['cancel'], 'cancel', []);
assertThat(17 === (int) $db->fetchOne('SELECT quantity FROM inv_balance WHERE product_id=?', [$s['p']]), 'Cancellation did not release preissued inventory.');
$inventory->action('orders', $s['ids']['cancel'], 'cancel', []);
assertThat(17 === (int) $db->fetchOne('SELECT quantity FROM inv_balance WHERE product_id=?', [$s['p']]), 'Cancellation released stock twice.');
$fl = (int) $db->fetchOne('SELECT id FROM inv_item_fulfillment_line WHERE fulfillment_id=?', [$record->id]);
$other = (int) $db->fetchOne('SELECT id FROM inv_sales_order_line WHERE sales_order_id=?', [$s['ids']['cancel']]);
try {
    $db->transactional(fn () => $db->update('inv_item_fulfillment_line', ['sales_order_line_id' => $other], ['id' => $fl]));
    throw new RuntimeException('Cross-order FK accepted.');
} catch (Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException) {
}
try {
    $db->transactional(fn () => $db->update('inv_item_fulfillment_line', ['quantity' => -1], ['id' => $fl]));
    throw new RuntimeException('Negative fulfillment accepted.');
} catch (Doctrine\DBAL\Exception\DriverException) {
}
echo "Sales migration preserves stock/archives, legacy credits, unknown rates and reverted history; correction, cancellation, retries and ownership checks pass.\n";
