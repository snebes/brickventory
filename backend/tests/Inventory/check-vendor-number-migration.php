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
if (($argv[1] ?? '') === 'set-reference') {
    $id = $connection->fetchOne("SELECT id FROM inv_document WHERE kind = 'purchase-orders' ORDER BY id LIMIT 1");
    $connection->update('inv_document', ['vendor_number' => 'ROLLBACK-REFERENCE', 'vendor_number_key' => App\Inventory\PurchaseOrderVendorNumber::key('ROLLBACK-REFERENCE')], ['id' => $id]);
    exit;
}
$digest = hash_init('sha256');
foreach (['SELECT id, kind, number, status, supplier_id, items, details FROM inv_document ORDER BY id', 'SELECT * FROM inv_movement ORDER BY id', 'SELECT * FROM inv_balance ORDER BY id'] as $sql) {
    foreach ($connection->iterateAssociative($sql) as $row) {
        if (isset($row['details'])) {
            $row['details'] = json_decode($row['details'], true, flags: JSON_THROW_ON_ERROR);
            unset($row['details']['vendor_number']);
        }
        hash_update($digest, json_encode($row, JSON_THROW_ON_ERROR));
    }
}
$path = '/tmp/brickventory-vendor-number-migration-digest';
if (($argv[1] ?? '') === 'before') {
    file_put_contents($path, hash_final($digest));
} else {
    if (trim(file_get_contents($path)) !== hash_final($digest)) {
        throw new RuntimeException('Inventory or transaction history changed during migration.');
    }
    $missing = (int) $connection->fetchOne("SELECT COUNT(*) FROM inv_document WHERE kind = 'purchase-orders' AND (vendor_number IS NULL OR vendor_number = '' OR vendor_number_key IS NULL)");
    if ($missing) {
        throw new RuntimeException('Legacy POs have missing vendor references.');
    }
    if (($argv[1] ?? '') === 'assert-reference' && 1 !== (int) $connection->fetchOne("SELECT COUNT(*) FROM inv_document WHERE vendor_number = 'ROLLBACK-REFERENCE'")) {
        throw new RuntimeException('Rollback lost the custom vendor reference.');
    }
    echo "Legacy vendor references backfilled; inventory and transaction history unchanged.\n";
}
