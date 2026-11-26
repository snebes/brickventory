<?php

// Opt-in integration check; uses only a dedicated migrated database ending in _test.
$backend = dirname(__DIR__, 2);
require $backend.'/vendor/autoload.php';
$url = getenv('INVENTORY_MYSQL_TEST_URL') ?: throw new RuntimeException('Set INVENTORY_MYSQL_TEST_URL to a dedicated migrated database (Symfony appends _test).');
$_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = $url;
putenv('DATABASE_URL='.$url);
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'test';
putenv('APP_ENV=test');
$_ENV['INVENTORY_API_TOKEN'] = $_SERVER['INVENTORY_API_TOKEN'] = 'dashboard-memory-test-token';
putenv('INVENTORY_API_TOKEN=dashboard-memory-test-token');
(new Symfony\Component\Dotenv\Dotenv())->bootEnv($backend.'/.env');
$kernel = new App\Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$connection = $container->get('doctrine')->getConnection();
if (!str_ends_with($connection->getDatabase(), '_test')) {
    throw new RuntimeException('Only dedicated test databases are permitted.');
}
$minimum = (int) ($argv[1] ?? 100000);
$expected = (int) $connection->fetchOne('SELECT COUNT(*) FROM inv_product');
if ($expected < $minimum) {
    throw new RuntimeException('Seed a large catalog in the dedicated test database first.');
}
$started = microtime(true);
$request = Symfony\Component\HttpFoundation\Request::create('/api/v1/dashboard', 'GET', server: ['HTTP_AUTHORIZATION' => 'Bearer dashboard-memory-test-token']);
$response = $kernel->handle($request);
if (200 !== $response->getStatusCode()) {
    throw new RuntimeException('Dashboard did not return HTTP 200.');
}
$dashboard = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
if ($expected !== $dashboard['stats']['totalProducts']) {
    throw new RuntimeException('Dashboard truncated the catalog total.');
}
$low = (int) $connection->fetchOne('SELECT COUNT(*) FROM inv_product p LEFT JOIN (SELECT product_id, SUM(quantity) AS quantity FROM inv_balance GROUP BY product_id) b ON b.product_id = p.id WHERE p.is_active = 1 AND COALESCE(b.quantity, 0) <= p.min_stock');
if ($low !== $dashboard['stats']['lowStockProducts']) {
    throw new RuntimeException('Dashboard truncated the low stock count.');
}
$value = $connection->fetchOne('SELECT COALESCE(SUM(CAST(p.price AS DECIMAL(30,4)) * COALESCE(b.quantity, 0)), 0) FROM inv_product p LEFT JOIN (SELECT product_id, SUM(quantity) AS quantity FROM inv_balance GROUP BY product_id) b ON b.product_id = p.id WHERE p.is_active = 1');
if (App\Inventory\DecimalAmount::value(Brick\Math\BigDecimal::of($value)) !== $dashboard['stats']['totalValue']) {
    throw new RuntimeException('Dashboard valuation changed.');
}
foreach (['recentProducts', 'lowStockProducts', 'reorderSuggestions', 'topProducts', 'recentOrders', 'recentPurchaseOrders'] as $widget) {
    if (count($dashboard[$widget]) > 5) {
        throw new RuntimeException('Unbounded dashboard widget: '.$widget);
    }
}
if (count($dashboard['backorderedInventory']['data']) > 20) {
    throw new RuntimeException('Unbounded backordered inventory widget.');
}
$kernel->terminate($request, $response);
echo json_encode(['status' => $response->getStatusCode(), 'products' => $expected, 'low_stock' => $low, 'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1), 'seconds' => round(microtime(true) - $started, 2)], JSON_THROW_ON_ERROR)."\n";
