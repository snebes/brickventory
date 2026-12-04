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

$fulfillments = $container->get(App\Inventory\ItemFulfillments::class);
if (($argv[1] ?? '') === 'worker') {
    [$mode,$id,$token,$requestId,$quantity,$status] = array_slice($argv, 2);
    echo "READY\n";
    fflush(STDOUT);
    fgets(STDIN);
    try {
        $data = ['edit_token' => $token, 'request_id' => $requestId, 'items' => [['id' => 1, 'quantity' => (int) $quantity]], 'status' => $status];
        $f = 'create' === $mode ? $fulfillments->create((int) $id, $data) : $fulfillments->update((int) $id, $data);
        echo 'SAVED:'.$f->id."\n";
    } catch (Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
        echo "CONFLICT\n";
    } catch (Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException) {
        echo "UNAVAILABLE\n";
    }exit;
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
$uuid = fn () => Symfony\Component\Uid\Uuid::v4()->toRfc4122();
$w = $inventory->create('warehouses', ['name' => 'Fulfillment race '.$key]);
$loc = $inventory->create('locations', ['name' => 'Race bin', 'code' => 'IF-'.$key, 'warehouse_id' => $w->id]);
$channel = $inventory->create('sales-channels', ['name' => 'Fulfillment race '.$key]);
foreach (['create_same', 'create_different', 'edit_same', 'edit_different', 'competing_pick', 'competing_ship'] as $scenario) {
    $p = $inventory->create('products', ['name' => 'Race stock', 'sku' => 'IF-RACE-'.$key.'-'.$scenario]);
    $inventory->create('stock-adjustments', ['product_id' => $p->id, 'location_id' => $loc->id, 'quantity' => 5]);
    $createOrder = fn () => $inventory->create('orders', ['sales_channel_id' => $channel->id, 'customer_name' => 'Race buyer', 'location_id' => $loc->id, 'items' => [['product_id' => $p->id, 'quantity' => 5]]]);
    $o = $createOrder();
    $request = $uuid();
    $job = ['create', $o->id, App\Inventory\SalesOrderWorkflow::token($o), $request, 3, 'shipped'];
    $other = $job;
    if (str_starts_with($scenario, 'edit')) {
        $f = $fulfillments->create($o->id, ['edit_token' => App\Inventory\SalesOrderWorkflow::token($o), 'request_id' => $uuid(), 'items' => [['id' => 1, 'quantity' => 3]], 'status' => 'shipped']);
        $job = ['edit', $f->id, App\Inventory\ItemFulfillments::token($f), $request, 2, 'shipped'];
        $other = $job;
    }
    if (str_ends_with($scenario, 'different')) {
        $other[3] = $uuid();
        $other[4] = 1;
    }
    if (str_starts_with($scenario, 'competing_')) {
        $o2 = $createOrder();
        $job[5] = 'competing_pick' === $scenario ? 'picked' : 'shipped';
        $other = ['create', $o2->id, App\Inventory\SalesOrderWorkflow::token($o2), $uuid(), 3, $job[5]];
    }
    $result = race([$job, $other], $backend);
    $stock = (int) $connection->fetchOne('SELECT quantity FROM inv_balance WHERE product_id=?', [$p->id]);
    $shipped = (int) $connection->fetchOne('SELECT COALESCE(SUM(shipped_quantity),0) FROM inv_sales_order_line WHERE product_id=?', [$p->id]);
    $picked = (int) $connection->fetchOne('SELECT COALESCE(SUM(picked_quantity),0) FROM inv_sales_order_line WHERE product_id=?', [$p->id]);
    if ($stock !== 5 - $shipped) {
        throw new RuntimeException('Stock/counters mismatch '.json_encode(compact('scenario', 'result', 'stock', 'shipped', 'picked')));
    }
    if (str_ends_with($scenario, 'same') && ($result[0] !== $result[1] || !str_starts_with($result[0], 'SAVED:'))) {
        throw new RuntimeException('Retry was not idempotent: '.json_encode($result));
    }
    if (str_ends_with($scenario, 'different') && 'CONFLICT' !== $result[0]) {
        throw new RuntimeException('Stale transaction succeeded: '.json_encode($result));
    }
    if (str_starts_with($scenario, 'competing_')) {
        $winningOrder = (int) $connection->fetchOne('SELECT sales_order_id FROM inv_item_fulfillment WHERE id=?', [substr($result[0], strlen('SAVED:'))]);
        if (3 !== $picked || 'UNAVAILABLE' !== $result[1] || $winningOrder !== $o->id) {
            throw new RuntimeException('Competing order used reserved stock: '.json_encode(compact('result', 'stock', 'picked', 'winningOrder')));
        }
    }
    echo json_encode(compact('scenario', 'result', 'stock', 'shipped', 'picked'))."\n";
    $connection->close();
}
echo "Concurrent fulfillment creation, correction retries and competing warehouse reservations pass.\n";
