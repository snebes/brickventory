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
    [$mode, $id, $token, $requestId, $quantity] = array_slice($argv, 2);
    echo "READY\n";
    fflush(STDOUT);
    fgets(STDIN);
    try {
        $data = ['edit_token' => $token, 'request_id' => $requestId, 'items' => [['id' => 1, 'quantity_to_receive' => (int) $quantity]], 'confirm_over_receipt' => false];
        $receipt = 'create' === $mode ? $inventory->createItemReceipt((int) $id, $data) : $container->get(App\Inventory\ItemReceiptEditing::class)->edit((int) $id, $data);
        echo 'SAVED:'.$receipt->id."\n";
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
$vendor = $inventory->create('suppliers', ['name' => 'Receipt edit race '.$key]);
$warehouse = $inventory->create('warehouses', ['name' => 'Receipt edit race '.$key]);
foreach (['same', 'different', 'create'] as $scenario) {
    $product = $inventory->create('products', ['name' => 'Receipt edit race', 'sku' => 'RECEIPT-EDIT-'.$key.'-'.$scenario]);
    $po = $inventory->create('purchase-orders', ['warehouse_id' => $warehouse->id, 'supplier_id' => $vendor->id, 'vendor_number' => $key.'-'.$scenario, 'items' => [['product_id' => $product->id, 'quantity' => 8]]]);
    $receipt = $inventory->createItemReceipt($po->id, ['edit_token' => App\Inventory\PurchaseOrderEditing::token($po), 'request_id' => Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'items' => [['id' => 1, 'quantity_to_receive' => 5]]]);
    $token = App\Inventory\ItemReceiptEditing::token($receipt);
    $requestId = Symfony\Component\Uid\Uuid::v4()->toRfc4122();
    $job = ['edit', $receipt->id, $token, $requestId, 3];
    $other = match ($scenario) {
        'same' => $job,
        'different' => ['edit', $receipt->id, $token, Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 2],
        'create' => ['create', $po->id, App\Inventory\PurchaseOrderEditing::token($po), Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 3],
    };
    $result = race([$job, $other], $backend);
    $items = $connection->fetchAllAssociative('SELECT received_quantity FROM inv_purchase_order_line WHERE purchase_order_id = ? AND removed_at IS NULL ORDER BY position', [$po->id]);
    $received = $items[0]['received_quantity'];
    $stock = (int) $connection->fetchOne('SELECT SUM(quantity) FROM inv_balance WHERE product_id = ?', [$product->id]);
    $receiptCount = (int) $connection->fetchOne('SELECT COUNT(*) FROM inv_item_receipt WHERE purchase_order_id = ?', [$po->id]);
    $revision = (int) $connection->fetchOne('SELECT version FROM inv_item_receipt WHERE id = ?', [$receipt->id]);
    $valid = $stock === $received && match ($scenario) {
        'same' => $result[0] === $result[1] && str_starts_with($result[0], 'SAVED:') && 3 === $received && 1 === $revision && 1 === $receiptCount,
        'different' => 'CONFLICT' === $result[0] && str_starts_with($result[1], 'SAVED:') && in_array($received, [2, 3], true) && 1 === $revision && 1 === $receiptCount,
        'create' => 'CONFLICT' === $result[0] && str_starts_with($result[1], 'SAVED:') && ((3 === $received && 1 === $revision && 1 === $receiptCount) || (8 === $received && 0 === $revision && 2 === $receiptCount)),
    };
    if (!$valid) {
        throw new RuntimeException(json_encode([$scenario, $result, $received, $stock, $revision, $receiptCount]));
    }
    echo json_encode(compact('scenario', 'result', 'received', 'stock', 'revision', 'receiptCount'))."\n";
}
echo "Concurrent corrections and new receipts preserve stock and PO quantities.\n";
