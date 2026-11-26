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
if (($argv[1] ?? '') === 'worker') {
    [$poId, $token, $requestId] = array_slice($argv, 2);
    echo "READY\n";
    fflush(STDOUT);
    fgets(STDIN);
    try {
        $receipt = $inventory->createItemReceipt((int) $poId, ['edit_token' => $token, 'request_id' => $requestId, 'items' => [['id' => 1, 'quantity_to_receive' => 3]]]);
        echo 'POSTED:'.$receipt->id."\n";
    } catch (Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
        echo "CONFLICT\n";
    }
    exit;
}
function race(array $jobs, string $backend): array
{
    $workers = [];
    foreach ($jobs as $job) {
        $process = proc_open([PHP_BINARY, __FILE__, 'worker', ...$job], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $backend);
        if ('READY' !== trim(fgets($pipes[1]))) {
            throw new RuntimeException(stream_get_contents($pipes[2]));
        }
        $workers[] = [$process, $pipes];
    }
    foreach ($workers as [$process, $pipes]) {
        fwrite($pipes[0], "GO\n");
        fclose($pipes[0]);
    }
    $result = [];
    foreach ($workers as [$process, $pipes]) {
        $result[] = trim(stream_get_contents($pipes[1]));
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (0 !== proc_close($process)) {
            throw new RuntimeException($error.' '.json_encode($result));
        }
    }
    sort($result);

    return $result;
}
$key = bin2hex(random_bytes(5));
$product = $inventory->create('products', ['name' => 'Receipt race', 'sku' => 'RECEIPT-RACE-'.$key]);
$vendor = $inventory->create('suppliers', ['name' => 'Receipt race '.$key]);
$warehouse = $inventory->create('warehouses', ['name' => 'Receipt race '.$key]);
foreach ([true, false] as $sameRequest) {
    $po = $inventory->create('purchase-orders', ['warehouse_id' => $warehouse->id, 'supplier_id' => $vendor->id, 'vendor_number' => 'RACE-'.$key.'-'.($sameRequest ? 'same' : 'different'), 'items' => [['product_id' => $product->id, 'quantity' => 5]]]);
    $token = App\Inventory\PurchaseOrderEditing::token($po);
    $requestId = Symfony\Component\Uid\Uuid::v4()->toRfc4122();
    $otherId = $sameRequest ? $requestId : Symfony\Component\Uid\Uuid::v4()->toRfc4122();
    $results = race([[$po->id, $token, $requestId], [$po->id, $token, $otherId]], $backend);
    $count = (int) $connection->fetchOne('SELECT COUNT(*) FROM inv_item_receipt WHERE purchase_order_id = ?', [$po->id]);
    $items = $connection->fetchAllAssociative('SELECT received_quantity FROM inv_purchase_order_line WHERE purchase_order_id = ? AND removed_at IS NULL ORDER BY position', [$po->id]);
    $posted = array_values(array_filter($results, static fn ($result) => str_starts_with($result, 'POSTED:')));
    if (1 !== $count || 3 !== $items[0]['received_quantity'] || ($sameRequest ? $results[0] !== $results[1] || 2 !== count($posted) : 1 !== count($posted) || !in_array('CONFLICT', $results, true))) {
        throw new RuntimeException(json_encode([$results, $count, $items]));
    }
    echo json_encode(['same_request' => $sameRequest, 'results' => $results, 'receipt_count' => $count])."\n";
}
$quantity = (int) $connection->fetchOne('SELECT SUM(quantity) FROM inv_balance WHERE product_id = ?', [$product->id]);
$movements = (int) $connection->fetchOne('SELECT COUNT(*) FROM inv_movement WHERE product_id = ? AND item_receipt_id IS NOT NULL', [$product->id]);
if (6 !== $quantity || 2 !== $movements) {
    throw new RuntimeException('Concurrent receipts duplicated stock or movements.');
}
echo "Concurrent receipts post stock exactly once.\n";
$locations = (int) $connection->fetchOne('SELECT COUNT(*) FROM inv_location WHERE warehouse_id = ?', [$warehouse->id]);
if (1 !== $locations) {
    throw new RuntimeException('Receiving created duplicate warehouse receiving locations.');
}
echo "Warehouse receipts share one managed receiving location.\n";
$freshWarehouse = $inventory->create('warehouses', ['name' => 'First receipt race '.$key]);
$jobs = [];
foreach (['A', 'B'] as $suffix) {
    $po = $inventory->create('purchase-orders', ['warehouse_id' => $freshWarehouse->id, 'supplier_id' => $vendor->id, 'vendor_number' => 'FIRST-'.$key.'-'.$suffix, 'items' => [['product_id' => $product->id, 'quantity' => 5]]]);
    $jobs[] = [$po->id, App\Inventory\PurchaseOrderEditing::token($po), Symfony\Component\Uid\Uuid::v4()->toRfc4122()];
}
$results = race($jobs, $backend);
$locations = (int) $connection->fetchOne('SELECT COUNT(*) FROM inv_location WHERE warehouse_id = ?', [$freshWarehouse->id]);
if (1 !== $locations || 2 !== count(array_filter($results, static fn ($result) => str_starts_with($result, 'POSTED:'))) || $results[0] === $results[1]) {
    throw new RuntimeException(json_encode([$results, $locations]));
}
echo "Simultaneous first receipts on different POs share one warehouse location.\n";
