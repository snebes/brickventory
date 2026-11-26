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
$digest = hash_init('sha256');
foreach (['SELECT id, kind, number, status, supplier_id, items, details FROM inv_document ORDER BY id', 'SELECT * FROM inv_movement ORDER BY id', 'SELECT * FROM inv_balance ORDER BY id'] as $sql) {
    foreach ($connection->iterateAssociative($sql) as $row) {
        unset($row['item_receipt_id']);
        hash_update($digest, json_encode($row, JSON_THROW_ON_ERROR));
    }
}
$path = '/tmp/brickventory-item-receipt-migration-digest';
if (($argv[1] ?? '') === 'before') {
    file_put_contents($path, hash_final($digest));
    exit;
}
if (trim(file_get_contents($path)) !== hash_final($digest)) {
    throw new RuntimeException('Inventory or purchase-order history changed during migration.');
}
$expected = 0;
foreach ($connection->iterateAssociative("SELECT id, details FROM inv_document WHERE kind = 'purchase-orders'") as $po) {
    $history = json_decode($po['details'], true, flags: JSON_THROW_ON_ERROR)['receipts'] ?? [];
    foreach ($history as $index => $legacy) {
        ++$expected;
        $receipt = $connection->fetchAssociative('SELECT * FROM inv_item_receipt WHERE number = ?', ['IR-LEGACY-'.$po['id'].'-'.($index + 1)]);
        if (!$receipt || (int) $receipt['purchase_order_id'] !== (int) $po['id']) {
            throw new RuntimeException('Legacy receipt missing.');
        }
        $items = json_decode($receipt['items'], true, flags: JSON_THROW_ON_ERROR);
        if (array_column($items, 'quantity_to_receive') !== array_column($legacy['items'], 'quantity_to_receive')) {
            throw new RuntimeException('Receipt quantities changed.');
        }
    }
}
if ($expected !== (int) $connection->fetchOne('SELECT COUNT(*) FROM inv_item_receipt')) {
    throw new RuntimeException('Incorrect migrated receipt count.');
}
echo "Migrated $expected legacy receipts; purchase-order, stock and movement history unchanged.\n";
