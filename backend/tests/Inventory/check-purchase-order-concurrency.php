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
    [$mode, $id, $location, $token] = array_slice($argv, 2);
    echo "READY\n";
    fflush(STDOUT);
    fgets(STDIN);
    try {
        if ('edit' === $mode) {
            $inventory->update('purchase-orders', (int) $id, ['edit_token' => $token, 'items' => [['id' => 1, 'quantity' => 8]]]);
            echo "EDITED\n";
        } else {
            $inventory->action('purchase-orders', (int) $id, 'receive', ['items' => [['id' => 1, 'quantity_to_receive' => 2, 'receiving_location_id' => (int) $location]]]);
            echo "RECEIVED\n";
        }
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
$product = $inventory->create('products', ['name' => 'PO race', 'sku' => 'PO-RACE-'.$key]);
$location = $inventory->create('locations', ['name' => 'PO race bin', 'code' => 'PO-RACE-'.$key]);
$vendor = $inventory->create('suppliers', ['name' => 'PO race '.$key]);
for ($i = 0; $i < 5; ++$i) {
    $po = $inventory->create('purchase-orders', ['supplier_id' => $vendor->id, 'vendor_number' => 'RACE-'.$key.'-'.$i, 'items' => [['product_id' => $product->id, 'quantity' => 5]]]);
    $token = App\Inventory\PurchaseOrderEditing::token($po);
    $result = race([['edit', $po->id, $location->id, $token], ['receive', $po->id, $location->id, $token]], $backend);
    $container->get('doctrine')->getManager()->clear();
    $saved = $inventory->get('purchase-orders', $po->id);
    if (!in_array($result, [['EDITED', 'RECEIVED'], ['CONFLICT', 'RECEIVED']], true)
        || 2 !== $saved->items[0]['received_quantity']
        || ('EDITED' === $result[0] ? 8 : 5) !== $saved->items[0]['quantity']
        || 1 !== count($saved->details['receipts'])
        || 'partially_received' !== $saved->status) {
        throw new RuntimeException(json_encode([$result, $saved->items, $saved->status]));
    }
    echo json_encode(['edit_vs_receive' => $result, 'received_quantity' => $saved->items[0]['received_quantity']])."\n";
}
