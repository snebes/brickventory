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
    [$product, $vendor, $number] = array_slice($argv, 2);
    echo "READY\n";
    fflush(STDOUT);
    fgets(STDIN);
    try {
        $inventory->create('purchase-orders', ['supplier_id' => (int) $vendor, 'vendor_number' => $number, 'items' => [['product_id' => (int) $product, 'quantity' => 1]]]);
        echo "CREATED\n";
    } catch (Symfony\Component\HttpKernel\Exception\ConflictHttpException|Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
        echo "REJECTED\n";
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
$product = $inventory->create('products', ['name' => 'Vendor number race', 'sku' => 'VENDOR-RACE-'.$key]);
$vendor = $inventory->create('suppliers', ['name' => 'Vendor race '.$key]);
foreach ([['501', '501'], ['TRIM', ' TRIM '], ['Case-A', 'case-a']] as [$first, $second]) {
    $result = race([[$product->id, $vendor->id, $first], [$product->id, $vendor->id, $second]], $backend);
    $count = (int) $connection->fetchOne('SELECT COUNT(*) FROM inv_document WHERE supplier_id = ? AND vendor_number_key = ?', [$vendor->id, App\Inventory\PurchaseOrderVendorNumber::key($first)]);
    if (['CREATED', 'REJECTED'] !== $result || 1 !== $count) {
        throw new RuntimeException(json_encode([$result, $count]));
    }
    echo json_encode(['vendor_number_race' => $result, 'stored_orders' => $count])."\n";
}
