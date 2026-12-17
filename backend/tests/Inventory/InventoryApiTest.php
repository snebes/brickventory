<?php

declare(strict_types=1);

namespace App\Tests\Inventory;

use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class InventoryApiTest extends WebTestCase
{
    private $client;
    private ?int $fixtureChannel = null;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        putenv('DATABASE_URL=sqlite:///:memory:');
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///:memory:';
        putenv('INVENTORY_API_TOKEN=inventory-functional-test-token');
        $_ENV['INVENTORY_API_TOKEN'] = $_SERVER['INVENTORY_API_TOKEN'] = 'inventory-functional-test-token';
        putenv('INVENTORY_MAIL_FROM=inventory@example.com');
        $_ENV['INVENTORY_MAIL_FROM'] = $_SERVER['INVENTORY_MAIL_FROM'] = 'inventory@example.com';
        putenv('INVENTORY_CURRENCY=USD');
        $_ENV['INVENTORY_CURRENCY'] = $_SERVER['INVENTORY_CURRENCY'] = 'USD';
        $_ENV['INVENTORY_IMPORT_DIRECTORY'] = $_SERVER['INVENTORY_IMPORT_DIRECTORY'] = sys_get_temp_dir().'/brickventory-import-test-'.bin2hex(random_bytes(6));
        putenv('INVENTORY_IMPORT_DIRECTORY='.$_ENV['INVENTORY_IMPORT_DIRECTORY']);
        $this->client = self::createClient([], ['HTTP_AUTHORIZATION' => 'Bearer inventory-functional-test-token']);
        $this->client->disableReboot();
        $em = self::getContainer()->get('doctrine')->getManager();
        $metadata = array_values(array_filter($em->getMetadataFactory()->getAllMetadata(), fn ($m) => str_starts_with($m->name, 'App\\Entity\\Inventory\\')));
        $em->getConfiguration()->setUseSchemaEditorApi(true);
        (new SchemaTool($em))->createSchema($metadata);
        $em->getConnection()->executeStatement('CREATE VIEW inv_product_warehouse_inventory AS '.\App\Inventory\InventoryBuckets::selectSql(true));
    }

    protected function tearDown(): void
    {
        $directory = $_ENV['INVENTORY_IMPORT_DIRECTORY'] ?? '';
        if (str_starts_with($directory, sys_get_temp_dir().'/brickventory-import-test-')) {
            foreach (glob($directory.'/*.csv') ?: [] as $path) {
                unlink($path);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
        parent::tearDown();
    }

    private function queueImport(string $csv): array
    {
        $file = tempnam(sys_get_temp_dir(), 'import-upload-');
        file_put_contents($file, $csv);
        $upload = new \Symfony\Component\HttpFoundation\File\UploadedFile($file, 'products.csv', 'text/csv', null, true);
        $this->client->request('POST', '/api/v1/product-imports', [], ['file' => $upload]);
        self::assertResponseStatusCodeSame(202, $this->client->getResponse()->getContent());

        return json_decode($this->client->getResponse()->getContent(), true)['data'];
    }

    public function testGeneratedSchemaEnforcesInventoryOwnership(): void
    {
        $connection = self::getContainer()->get('doctrine')->getConnection();
        $keys = [];
        foreach (['inv_item_receipt_line', 'inv_item_fulfillment_line', 'inv_movement'] as $table) {
            $constraints = [];
            foreach ($connection->fetchAllAssociative("PRAGMA foreign_key_list($table)") as $column) {
                $constraints[$column['id']][$column['seq']] = $column;
            }
            foreach ($constraints as $key) {
                if (2 === count($key)) {
                    self::assertSame('RESTRICT', $key[0]['on_delete']);
                    $keys[] = sprintf('%s(%s) -> %s(%s)', $table, implode(',', array_column($key, 'from')), $key[0]['table'], implode(',', array_column($key, 'to')));
                }
            }
        }

        self::assertEqualsCanonicalizing([
            'inv_item_receipt_line(receipt_id,purchase_order_id) -> inv_item_receipt(id,purchase_order_id)',
            'inv_item_receipt_line(purchase_order_line_id,purchase_order_id) -> inv_purchase_order_line(id,purchase_order_id)',
            'inv_item_fulfillment_line(fulfillment_id,sales_order_id) -> inv_item_fulfillment(id,sales_order_id)',
            'inv_item_fulfillment_line(sales_order_line_id,sales_order_id) -> inv_sales_order_line(id,sales_order_id)',
            'inv_movement(item_receipt_line_id,item_receipt_id) -> inv_item_receipt_line(id,receipt_id)',
            'inv_movement(item_fulfillment_line_id,sales_order_line_id) -> inv_item_fulfillment_line(id,sales_order_line_id)',
        ], $keys);
    }

    public function testVariationsAreRemovedAndLegacyProductsRemainUsable(): void
    {
        [$p, $a] = $this->fixtures();
        $em = self::getContainer()->get('doctrine')->getManager();
        $parent = $em->find(\App\Entity\Inventory\Product::class, $p);
        $child = new \App\Entity\Inventory\Product();
        $child->parent = $parent;
        $child->name = 'Legacy red brick';
        $child->sku = 'LEGACY-RED';
        $child->price = '2.00';
        $child->cost = '0.50';
        $child->details = ['attributes' => ['color' => 'red']];
        $em->persist($child);
        $em->flush();
        $id = $child->id;
        $this->call('GET', 'variants', [], 404);
        $this->call('POST', 'variants', ['name' => 'Removed'], 404);
        $this->call('GET', "products/$p/variants", [], 404);
        $this->call('POST', 'products', ['name' => 'Invalid', 'sku' => 'INVALID', 'options' => []], 422);
        $this->call('PATCH', "products/$id", ['attributes' => []], 422);
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'product_variant_id' => $id, 'location_id' => $a, 'quantity' => 1], 422);
        $this->call('POST', 'orders', ['customer_name' => 'Buyer', 'location_id' => $a, 'items' => [['product_id' => $p, 'product_variant_id' => $id, 'quantity' => 1]]], 422);
        $this->call('POST', 'stock-adjustments', ['product_id' => $id, 'location_id' => $a, 'quantity' => 5], 201);
        self::assertSame(2, $this->call('GET', 'products')['meta']['total']);
        $view = $this->call('GET', "products/$id")['data'];
        self::assertArrayNotHasKey('parent_id', $view);
        self::assertArrayNotHasKey('attributes', $view['details']);
        self::assertSame(5, $view['stock']);
        self::assertSame(0, $this->call('GET', "products/$p")['data']['stock']);
        $po = $this->call('POST', 'vendors', ['name' => 'Vendor'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $po, 'items' => [['product_id' => $p, 'quantity' => 3]]], 201)['data']['id'];
        $doc = $em->find(\App\Entity\Inventory\Document::class, $po);
        $doc->items[0]['product_variant_id'] = $id;
        $em->flush();
        $view = $this->call('GET', "purchase-orders/$po")['data'];
        self::assertSame($id, $view['items'][0]['product_id']);
        self::assertArrayNotHasKey('product_variant_id', $view['items'][0]);
        $this->call('POST', "purchase-orders/$po/receive", ['items' => [['id' => 1, 'quantity_to_receive' => 1, 'receiving_location_id' => $a]]]);
        $view = $this->call('GET', "purchase-orders/$po")['data'];
        $view = $this->call('PATCH', "purchase-orders/$po", ['edit_token' => $view['edit_token'], 'items' => [['id' => 1, 'product_id' => $id, 'quantity' => 4, 'unit_cost' => '0.00']]])['data'];
        self::assertSame(1, $view['items'][0]['received_quantity']);
        self::assertSame($id, $view['items'][0]['product_id']);
        self::assertSame(6, $this->call('GET', "products/$id")['data']['stock']);
    }

    public function testVariationRetirementMigrationPreservesInheritedSettingsAndStock(): void
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261118195439.php';
        [$p, $a] = $this->fixtures();
        $em = self::getContainer()->get('doctrine')->getManager();
        $child = new \App\Entity\Inventory\Product();
        $child->parent = $em->find(\App\Entity\Inventory\Product::class, $p);
        $child->parent->details['tracking'] = 'batch';
        $child->name = 'Retired variant';
        $child->sku = 'RETIRED';
        $child->price = '1.00';
        $child->cost = '0.50';
        $child->details = ['attributes' => ['size' => 'small']];
        $em->persist($child);
        $em->flush();
        $id = $child->id;
        $this->call('POST', 'stock-adjustments', ['product_id' => $id, 'location_id' => $a, 'quantity' => 3], 201);
        $db = $em->getConnection();
        $before = $db->fetchAllAssociative('SELECT * FROM inv_movement');
        $db->executeStatement('ALTER TABLE inv_product ADD category_id INTEGER DEFAULT NULL');
        $db->update('inv_product', ['category_id' => 1], ['id' => $p]);
        $migration = new \DoctrineMigrations\Version20261118195439($db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $q) {
            $db->executeStatement($q->getStatement(), $q->getParameters(), $q->getTypes());
        }
        $em->clear();
        $view = $this->call('GET', "products/$id")['data'];
        self::assertArrayNotHasKey('tracking', $view['details']);
        self::assertSame(3, $view['stock']);
        self::assertSame($before, $db->fetchAllAssociative('SELECT * FROM inv_movement'));
        self::assertNull($db->fetchOne('SELECT parent_id FROM inv_product WHERE id = ?', [$id]));
        self::assertSame(1, (int) $db->fetchOne('SELECT category_id FROM inv_product WHERE id = ?', [$id]));
        self::assertArrayNotHasKey('_legacy_variation', $view['details']);
        self::assertArrayNotHasKey('attributes', $view['details']);
        $details = json_decode($db->fetchOne('SELECT details FROM inv_product WHERE id = ?', [$id]), true);
        self::assertSame('batch', $details['tracking']);
        self::assertSame($p, $details['_legacy_variation']['parent_id']);
        self::assertSame(['size' => 'small'], $details['_legacy_variation']['attributes']);
        $consumed = $this->call('POST', 'orders', ['customer_name' => 'Buyer', 'location_id' => $a, 'items' => [['product_id' => $id, 'quantity' => 1]]], 201)['data']['id'];
        $this->fulfillOrder($consumed);
        self::assertSame(2, $this->call('GET', "products/$id")['data']['stock']);
    }

    public function testPickABrickImagesOnlyFillMissingValuesAndRejectInvalidResponses(): void
    {
        [$id] = $this->fixtures();
        $db = self::getContainer()->get('doctrine')->getConnection();
        $db->update('inv_product', ['element_ids' => '["123","456","789"]'], ['id' => $id]);
        foreach (['123', '456', '789'] as $element) {
            $db->insert('inv_pick_a_brick_price', [
                'element_id' => $element, 'usd_cents' => 10, 'availability' => 'AVAILABLE', 'fetched_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
        $db->update('inv_pick_a_brick_price', ['image_url' => 'https://www.lego.com/cdn/missing.jpg'], ['element_id' => '456']);
        $db->insert('inv_pick_a_brick_image', ['element_id' => '123', 'image_data_uri' => 'data:image/png;base64,existing']);
        $db->insert('inv_pick_a_brick_image', ['element_id' => '456', 'image_data_uri' => '']);
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
        $http = new \Symfony\Component\HttpClient\MockHttpClient([
            new \Symfony\Component\HttpClient\Response\MockResponse('', ['http_code' => 404]),
            new \Symfony\Component\HttpClient\Response\MockResponse('<html>Unavailable</html>'),
            new \Symfony\Component\HttpClient\Response\MockResponse(base64_decode($png)),
            new \Symfony\Component\HttpClient\Response\MockResponse(base64_decode($png)),
        ]);
        $images = new \App\Inventory\PickABrickImages($db, $http);
        self::assertSame([456 => true, 789 => false], iterator_to_array($images->downloadMissing()));
        self::assertSame([789 => true], iterator_to_array($images->downloadMissing()));
        self::assertSame([], iterator_to_array($images->downloadMissing()));
        self::assertSame(4, $http->getRequestsCount());
        $parts = $this->call('GET', "products/$id")['data']['pick_a_brick_prices'];
        self::assertSame('data:image/png;base64,existing', $parts[0]['image_data_uri']);
        self::assertSame('data:image/png;base64,'.$png, $parts[1]['image_data_uri']);
    }

    public function testPickABrickPricesAreMatchedByElementAndIncompleteRefreshKeepsLastCatalog(): void
    {
        [$id] = $this->fixtures();
        $db = self::getContainer()->get('doctrine')->getConnection();
        $db->update('inv_product', ['element_ids' => '["123","456"]', 'preferred_vendor_id' => '456'], ['id' => $id]);
        $results = [
            ['id' => '123', 'designId' => '7532', 'imageUrl' => null, 'price' => ['centAmount' => 9, 'currencyCode' => 'USD'], 'availability' => 'AVAILABLE'],
            ['id' => '456', 'designId' => '3001', 'imageUrl' => 'https://www.lego.com/cdn/456.jpg', 'price' => ['centAmount' => 125, 'currencyCode' => 'USD'], 'availability' => 'OUT_OF_STOCK'],
            ['id' => '789', 'designId' => '3002', 'imageUrl' => null, 'price' => ['centAmount' => 42, 'currencyCode' => 'USD'], 'availability' => 'AVAILABLE'],
        ];
        $metadata = [
            'name' => 'BRICK 1X1', 'colorHex' => '#ccb98d',
            'facets' => [
                'color' => ['key' => '5', 'name' => 'Brick Yellow'],
                'colorFamily' => ['name' => 'Yellow'],
                'category' => ['name' => 'Bricks'],
                'subcategory' => ['name' => 'Round'],
            ],
        ];
        $results[0] += $metadata;
        $results[1] += $metadata;
        $results[1]['facets']['colorFamily']['name'] = 'Brown';
        $response = static fn (int $total) => new \Symfony\Component\HttpClient\Response\JsonMockResponse([
            'data' => ['searchElements' => ['total' => $total, 'results' => $results]],
        ]);
        $catalog = new \App\Inventory\PickABrickCatalog($db, new \Symfony\Component\HttpClient\MockHttpClient([$response(3), $response(4)]));
        $db->insert('inv_pick_a_brick_image', ['element_id' => '123', 'image_data_uri' => 'data:image/png;base64,existing']);
        self::assertSame(3, $catalog->refresh());
        try {
            $catalog->refresh();
            self::fail('Incomplete catalog was accepted.');
        } catch (\UnexpectedValueException) {
            self::assertSame(3, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_pick_a_brick_price'));
        }
        $prices = $this->call('GET', "products/$id")['data']['pick_a_brick_prices'];
        self::assertSame(['123', '456'], array_column($prices, 'element_id'));
        self::assertSame('data:image/png;base64,existing', $prices[0]['image_data_uri']);
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_pick_a_brick_color'));
        self::assertSame(['5', '5'], array_column($prices, 'color_id'));
        self::assertSame('BRICK 1X1', $prices[0]['part_name']);
        self::assertSame('Brick Yellow', $prices[0]['color_name']);
        self::assertSame('#ccb98d', $prices[0]['color_hex']);
        self::assertSame(['Yellow', 'Brown'], array_column($prices, 'color_family'));
        self::assertSame('Bricks', $prices[0]['category']);
        self::assertSame('Round', $prices[0]['subcategory']);
        self::assertSame(['7532', '3001'], array_column($prices, 'design_id'));
        self::assertSame('https://www.lego.com/cdn/product-assets/element.img.lod5photo.192x192/123.jpg', $prices[0]['image_url']);
        self::assertSame('https://www.lego.com/cdn/456.jpg', $prices[1]['image_url']);
        self::assertSame([9, 125], array_column($prices, 'usd_cents'));
        self::assertSame(['AVAILABLE', 'OUT_OF_STOCK'], array_column($prices, 'availability'));
    }

    public function testImportedElementIdsWorkWithoutTheBrickLinkCatalog(): void
    {
        [$id] = $this->fixtures();
        $db = self::getContainer()->get('doctrine')->getConnection();
        $db->executeStatement('CREATE TABLE bricklink_color_codes (item_id TEXT, element_ids TEXT)');
        $single = $this->call('POST', 'products', ['sku' => 'SINGLE', 'name' => 'Single'], 201)['data']['id'];
        $db->insert('bricklink_color_codes', ['item_id' => 'SINGLE', 'element_ids' => '["6016172"]']);
        $db->insert('bricklink_color_codes', ['item_id' => 'PART-1', 'element_ids' => '["4109767","4109770"]']);
        $db->insert('bricklink_color_codes', ['item_id' => 'PART-1', 'element_ids' => '[4109770,"4221514"]']);
        $app = new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($app->find('app:inventory:import-element-ids'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $tester->execute([]);
        self::assertStringContainsString('updated 0', $tester->getDisplay());
        self::assertSame('6016172', $db->fetchOne('SELECT preferred_vendor_id FROM inv_product WHERE id = ?', [$single]));
        self::assertNull($db->fetchOne('SELECT preferred_vendor_id FROM inv_product WHERE id = ?', [$id]));
        $this->call('PATCH', "products/$single", ['preferred_vendor_id' => '00777']);
        $db->update('bricklink_color_codes', ['element_ids' => '[12345]'], ['item_id' => 'SINGLE']);
        $tester->execute([]);
        self::assertSame('00777', $db->fetchOne('SELECT preferred_vendor_id FROM inv_product WHERE id = ?', [$single]));
        self::assertNull($this->call('PATCH', "products/$single", ['preferred_vendor_id' => ''])['data']['preferred_vendor_id']);
        $db->executeStatement('DROP TABLE bricklink_color_codes');
        self::assertSame(['4109767', '4109770', '4221514'], json_decode($db->fetchOne('SELECT element_ids FROM inv_product WHERE id = ?', [$id]), true));

        foreach (['purchase-orders/items', 'orders/items'] as $path) {
            self::assertSame([$id], array_column($this->call('GET', $path.'?search=41097')['data'], 'id'));
            $rows = array_map(static fn ($item) => ['item' => $item, 'quantity' => '1', 'rate' => '1'], ['4109770', '4221514', '41097']);
            $result = $this->call('POST', $path.'/validate', ['rows' => $rows])['data'];
            self::assertSame($id, $result[0]['item']['id']);
            self::assertSame('PART-1', $result[1]['item']['sku']);
            self::assertArrayHasKey('item', $result[2]['errors']);
        }
    }

    public function testInventorySearchMatchesVendorSkusAndElementIds(): void
    {
        [$id] = $this->fixtures();
        $db = self::getContainer()->get('doctrine')->getConnection();
        $db->update('inv_product', ['element_ids' => '["4109767","4221514"]'], ['id' => $id]);
        foreach (['ALPHA', 'BETA'] as $name) {
            $vendor = $this->call('POST', 'vendors', ['name' => $name], 201)['data']['id'];
            $this->call('POST', "products/$id/suppliers", ['supplier_id' => $vendor, 'supplier_sku' => "CAT-$name"], 201);
        }

        foreach (['cat-bet', 'CAT-', '4221514', '41097', 'part-1'] as $search) {
            self::assertSame([$id], array_column($this->call('GET', "products?search=$search")['data'], 'id'), $search);
        }
        self::assertSame([], $this->call('GET', 'products?search=9999999')['data']);
    }

    public function testPurchaseOrderItemLookupSearchesVendorCatalogAndDefaultsRates(): void
    {
        [$p] = $this->fixtures();
        $vendor = $this->call('POST', 'vendors', ['name' => 'Vendor'], 201)['data']['id'];
        $other = $this->call('POST', 'vendors', ['name' => 'Other'], 201)['data']['id'];
        $this->call('POST', "products/$p/suppliers", ['supplier_id' => $vendor, 'supplier_sku' => 'VENDOR-RED', 'cost_price' => '0.75', 'currency' => 'USD'], 201);
        $this->call('POST', "products/$p/suppliers", ['supplier_id' => $other, 'supplier_sku' => 'OTHER-RED', 'cost_price' => '9.00', 'currency' => 'EUR'], 201);
        $base = "purchase-orders/items?supplier_id=$vendor&currency=USD";
        foreach (['part-1', 'bRiCk', 'vendor-red'] as $search) {
            $row = $this->call('GET', $base.'&search='.$search)['data'][0];
            self::assertSame($p, $row['id']);
            self::assertSame('VENDOR-RED', $row['supplier_sku']);
            self::assertSame('0.75', $row['default_rate']);
            self::assertSame('vendor', $row['rate_source']);
        }
        self::assertSame([], $this->call('GET', $base.'&search=other-red')['data']);
        self::assertSame([], $this->call('GET', 'purchase-orders/items?search=vendor-red')['data']);
        self::assertSame('0.00', $this->call('GET', "purchase-orders/items?supplier_id=$vendor&currency=EUR")['data'][0]['default_rate']);
        $literal = $this->call('POST', 'products', ['name' => 'Literal percent', 'sku' => '100%PART', 'cost' => '1.25'], 201)['data']['id'];
        self::assertSame([$literal], array_column($this->call('GET', 'purchase-orders/items?search=%25')['data'], 'id'));
        $inactive = $this->call('POST', 'products', ['name' => 'Inactive', 'sku' => 'INACTIVE', 'is_active' => false], 201)['data']['id'];
        self::assertSame(2, $this->call('GET', 'purchase-orders/items?per_page=1')['meta']['total']);
        self::assertCount(1, $this->call('GET', 'purchase-orders/items?page=2&per_page=1')['data']);
        $rows = $this->call('GET', "purchase-orders/items?ids=$p,$literal,$inactive&supplier_id=$vendor&currency=USD")['data'];
        self::assertCount(3, $rows);
        $rows = array_column($rows, null, 'id');
        self::assertSame('1.25', $rows[$literal]['default_rate']);
        self::assertSame('', $rows[$literal]['supplier_sku']);
        self::assertFalse($rows[$inactive]['is_active']);
        foreach (['page=0', 'per_page=101', 'supplier_id=-1', 'currency=bad', 'ids=1,invalid'] as $bad) {
            $this->call('GET', 'purchase-orders/items?'.$bad, [], 422);
        }
        $this->call('GET', 'purchase-orders/items?supplier_id=999999', [], 404);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->call('GET', 'purchase-orders/items', [], 401);
    }

    public function testPurchaseOrdersCanPreviewCreateEditAndReceiveMoreThanFiveHundredLines(): void
    {
        [$p, $location] = $this->fixtures();
        $vendor = $this->call('POST', 'vendors', ['name' => 'Large order vendor'], 201)['data']['id'];
        $warehouse = $this->call('POST', 'warehouses', ['name' => 'Large order warehouse'], 201)['data']['id'];
        $lines = array_fill(0, 1001, ['product_id' => $p, 'quantity' => 1, 'unit_cost' => '0.0001']);
        $preview = $this->call('POST', 'purchase-orders/preview', ['items' => $lines])['data'];
        self::assertCount(1001, $preview['line_amounts']);
        self::assertSame('0.1001', $preview['total']);
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $vendor, 'warehouse_id' => $warehouse, 'items' => $lines], 201)['data'];
        $id = $po['id'];
        self::assertCount(1001, $po['items']);
        self::getContainer()->get('doctrine')->getManager()->clear();
        $po = $this->call('GET', "purchase-orders/$id")['data'];
        $edits = array_map(static fn ($line) => ['id' => $line['id'], 'product_id' => $line['product_id'], 'quantity' => $line['quantity'], 'unit_cost' => $line['unit_price']], $po['items']);
        $edits[] = ['product_id' => $p, 'quantity' => 2, 'unit_cost' => '0.0001'];
        $po = $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $po['edit_token'], 'items' => $edits])['data'];
        self::assertCount(1002, $po['items']);
        self::assertSame(1002, $po['items'][1001]['id']);
        self::getContainer()->get('doctrine')->getManager()->clear();
        $draft = $this->call('GET', "purchase-orders/$id/receipt-draft")['data'];
        self::assertCount(1002, $draft['items']);
        $body = ['request_id' => '12345678-1234-4234-8234-123456789012', 'edit_token' => $draft['edit_token'], 'items' => array_map(static fn ($line) => ['id' => $line['id'], 'quantity_to_receive' => 1], $draft['items'])];
        $receipt = $this->call('POST', "purchase-orders/$id/item-receipts", $body, 201)['data'];
        self::assertCount(1002, $receipt['items']);
        self::assertSame(1002, $receipt['total_quantity']);
        self::assertSame(1002, $this->call('GET', "products/$p")['data']['stock']);
        $remaining = $this->call('GET', "purchase-orders/$id/receipt-draft")['data']['items'];
        self::assertCount(1, $remaining);
        self::assertSame(1002, $remaining[0]['id']);
        $closed = $this->call('POST', "purchase-orders/$id/close", ['items' => [['id' => 1002]]])['data'];
        self::assertSame('closed', $closed['status']);
        self::assertSame($receipt['id'], $this->call('POST', "purchase-orders/$id/item-receipts", $body, 201)['data']['id']);
        self::assertSame(1002, $this->call('GET', "products/$p")['data']['stock']);
        $this->call('POST', 'orders', ['customer_name' => 'Large sales order', 'location_id' => $location, 'items' => $lines], 201);
    }

    public function testLargePasteLookupBatchesPreserveExactAndAmbiguousVendorMatches(): void
    {
        $vendor = $this->call('POST', 'vendors', ['name' => 'Batch match vendor'], 201)['data']['id'];
        $db = self::getContainer()->get('doctrine')->getConnection();
        $rows = [];
        for ($start = 0; $start < 601; $start += 200) {
            $sql = $params = [];
            for ($index = $start; $index < min(601, $start + 200); ++$index) {
                $sku = 'BATCH-'.str_pad((string) $index, 4, '0', STR_PAD_LEFT);
                $sql[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?)';
                $params = [...$params, $sku, $sku, '', '2.00', '1.2345', 1, 0, '{}', date('Y-m-d H:i:s')];
                $rows[] = ['item' => $sku, 'quantity' => '1', 'rate' => '.00005'];
            }
            $db->executeStatement('INSERT INTO inv_product (sku, name, description, price, cost, is_active, min_stock, details, created_at) VALUES '.implode(',', $sql), $params);
        }
        $first = (int) $db->fetchOne('SELECT id FROM inv_product WHERE sku = ?', ['BATCH-0000']);
        $last = (int) $db->fetchOne('SELECT id FROM inv_product WHERE sku = ?', ['BATCH-0600']);
        $this->call('POST', "products/$first/suppliers", ['supplier_id' => $vendor, 'supplier_sku' => 'BATCH-0600', 'cost_price' => '0.1234', 'currency' => 'USD'], 201);
        $body = ['supplier_id' => $vendor, 'currency' => 'USD', 'rows' => $rows];
        $review = $this->call('POST', 'purchase-orders/items/validate', $body);
        self::assertCount(601, $review['data']);
        self::assertTrue($review['data'][0]['valid']);
        self::assertSame('0.0001', $review['data'][0]['rate']);
        self::assertFalse($review['data'][600]['valid']);
        self::assertStringContainsString('More than one', $review['data'][600]['errors']['item']);
        $body['rows'][600]['product_id'] = $last;
        $review = $this->call('POST', 'purchase-orders/items/validate', $body);
        self::assertTrue($review['valid']);
        self::assertSame($last, $review['data'][600]['item']['id']);
    }

    public function testPastedPurchaseOrderValidationIsExactCorrectableAndReadOnly(): void
    {
        [$p] = $this->fixtures();
        $v = $this->call('POST', 'vendors', ['name' => 'Vendor'], 201)['data']['id'];
        $other = $this->call('POST', 'vendors', ['name' => 'Other vendor'], 201)['data']['id'];
        $second = $this->call('POST', 'products', ['name' => 'Second', 'sku' => 'SECOND'], 201)['data']['id'];
        $this->call('POST', "products/$p/suppliers", ['supplier_id' => $v, 'supplier_sku' => 'VENDOR-RED', 'cost_price' => '9.00'], 201);
        $this->call('POST', "products/$second/suppliers", ['supplier_id' => $other, 'supplier_sku' => 'OTHER-SKU'], 201);
        $body = ['supplier_id' => $v, 'currency' => 'USD', 'rows' => [
            ['item' => 'part-1', 'quantity' => '003', 'rate' => '0.75'],
            ['item' => 'VENDOR-RED', 'quantity' => '2', 'rate' => '1'],
            ['item' => 'PART', 'quantity' => '0', 'rate' => 'bad'],
            ['item' => 'OTHER-SKU', 'quantity' => '1', 'rate' => '1.00'],
        ]];
        $result = $this->call('POST', 'purchase-orders/items/validate', $body);
        self::assertFalse($result['valid']);
        self::assertSame($p, $result['data'][0]['item']['id']);
        self::assertSame(3, $result['data'][0]['quantity']);
        self::assertSame('0.75', $result['data'][0]['rate']);
        self::assertSame('1.00', $result['data'][1]['rate']);
        self::assertTrue($result['data'][1]['valid']);
        self::assertSame(['item', 'quantity', 'rate'], array_keys($result['data'][2]['errors']));
        self::assertArrayHasKey('item', $result['data'][3]['errors']);
        $this->call('POST', "products/$second/suppliers", ['supplier_id' => $v, 'supplier_sku' => 'VENDOR-RED'], 201);
        $body['rows'] = [['item' => 'VENDOR-RED', 'quantity' => '2', 'rate' => '1.25']];
        self::assertStringContainsString('More than one', $this->call('POST', 'purchase-orders/items/validate', $body)['data'][0]['errors']['item']);
        $body['rows'][0]['product_id'] = $second;
        $result = $this->call('POST', 'purchase-orders/items/validate', $body);
        self::assertTrue($result['valid']);
        self::assertSame($second, $result['data'][0]['item']['id']);
        $body['rows'][0]['item'] = 'PART-1';
        self::assertFalse($this->call('POST', 'purchase-orders/items/validate', $body)['valid']);
        $body['rows'] = array_fill(0, 501, ['item' => 'PART-1', 'quantity' => '1', 'rate' => '1']);
        self::assertCount(501, $this->call('POST', 'purchase-orders/items/validate', $body)['data']);
        $this->call('POST', 'purchase-orders/items/validate', ['rows' => [['item' => 'PART-1', 'quantity' => '1', 'rate' => '1', 'unexpected' => true]]], 422);
        $this->call('POST', 'purchase-orders/items/validate', ['rows' => []], 422);
        $db = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_document'));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_movement'));
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->call('POST', 'purchase-orders/items/validate', ['rows' => []], 401);
    }

    public function testDecimalPrecisionIsSharedAcrossProductsPurchasingSalesPaymentsAndImports(): void
    {
        [$p, $location] = $this->fixtures();
        $product = $this->call('PATCH', "products/$p", ['price' => '1.2345678901', 'cost' => '.1234567890'])['data'];
        self::assertSame('1.2346', $product['price']);
        self::assertSame('0.1235', $product['cost']);
        $vendor = $this->call('POST', 'vendors', ['name' => 'Precision vendor'], 201)['data']['id'];
        $link = $this->call('POST', "products/$p/suppliers", ['supplier_id' => $vendor, 'cost_price' => '.8765432109', 'currency' => 'USD'], 201)['data'];
        self::assertSame('0.8765', $link['cost_price']);
        $review = $this->call('POST', 'purchase-orders/items/validate', ['rows' => [
            ['item' => 'PART-1', 'quantity' => '3', 'rate' => '.1234567890'],
            ['item' => 'PART-1', 'quantity' => '1', 'rate' => '1.2349999999'],
            ['item' => 'PART-1', 'quantity' => '1', 'rate' => '0.0000500000'],
            ['item' => 'PART-1', 'quantity' => '1', 'rate' => '9.9999999999'],
            ['item' => 'PART-1', 'quantity' => '1', 'rate' => '0.12345678901'],
            ['item' => 'PART-1', 'quantity' => '1', 'rate' => '9999999999.9999999999'],
        ]]);
        self::assertSame(['0.1235', '1.235', '0.0001', '10.00', null, null], array_column($review['data'], 'rate'));
        self::assertFalse($review['data'][4]['valid']);
        self::assertFalse($review['data'][5]['valid']);
        $warehouse = $this->call('POST', 'warehouses', ['name' => 'Precision warehouse'], 201)['data']['id'];
        $items = [['product_id' => $p, 'quantity' => 3, 'unit_cost' => $review['data'][0]['rate']]];
        $preview = $this->call('POST', 'purchase-orders/preview', ['items' => $items, 'tax' => '.0055555555', 'shipping' => '.00006'])['data'];
        self::assertSame('0.3705', $preview['line_amounts'][0]);
        self::assertSame('0.3762', $preview['total']);
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $vendor, 'warehouse_id' => $warehouse, 'items' => $items, 'tax' => '.0055555555', 'shipping' => '.00006'], 201)['data'];
        self::assertSame('0.0056', $po['details']['tax']);
        self::assertSame('0.0001', $po['details']['shipping']);
        $id = $po['id'];
        $receipt = $this->call('POST', "purchase-orders/$id/item-receipts", ['request_id' => '99999999-9999-4999-8999-999999999999', 'edit_token' => $po['edit_token'], 'items' => [['id' => 1, 'quantity_to_receive' => 1]]], 201)['data'];
        self::assertSame('0.1235', $receipt['items'][0]['unit_cost']);
        $current = $this->call('GET', "purchase-orders/$id")['data'];
        $edited = $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $current['edit_token'], 'items' => [['id' => 1, 'product_id' => $p, 'quantity' => 3, 'unit_cost' => '0.1235']]])['data'];
        self::assertSame('0.1235', $edited['items'][0]['unit_price']);
        self::assertSame('0.3762', $edited['total']);
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $location, 'quantity' => 5], 201);
        $order = $this->call('POST', 'orders', ['customer_name' => 'Precision buyer', 'location_id' => $location, 'items' => [['product_id' => $p, 'quantity' => 3, 'unit_price' => '.1234567890']], 'discount_value' => '.0005', 'tax' => '.00005', 'shipping' => '.00005'], 201)['data'];
        self::assertSame('0.3702', $order['total']);
        $id = $order['id'];
        self::assertSame('0.0005', $order['details']['discount_value']);
        $this->call('POST', "orders/$id/pay", ['amount' => '.1000001234']);
        $payment = $this->call('POST', "orders/$id/refund", ['amount' => '.00005'])['data'];
        self::assertSame('0.0999', $payment['amount_paid']);
        self::assertSame('0.2703', $payment['balance_due']);
        $import = $this->call('POST', 'products/import', ['rows' => [['sku' => 'PRECISION-IMPORT', 'name' => 'Precise import', 'price' => '.00005', 'cost' => '.9876543210']]])['data'][0];
        self::assertSame('0.0001', $import['price']);
        self::assertSame('0.9877', $import['cost']);
        $job = $this->queueImport("sku,name,price,cost\nPRECISION-BG,Background precision,.0000500000,.1234567890\n");
        self::getContainer()->get(\App\MessageHandler\ProcessProductImportHandler::class)(new \App\Message\ProcessProductImport($job['id']));
        self::assertSame('completed', $this->call('GET', 'product-imports/'.$job['id'])['data']['status']);
        $background = $this->call('GET', 'products?search=PRECISION-BG')['data'][0];
        self::assertSame('0.0001', $background['price']);
        self::assertSame('0.1235', $background['cost']);

        $this->call('PATCH', "products/$p", ['price' => '0.12345678901'], 422);
    }

    public function testLeadingDecimalPurchaseOrderRatesNormalizeBeforeCalculatingAndSaving(): void
    {
        [$p] = $this->fixtures();
        $v = $this->call('POST', 'vendors', ['name' => 'Vendor'], 201)['data']['id'];
        $items = [['product_id' => $p, 'quantity' => 3, 'unit_cost' => '.07']];
        self::assertSame('0.21', $this->call('POST', 'purchase-orders/preview', ['items' => $items])['data']['total']);
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $v, 'items' => $items], 201)['data'];
        self::assertSame('0.07', $po['items'][0]['unit_price']);
        self::assertSame('0.21', $po['total']);
        $result = $this->call('POST', 'purchase-orders/items/validate', ['rows' => [['item' => 'PART-1', 'quantity' => '2', 'rate' => '.07']]]);
        self::assertTrue($result['valid']);
        self::assertSame('0.07', $result['data'][0]['rate']);
        foreach (['.', '.00000000001', '-.07'] as $rate) {
            $this->call('POST', 'purchase-orders/preview', ['items' => [['product_id' => $p, 'quantity' => 1, 'unit_cost' => $rate]]], 422);
        }
    }

    public function testWarehousesHaveNoContactOrAddressFieldsAndPreserveLegacyData(): void
    {
        $warehouse = $this->call('POST', 'warehouses', ['name' => 'Main'], 201)['data'];
        $id = $warehouse['id'];
        $em = self::getContainer()->get('doctrine')->getManager();
        $record = $em->find(\App\Entity\Inventory\Warehouse::class, $id);
        $record->details = ['address' => 'Legacy address', 'phone' => '123', 'email' => 'old@example.com', 'notes' => 'Legacy notes', 'is_default' => true];
        $em->flush();
        foreach (['address', 'city', 'state', 'zip_code', 'country', 'phone', 'email', 'notes'] as $field) {
            $this->call('PATCH', "warehouses/$id", [$field => 'Unused'], 422);
        }
        $renamed = $this->call('PATCH', "warehouses/$id", ['name' => 'Renamed'])['data'];
        self::assertSame('Renamed', $renamed['name']);
        self::assertSame(['is_default' => true], $renamed['details']);
        self::assertSame('Legacy address', json_decode(self::getContainer()->get('doctrine')->getConnection()->fetchOne('SELECT details FROM inv_warehouse WHERE id = ?', [$id]), true)['address']);
        self::assertSame('Legacy notes', $record->details['notes']);
    }

    public function testVendorNumbersAreRequiredAndUniquePerVendor(): void
    {
        [$p] = $this->fixtures();
        $a = $this->call('POST', 'vendors', ['name' => 'Vendor A'], 201)['data']['id'];
        $b = $this->call('POST', 'vendors', ['name' => 'Vendor B'], 201)['data']['id'];
        $body = ['supplier_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 2]]];
        $this->call('POST', 'purchase-orders', $body, 422);
        $this->call('POST', 'purchase-orders', $body + ['vendor_number' => '   '], 422);
        $first = $this->call('POST', 'purchase-orders', $body + ['vendor_number' => ' 501 '], 201)['data'];
        self::assertSame('501', $first['vendor_number']);
        self::assertArrayNotHasKey('vendor_number_key', $first);
        $this->call('POST', 'purchase-orders', $body + ['vendor_number' => '501'], 409);
        $other = $this->call('POST', 'purchase-orders', array_replace($body, ['supplier_id' => $b, 'vendor_number' => '501']), 201)['data'];
        self::assertSame('501', $other['vendor_number']);
        $second = $this->call('POST', 'purchase-orders', $body + ['vendor_number' => '502'], 201)['data'];
        $id = $second['id'];
        $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $second['edit_token'], 'vendor_number' => '501'], 409);
        $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $second['edit_token'], 'vendor_number' => ''], 422);
        $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $second['edit_token'], 'supplier_id' => $b, 'vendor_number' => '501'], 409);
        $second = $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $second['edit_token'], 'vendor_number' => 'Order-ABC'])['data'];
        $this->call('POST', 'purchase-orders', $body + ['vendor_number' => 'order-abc'], 409);
        $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $second['edit_token'], 'vendor_number' => 'Order-ABC']);
        $this->call('POST', "purchase-orders/{$first['id']}/close");
        $this->call('POST', 'purchase-orders', $body + ['vendor_number' => '501'], 409);
        self::assertSame(2, $this->call('GET', 'purchase-orders?search=501')['meta']['total']);
        self::assertSame('Order-ABC', $this->call('GET', "purchase-orders/$id")['data']['vendor_number']);
        // The database index also prevents collisions outside the service's friendly pre-check.
        $db = self::getContainer()->get('doctrine')->getConnection();
        try {
            $db->executeStatement('UPDATE inv_document SET vendor_number_key = ? WHERE id = ?', [\App\Inventory\PurchaseOrderVendorNumber::key('501'), $id]);
            self::fail('Expected the vendor-specific unique index to reject the collision.');
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            self::assertTrue(true);
        }
    }

    public function testReplenishmentRequiresVendorNumbersBeforeCreatingAnyOrders(): void
    {
        [$p] = $this->fixtures();
        $v = $this->call('POST', 'vendors', ['name' => 'Vendor'], 201)['data']['id'];
        $this->call('POST', "products/$p/suppliers", ['supplier_id' => $v, 'currency' => 'USD'], 201);
        $body = ['request_id' => '00000000-0000-4000-8000-000000000077', 'product_ids' => [$p]];
        $this->call('POST', 'replenishment/drafts', $body, 422);
        self::assertSame(0, (int) self::getContainer()->get('doctrine')->getConnection()->fetchOne('SELECT COUNT(*) FROM inv_document'));
        $body['vendor_numbers'] = [$v.':USD' => 'Vendor-ref-101'];
        $orders = $this->call('POST', 'replenishment/drafts', $body, 201)['data']['purchase_orders'];
        self::assertSame('Vendor-ref-101', $orders[0]['vendor_number']);
        self::assertSame($orders[0]['id'], $this->call('POST', 'replenishment/drafts', $body, 201)['data']['purchase_orders'][0]['id']);
        $body['vendor_numbers'][$v.':USD'] = 'Changed';
        $this->call('POST', 'replenishment/drafts', $body, 409);
    }

    public function testBackgroundImportQueuesThenCheckpointsAndIgnoresDuplicateDelivery(): void
    {
        $csv = "sku,name,price\n";
        for ($i = 0; $i < 1001; ++$i) {
            $csv .= "ASYNC-$i,Product $i,1.25\n";
        }
        $job = $this->queueImport($csv);
        $id = $job['id'];
        self::assertSame('queued', $job['status']);
        self::assertSame(0, self::getContainer()->get('doctrine')->getManager()->getRepository(\App\Entity\Inventory\Product::class)->count([]));
        $transport = self::getContainer()->get('messenger.transport.inventory_imports');
        $handler = self::getContainer()->get(\App\MessageHandler\ProcessProductImportHandler::class);
        $first = $transport->getSent()[0]->getMessage();
        self::assertInstanceOf(\App\Message\ProcessProductImport::class, $first);
        $handler($first);
        self::assertSame(500, self::getContainer()->get(\App\Inventory\ProductImports::class)->get($id)->processed);
        $handler($first);
        self::assertSame(500, self::getContainer()->get(\App\Inventory\ProductImports::class)->get($id)->processed);
        $handler($transport->getSent()[1]->getMessage());
        $handler($transport->getSent()[2]->getMessage());
        $result = $this->call('GET', "product-imports/$id")['data'];
        self::assertSame('completed', $result['status']);
        self::assertSame(1001, $result['processed']);
        self::assertSame(100, $result['progress']);
        self::assertSame(1001, $this->call('GET', 'products')['meta']['total']);
    }

    public function testBackgroundImportRollsBackBadBatchAndReportsTheRow(): void
    {
        $csv = "sku,name,price\n";
        for ($i = 0; $i < 501; ++$i) {
            $csv .= "GOOD-$i,Product $i,1.25\n";
        }
        $csv .= "BAD,Invalid,broken\n";
        $id = $this->queueImport($csv)['id'];
        $transport = self::getContainer()->get('messenger.transport.inventory_imports');
        $handler = self::getContainer()->get(\App\MessageHandler\ProcessProductImportHandler::class);
        $handler($transport->getSent()[0]->getMessage());
        $handler($transport->getSent()[1]->getMessage());
        $result = $this->call('GET', "product-imports/$id")['data'];
        self::assertSame('failed', $result['status']);
        self::assertSame(500, $result['processed']);
        self::assertSame(503, $result['error']['row']);
        self::assertSame(500, $this->call('GET', 'products')['meta']['total']);
        $this->client->request('GET', "/api/v1/product-imports/$id/errors");
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('503', $this->client->getResponse()->getContent());
    }

    public function testBackgroundImportCancellationAndResume(): void
    {
        $id = $this->queueImport("sku,name\nRESUME,Resumed product\n")['id'];
        $first = self::getContainer()->get('messenger.transport.inventory_imports')->getSent()[0]->getMessage();
        $this->call('POST', "product-imports/$id/cancel");
        self::getContainer()->get(\App\MessageHandler\ProcessProductImportHandler::class)($first);
        self::assertSame(0, $this->call('GET', 'products')['meta']['total']);
        $this->call('POST', "product-imports/$id/resume");
        self::getContainer()->get(\App\MessageHandler\ProcessProductImportHandler::class)($first);
        self::assertSame('completed', $this->call('GET', "product-imports/$id")['data']['status']);
        $this->call('POST', "product-imports/$id/resume", [], 422);
    }

    public function testBackgroundImportRejectsMalformedHeadersAndMarksTransportFailures(): void
    {
        $id = $this->queueImport("sku,sku\nA,B\n")['id'];
        $first = self::getContainer()->get('messenger.transport.inventory_imports')->getSent()[0]->getMessage();
        self::getContainer()->get(\App\MessageHandler\ProcessProductImportHandler::class)($first);
        self::assertSame('failed', $this->call('GET', "product-imports/$id")['data']['status']);
        $job = $this->queueImport("sku,name\nRETRY,Retry product\n");
        $imports = self::getContainer()->get(\App\Inventory\ProductImports::class);
        $message = new \App\Message\ProcessProductImport($job['id']);
        $imports->transportFailure($message, true);
        self::assertSame('retrying', $this->call('GET', "product-imports/{$job['id']}")['data']['status']);
        $imports->transportFailure($message, false);
        self::assertSame('failed', $this->call('GET', "product-imports/{$job['id']}")['data']['status']);
    }

    public function testPruningRemovesOnlyOldTerminalImports(): void
    {
        $done = $this->queueImport("sku,name\nPRUNE,Pruned product\n")['id'];
        $message = self::getContainer()->get('messenger.transport.inventory_imports')->getSent()[0]->getMessage();
        self::getContainer()->get(\App\MessageHandler\ProcessProductImportHandler::class)($message);
        $active = $this->queueImport("sku,name\nACTIVE,Active product\n")['id'];
        $db = self::getContainer()->get('doctrine')->getConnection();
        $db->executeStatement('UPDATE inv_product_import SET updated_at = ?', [(new \DateTimeImmutable('-8 days'))->format('Y-m-d H:i:s')]);
        $app = new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($app->find('inventory:imports:prune'));
        self::assertSame(0, $tester->execute(['--days' => 7]));
        self::assertStringContainsString('Pruned 1 import jobs.', $tester->getDisplay());
        $this->call('GET', "product-imports/$done", [], 404);
        self::assertSame('queued', $this->call('GET', "product-imports/$active")['data']['status']);
        self::assertFileDoesNotExist(self::getContainer()->get(\App\Inventory\ProductImportStorage::class)->path($done));
        self::assertFileExists(self::getContainer()->get(\App\Inventory\ProductImportStorage::class)->path($active));
    }

    public function testNameOnlyVendorsUseExistingSupplierReferences(): void
    {
        $vendor = $this->call('POST', 'vendors', ['name' => '  Inline vendor  '], 201)['data'];
        self::assertSame(['id' => $vendor['id'], 'name' => 'Inline vendor'], $vendor);
        $id = $vendor['id'];
        self::assertSame($vendor, $this->call('GET', "vendors/$id")['data']);
        self::assertSame('Renamed', $this->call('PATCH', "vendors/$id", ['name' => 'Renamed'])['data']['name']);
        self::assertCount(1, $this->call('GET', 'vendors?search=Renamed')['data']);
        $this->call('POST', 'vendors', ['name' => '   '], 422);
        $this->call('POST', 'vendors', ['name' => 'Name', 'email' => 'extra@example.com'], 422);
        $this->call('PATCH', "vendors/$id", ['name' => 'Name', 'currency' => 'USD'], 422);
        [$product] = $this->fixtures();
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $id, 'items' => [['product_id' => $product, 'quantity' => 1]]], 201)['data'];
        self::assertSame($id, $po['supplier_id']);
    }

    public function testVendorEditsPreserveLegacyDetailsWithoutExposingThem(): void
    {
        $id = $this->call('POST', 'suppliers', ['name' => 'Legacy', 'email' => 'legacy@example.com', 'currency' => 'EUR'], 201)['data']['id'];
        self::assertSame(['id' => $id, 'name' => 'New name'], $this->call('PATCH', "vendors/$id", ['name' => 'New name'])['data']);
        $legacy = $this->call('GET', "suppliers/$id")['data'];
        self::assertSame('legacy@example.com', $legacy['email']);
        self::assertSame('EUR', $legacy['details']['currency']);
        self::assertSame(['id' => $id, 'name' => 'New name'], $this->call('GET', 'vendors')['data'][0]);
    }

    public function testPurchaseOrderReceiptLifecycleAndLineClosure(): void
    {
        [$p, $a] = $this->fixtures();
        $v = $this->call('POST', 'vendors', ['name' => 'Vendor'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $v, 'items' => [['product_id' => $p, 'quantity' => 5], ['product_id' => $p, 'quantity' => 2]]], 201)['data'];
        $id = $po['id'];
        self::assertSame('pending_receipt', $po['status']);
        $receipt = ['items' => [['id' => 1, 'quantity_to_receive' => 2, 'receiving_location_id' => $a]]];
        self::assertSame('partially_received', $this->call('POST', "purchase-orders/$id/receive", $receipt)['data']['status']);
        $this->call('POST', "purchase-orders/$id/close", ['items' => [['id' => 1]], 'reason' => 'Short delivery']);
        $this->call('POST', "purchase-orders/$id/receive", $receipt, 422);
        self::assertSame('closed', $this->call('POST', "purchase-orders/$id/close")['data']['status']);
        self::assertSame(2, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
        $this->call('POST', "purchase-orders/$id/receive", $receipt, 422);
        self::assertSame('partially_received', $this->call('POST', "purchase-orders/$id/reopen")['data']['status']);
        $this->call('POST', "purchase-orders/$id/receive", ['items' => [['id' => 1, 'quantity_to_receive' => 3, 'receiving_location_id' => $a], ['id' => 2, 'quantity_to_receive' => 2, 'receiving_location_id' => $a]]]);
        self::assertSame('received', $this->call('GET', "purchase-orders/$id")['data']['status']);
        $this->call('POST', "purchase-orders/$id/close");
        self::assertSame('received', $this->call('POST', "purchase-orders/$id/reopen")['data']['status']);
    }

    public function testPurchaseOrderEditingPreservesReceiptsAndStableLineIds(): void
    {
        [$p, $a] = $this->fixtures();
        $v = $this->call('POST', 'vendors', ['name' => 'Vendor'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $v, 'currency' => 'USD', 'items' => [['product_id' => $p, 'quantity' => 5, 'unit_cost' => '0.75'], ['product_id' => $p, 'quantity' => 2], ['product_id' => $p, 'quantity' => 3]]], 201)['data'];
        $id = $po['id'];
        $stale = $po['edit_token'];
        $po = $this->call('POST', "purchase-orders/$id/receive", ['items' => [['id' => 1, 'quantity_to_receive' => 2, 'receiving_location_id' => $a]]])['data'];
        $history = $po['details']['receipts'];
        self::assertSame('0.75', $history[0]['items'][0]['unit_cost']);
        $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $stale, 'notes' => 'Stale edit'], 409);
        $this->call('PATCH', "purchase-orders/$id", ['notes' => 'Missing token'], 409);
        foreach ([['supplier_id' => $v + 1], ['currency' => 'EUR'], ['shipping' => '1.00'], ['tax' => '1.00'], ['items' => [['id' => 1, 'quantity' => 1]]], ['items' => [['id' => 1, 'product_id' => $p + 1]]], ['items' => [['id' => 2]]], ['items' => [['id' => 1], ['id' => 1]]], ['items' => [['id' => 99]]]] as $bad) {
            $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $po['edit_token']] + $bad, 422);
        }
        $po = $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $po['edit_token'], 'notes' => 'Later delivery', 'expected_date' => '2026-12-10', 'items' => [['id' => 3, 'quantity' => 4], ['id' => 1, 'quantity' => 6, 'unit_cost' => '0.75', 'product_id' => $p, 'supplier_sku' => ''], ['product_id' => $p, 'quantity' => 2, 'unit_cost' => '1.00']]])['data'];
        self::assertSame([3, 1, 4], array_column($po['items'], 'id'));
        self::assertSame([0, 2, 0], array_column($po['items'], 'received_quantity'));
        self::assertSame($history, $po['details']['receipts']);
        self::assertSame('0.75', $po['items'][1]['unit_price']);
        self::assertSame('Later delivery', $po['details']['notes']);
        self::assertSame(2, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
        $po = $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $po['edit_token'], 'items' => [['id' => 1, 'quantity' => 2], ['product_id' => $p, 'quantity' => 1]]])['data'];
        self::assertSame([1, 5], array_column($po['items'], 'id'));
        $beforeFinalReceipt = $po['edit_token'];
        $this->call('POST', "purchase-orders/$id/receive", ['items' => [['id' => 5, 'quantity_to_receive' => 1, 'receiving_location_id' => $a]]]);
        $po = $this->call('GET', "purchase-orders/$id")['data'];
        self::assertSame('received', $po['status']);
        $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $beforeFinalReceipt, 'notes' => 'Stale completion'], 409);
        self::assertSame(2, $po['items'][0]['received_quantity']);
        self::assertCount(2, $po['details']['receipts']);
        self::assertSame(3, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
        $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $po['edit_token'], 'notes' => 'Received PO remains editable']);
    }

    public function testPurchaseOrderClosedLinesAndStaleEditsAreProtected(): void
    {
        [$p] = $this->fixtures();
        $v = $this->call('POST', 'vendors', ['name' => 'Vendor'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $v, 'items' => [['product_id' => $p, 'quantity' => 5], ['product_id' => $p, 'quantity' => 2]]], 201)['data'];
        $id = $po['id'];
        $first = $po['edit_token'];
        $po = $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $first, 'notes' => 'First editor'])['data'];
        $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $first, 'notes' => 'Second editor'], 409);
        $po = $this->call('POST', "purchase-orders/$id/close", ['items' => [['id' => 1]]])['data'];
        $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $po['edit_token'], 'items' => [['id' => 1, 'quantity' => 4], ['id' => 2]]], 422);
        $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $po['edit_token'], 'items' => [['id' => 2]]], 422);
        $po = $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $po['edit_token'], 'items' => [['id' => 1], ['id' => 2, 'unit_cost' => '2.00']]])['data'];
        self::assertTrue($po['items'][0]['closed']);
        self::assertSame('2.00', $po['items'][1]['unit_price']);
        $po = $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $po['edit_token'], 'items' => [['id' => 1], ['id' => 2, 'supplier_sku' => 'TEMP']]])['data'];
        $po = $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $po['edit_token'], 'items' => [['id' => 1], ['id' => 2, 'supplier_sku' => '']]])['data'];
        self::assertSame('', $po['items'][1]['supplier_sku']);

        $po = $this->call('POST', "purchase-orders/$id/close")['data'];
        $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $po['edit_token'], 'notes' => 'Closed PO remains locked'], 422);
    }

    public function testPurchaseOrderMigrationUsesReceiptQuantitiesAndPreservesHistory(): void
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261118030000.php';
        [$p] = $this->fixtures();
        $v = $this->call('POST', 'vendors', ['name' => 'Vendor'], 201)['data']['id'];
        $db = self::getContainer()->get('doctrine')->getConnection();
        $ids = [];
        foreach (['draft', 'sent', 'partial', 'received', 'cancelled'] as $old) {
            $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $v, 'items' => [['product_id' => $p, 'quantity' => 5]]], 201)['data'];
            $items = $po['items'];
            $items[0]['received_quantity'] = 'partial' === $old ? 2 : ('received' === $old ? 5 : 0);
            $db->update('inv_document', ['status' => $old, 'items' => json_encode($items)], ['id' => $po['id']]);
            $ids[] = $po['id'];
        }
        $migration = new \DoctrineMigrations\Version20261118030000($db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $q) {
            $db->executeStatement($q->getStatement(), $q->getParameters(), $q->getTypes());
        }
        self::assertSame(['pending_receipt', 'pending_receipt', 'partially_received', 'received', 'closed'], $db->fetchFirstColumn("SELECT status FROM inv_document WHERE kind = 'purchase-orders' ORDER BY id"));
        self::assertSame(2, json_decode($db->fetchOne('SELECT items FROM inv_document WHERE id = ?', [$ids[2]]), true)[0]['received_quantity']);
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_movement'));
    }

    public function testPurchaseOrderCreationIncludesImportedChargesAndCredits(): void
    {
        [$product, $location] = $this->fixtures();
        $vendor = $this->call('POST', 'vendors', ['name' => 'Seller'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', [
            'supplier_id' => $vendor, 'vendor_number' => '987654', 'location_id' => $location,
            'order_date' => '2026-12-14', 'currency' => 'USD', 'shipping' => '6.49', 'tax' => '6.15', 'discount_value' => '0.10',
            'items' => [['product_id' => $product, 'quantity' => 3, 'unit_price' => '0.096']],
        ], 201)['data'];
        self::assertSame('987654', $po['vendor_number']);
        self::assertSame('12.828', $po['total']);
    }

    public function testPurchaseOrderDiscountPreviewAndEditAfterReceipt(): void
    {
        [$product, $location] = $this->fixtures();
        $vendor = $this->call('POST', 'vendors', ['name' => 'Vendor'], 201)['data']['id'];
        $items = [['product_id' => $product, 'quantity' => 3, 'unit_cost' => '1.25']];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $vendor, 'location_id' => $location, 'items' => $items], 201)['data'];
        $path = 'purchase-orders/'.$po['id'];
        $this->call('POST', $path.'/receive', ['items' => [['id' => 1, 'quantity_to_receive' => 1, 'receiving_location_id' => $location]]]);
        $token = $this->call('GET', $path)['data']['edit_token'];
        $preview = $this->call('POST', 'purchase-orders/preview', ['items' => $items, 'discount_value' => '0.50'])['data'];
        self::assertSame('3.25', $preview['total']);
        $this->call('PATCH', $path, ['edit_token' => $token, 'discount_value' => '4.00'], 422);
        $this->call('PATCH', $path, ['edit_token' => $token, 'discount_value' => '0.50']);
        $saved = $this->call('GET', $path)['data'];
        self::assertSame('0.50', $saved['details']['discount_value']);
        self::assertSame($preview['total'], $saved['total']);
    }

    public function testPurchaseOrdersIgnoreLegacyApprovalsAndExposeItemIdentity(): void
    {
        [$p, $a] = $this->fixtures();
        $v = $this->call('POST', 'vendors', ['name' => 'Vendor'], 201)['data']['id'];
        $body = ['supplier_id' => $v, 'location_id' => $a, 'payment_terms' => 'Net 30', 'items' => [['product_id' => $p, 'quantity' => 3, 'unit_cost' => '1.25']]];
        $this->call('POST', 'purchase-orders', $body + ['approval_required' => true], 422);
        $po = $this->call('POST', 'purchase-orders', $body, 201)['data'];
        $id = $po['id'];
        self::assertSame('PART-1', $po['items'][0]['sku']);
        self::assertSame('Brick', $po['items'][0]['name']);
        self::assertSame('3.75', $po['items'][0]['line_amount']);
        $em = self::getContainer()->get('doctrine')->getManager();
        $d = $em->find(\App\Entity\Inventory\Document::class, $id);
        $d->details['approval_required'] = true;
        $d->details['approval_status'] = 'pending';
        $em->flush();
        self::assertArrayNotHasKey('approval_status', $this->call('GET', "purchase-orders/$id")['data']['details']);
        $this->call('POST', "purchase-orders/$id/submit", [], 422);
        $this->call('POST', "purchase-orders/$id/approve", [], 422);
        $this->call('POST', "purchase-orders/$id/email", ['to' => 'vendor@example.com'], 202);
        $this->call('POST', "purchase-orders/$id/receive", ['items' => [['id' => 1, 'quantity_to_receive' => 1, 'receiving_location_id' => $a]]]);
        $preview = $this->call('POST', 'purchase-orders/preview', ['items' => $body['items'], 'tax' => '0.25', 'shipping' => '1.00'])['data'];
        self::assertSame('5.00', $preview['total']);
        self::assertSame(1, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
    }

    public function testItemReceiptsAreIndependentRecordsWithRetryProtection(): void
    {
        [$p, $a, $b] = $this->fixtures();
        $vendor = $this->call('POST', 'suppliers', ['name' => 'Receipt vendor'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $vendor, 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 5, 'unit_price' => '0.75'], ['product_id' => $p, 'quantity' => 3, 'unit_price' => '1.00']]], 201)['data'];
        $warehouse = $this->call('POST', 'warehouses', ['name' => 'Receipt warehouse'], 201)['data']['id'];
        $po = $this->call('PATCH', 'purchase-orders/'.$po['id'], ['edit_token' => $po['edit_token'], 'warehouse_id' => $warehouse])['data'];
        $id = $po['id'];
        $draft = $this->call('GET', "purchase-orders/$id/receipt-draft")['data'];
        self::assertSame([5, 3], array_column($draft['items'], 'quantity_to_receive'));
        self::assertSame($warehouse, $draft['warehouse_id']);
        self::assertSame('Receipt warehouse', $draft['warehouse']);
        self::assertArrayNotHasKey('receiving_location_id', $draft['items'][0]);
        self::assertSame('PART-1', $draft['items'][0]['sku']);
        $body = ['request_id' => '11111111-1111-4111-8111-111111111111', 'edit_token' => $draft['edit_token'], 'received_date' => '2026-11-18', 'reference' => 'Packing slip 42', 'notes' => 'First delivery', 'items' => [['id' => 1, 'quantity_to_receive' => 2], ['id' => 2, 'quantity_to_receive' => 3]]];
        $receipt = $this->call('POST', "purchase-orders/$id/item-receipts", $body, 201)['data'];
        self::assertSame(5, $receipt['total_quantity']);
        self::assertSame('2026-11-18', $receipt['received_date']);
        self::assertSame('Packing slip 42', $receipt['reference']);
        self::assertSame('0.75', $receipt['items'][0]['unit_cost']);
        self::assertArrayNotHasKey('location', $receipt['items'][0]);
        self::assertArrayNotHasKey('receiving_location_id', $receipt['items'][0]);
        self::assertSame($warehouse, $receipt['warehouse_id']);
        self::assertSame('Receipt warehouse', $receipt['warehouse']);
        self::assertSame(5, $this->call('GET', 'products?warehouse_id='.$warehouse)['data'][0]['stock']);
        self::assertSame($receipt, $this->call('GET', 'item-receipts/'.$receipt['id'])['data']);
        self::assertSame($receipt['id'], $this->call('POST', "purchase-orders/$id/item-receipts", $body, 201)['data']['id']);
        self::assertSame(5, $this->call('GET', "products/$p")['data']['stock']);
        $movements = $this->call('GET', 'stock-movements')['data'];
        self::assertCount(2, $movements);
        self::assertSame([$receipt['id'], $receipt['id']], array_column($movements, 'item_receipt_id'));
        $next = $this->call('GET', "purchase-orders/$id/receipt-draft")['data'];
        self::assertSame([1], array_column($next['items'], 'id'));
        self::assertSame([3], array_column($next['items'], 'quantity_to_receive'));
        $stale = array_replace($body, ['request_id' => '22222222-2222-4222-8222-222222222222']);
        $this->call('POST', "purchase-orders/$id/item-receipts", $stale, 409);
        $this->call('POST', "purchase-orders/$id/item-receipts", array_replace($body, ['reference' => 'Changed request']), 409);
        $second = $this->call('POST', "purchase-orders/$id/item-receipts", ['request_id' => '33333333-3333-4333-8333-333333333333', 'edit_token' => $next['edit_token'], 'items' => [['id' => 1, 'quantity_to_receive' => 3]]], 201)['data'];
        self::assertNotSame($receipt['id'], $second['id']);
        self::assertSame($receipt['warehouse_id'], $second['warehouse_id']);
        self::assertSame('received', $this->call('GET', "purchase-orders/$id")['data']['status']);
        self::assertSame(2, $this->call('GET', "purchase-orders/$id/item-receipts")['meta']['total']);
        self::assertSame(2, $this->call('GET', 'item-receipts?purchase_order_id='.$id)['meta']['total']);
        self::assertSame(1, $this->call('GET', 'item-receipts?search=Packing')['meta']['total']);
        self::assertSame($receipt['id'], $this->call('GET', 'item-receipts?sort_by=created_at&sort_dir=asc')['data'][0]['id']);
        self::assertSame(0, $this->call('GET', 'item-receipts?date_to=2000-01-01')['meta']['total']);
        $this->call('GET', 'item-receipts?sort_by=invalid', [], 422);
        self::assertSame($receipt['id'], $this->call('POST', "purchase-orders/$id/item-receipts", $body, 201)['data']['id']);
        self::assertSame(8, $this->call('GET', "products/$p")['data']['stock']);
        $this->call('GET', "purchase-orders/$id/receipt-draft", [], 409);
        $this->call('PATCH', 'item-receipts/'.$receipt['id'], ['notes' => 'Rewrite'], 422);
        $this->call('DELETE', 'item-receipts/'.$receipt['id'], [], 404);
    }

    public function testReceiptFailureRollsBackAllLinesAndOverReceiptsRequireConfirmation(): void
    {
        [$p, $a] = $this->fixtures();
        $vendor = $this->call('POST', 'suppliers', ['name' => 'Vendor'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $vendor, 'items' => [['product_id' => $p, 'quantity' => 5], ['product_id' => $p, 'quantity' => 2]]], 201)['data'];
        $warehouse = $this->call('POST', 'warehouses', ['name' => 'Receipt warehouse'], 201)['data']['id'];
        $po = $this->call('PATCH', 'purchase-orders/'.$po['id'], ['edit_token' => $po['edit_token'], 'warehouse_id' => $warehouse])['data'];
        $id = $po['id'];
        $body = ['request_id' => '44444444-4444-4444-8444-444444444444', 'edit_token' => $po['edit_token'], 'items' => [['id' => 1, 'quantity_to_receive' => 1], ['id' => 2, 'quantity_to_receive' => 1, 'receiving_location_id' => 999999]]];
        $this->call('POST', "purchase-orders/$id/item-receipts", $body, 422);
        self::assertSame(0, $this->call('GET', 'item-receipts')['meta']['total']);
        self::assertSame(0, $this->call('GET', "products/$p")['data']['stock']);
        self::assertSame(0, $this->call('GET', 'stock-movements')['meta']['total']);
        $body['items'] = [['id' => 1, 'quantity_to_receive' => 7]];
        $this->call('POST', "purchase-orders/$id/item-receipts", $body, 422);
        self::assertSame(0, $this->call('GET', 'item-receipts')['meta']['total']);
        $body['confirm_over_receipt'] = true;
        $receipt = $this->call('POST', "purchase-orders/$id/item-receipts", $body, 201)['data'];
        self::assertTrue($receipt['over_receipt_confirmed']);
        self::assertSame(7, $receipt['items'][0]['quantity_to_receive']);
        self::assertSame(7, $this->call('GET', "products/$p")['data']['stock']);
        $draft = $this->call('GET', "purchase-orders/$id/receipt-draft")['data'];
        self::assertSame([2], array_column($draft['items'], 'id'));
        // Header edits remain possible with an over-received line at its original ordered quantity.
        $current = $this->call('GET', "purchase-orders/$id")['data'];
        $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $current['edit_token'], 'notes' => 'Header change', 'items' => [['id' => 1, 'quantity' => 7], ['id' => 2, 'quantity' => 2]]]);
        $this->call('POST', "purchase-orders/$id/receive", ['items' => [['id' => 2, 'quantity_to_receive' => 2]]]);
        self::assertSame('received', $this->call('GET', "purchase-orders/$id")['data']['status']);
        self::assertSame(2, $this->call('GET', "purchase-orders/$id/item-receipts")['meta']['total']);
    }

    public function testReceiptDraftExcludesClosedLinesAndRequiresWarehouse(): void
    {
        [$p, $a] = $this->fixtures();
        $vendor = $this->call('POST', 'suppliers', ['name' => 'Vendor'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $vendor, 'items' => [['product_id' => $p, 'quantity' => 5], ['product_id' => $p, 'quantity' => 2]]], 201)['data'];
        $warehouse = $this->call('POST', 'warehouses', ['name' => 'Receipt warehouse'], 201)['data']['id'];
        $po = $this->call('PATCH', 'purchase-orders/'.$po['id'], ['edit_token' => $po['edit_token'], 'warehouse_id' => $warehouse])['data'];
        $id = $po['id'];
        $this->call('POST', "purchase-orders/$id/close", ['items' => [['id' => 1]]]);
        $draft = $this->call('GET', "purchase-orders/$id/receipt-draft")['data'];
        self::assertSame([2], array_column($draft['items'], 'id'));
        self::assertSame($warehouse, $draft['warehouse_id']);
        $body = ['request_id' => '55555555-5555-4555-8555-555555555555', 'edit_token' => $draft['edit_token'], 'confirm_over_receipt' => true, 'items' => [['id' => 1, 'quantity_to_receive' => 1]]];
        $this->call('POST', "purchase-orders/$id/item-receipts", $body, 422);
        $body['items'] = [['id' => 2, 'quantity_to_receive' => 1, 'receiving_location_id' => $a]];
        $this->call('POST', "purchase-orders/$id/item-receipts", $body, 422);
        self::assertSame(0, $this->call('GET', 'item-receipts')['meta']['total']);
    }

    public function testPurchaseOrderWarehouseIsInheritedAndCannotBeOverriddenByReceiptLines(): void
    {
        [$p, $a] = $this->fixtures();
        $vendor = $this->call('POST', 'suppliers', ['name' => 'Warehouse vendor'], 201)['data']['id'];
        $warehouse = $this->call('POST', 'warehouses', ['name' => 'First warehouse'], 201)['data']['id'];
        $otherWarehouse = $this->call('POST', 'warehouses', ['name' => 'Second warehouse'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $vendor, 'items' => [['product_id' => $p, 'quantity' => 5]]], 201)['data'];
        $id = $po['id'];
        $this->call('GET', "purchase-orders/$id/receipt-draft", [], 409);
        $body = ['request_id' => '66666666-6666-4666-8666-666666666666', 'edit_token' => $po['edit_token'], 'items' => [['id' => 1, 'quantity_to_receive' => 2]]];
        $this->call('POST', "purchase-orders/$id/item-receipts", $body, 409);
        $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $po['edit_token'], 'warehouse_id' => 999999], 404);
        $po = $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $po['edit_token'], 'warehouse_id' => $warehouse])['data'];
        $draft = $this->call('GET', "purchase-orders/$id/receipt-draft")['data'];
        self::assertSame($warehouse, $draft['warehouse_id']);
        self::assertSame('First warehouse', $draft['warehouse']);
        $this->call('DELETE', 'warehouses/'.$warehouse, [], 422);
        self::assertSame(2, $this->call('GET', 'locations')['meta']['total'], 'Opening a draft creates no receiving location.');
        $body['edit_token'] = $draft['edit_token'];
        $bad = $body;
        $bad['items'][0]['receiving_location_id'] = $a;
        $this->call('POST', "purchase-orders/$id/item-receipts", $bad, 422);
        self::assertSame(2, $this->call('GET', 'locations')['meta']['total'], 'Invalid postings roll back the managed location.');
        $receipt = $this->call('POST', "purchase-orders/$id/item-receipts", $body, 201)['data'];
        self::assertSame($warehouse, $receipt['warehouse_id']);
        self::assertArrayNotHasKey('receiving_location_id', $receipt['items'][0]);
        self::assertSame(2, $this->call('GET', 'products?warehouse_id='.$warehouse)['data'][0]['stock']);
        $current = $this->call('GET', "purchase-orders/$id")['data'];
        $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $current['edit_token'], 'warehouse_id' => $otherWarehouse], 422);
        self::assertSame('First warehouse', $this->call('GET', 'item-receipts/'.$receipt['id'])['data']['warehouse']);
        self::assertSame('First warehouse', $this->call('GET', "purchase-orders/$id/receipt-draft")['data']['warehouse']);
        $stale = array_replace($body, ['request_id' => '77777777-7777-4777-8777-777777777777']);
        $this->call('POST', "purchase-orders/$id/item-receipts", $stale, 409);
    }

    public function testStorageLocationMigrationRetainsLegacyIdsAndAssignments(): void
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261126044113.php';
        $db = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('PRAGMA foreign_keys = ON');
        $db->executeStatement('CREATE TABLE inv_warehouse (id INTEGER PRIMARY KEY)');
        $db->executeStatement('CREATE TABLE inv_location (id INTEGER PRIMARY KEY, warehouse_id INT REFERENCES inv_warehouse (id))');
        $db->executeStatement('CREATE TABLE inv_purchase_order (document_id INTEGER PRIMARY KEY, warehouse_id INT REFERENCES inv_warehouse (id))');
        $db->executeStatement('INSERT INTO inv_warehouse VALUES (4)');
        $db->executeStatement('INSERT INTO inv_location VALUES (17, 4)');
        $db->executeStatement('INSERT INTO inv_purchase_order VALUES (38, 4)');
        $migration = new \DoctrineMigrations\Version20261126044113($db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement());
        }
        self::assertSame(['id' => 4, 'is_active' => 1], $db->fetchAssociative('SELECT * FROM inv_warehouse'));
        self::assertSame(['id' => 17, 'warehouse_id' => 4, 'is_active' => 1], $db->fetchAssociative('SELECT * FROM inv_location'));
        self::assertSame(['document_id' => 38, 'warehouse_id' => 4, 'receiving_bin_id' => null], $db->fetchAssociative('SELECT * FROM inv_purchase_order'));
        $db->executeStatement('UPDATE inv_purchase_order SET receiving_bin_id = 17 WHERE document_id = 38');
        $this->expectException(\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException::class);
        $db->executeStatement('DELETE FROM inv_location WHERE id = 17');
    }

    public function testLocationOrderEndpointsUseLocationStockWithoutPostingIds(): void
    {
        [$product, $point, $otherPoint] = $this->fixtures();
        $site = $this->call('POST', 'stock-locations', ['name' => 'New Items'], 201)['data']['id'];
        $otherSite = $this->call('POST', 'stock-locations', ['name' => 'Used Items'], 201)['data']['id'];
        $this->call('PATCH', 'locations/'.$point, ['warehouse_id' => $site]);
        $this->call('PATCH', 'locations/'.$otherPoint, ['warehouse_id' => $otherSite]);
        $this->call('POST', 'stock-adjustments', ['product_id' => $product, 'location_id' => $point, 'quantity' => 4], 201);
        $this->call('POST', 'stock-adjustments', ['product_id' => $product, 'location_id' => $otherPoint, 'quantity' => 19], 201);
        $this->call('GET', 'stock-locations/'.$site);
        $sales = ['customer_name' => 'Buyer', 'items' => [['product_id' => $product, 'quantity' => 2]]];
        $this->call('POST', 'location-orders', $sales, 422);
        $lookup = $this->call('GET', 'orders/items?ids='.$product.'&stock_location_id='.$site)['data'][0];
        self::assertSame(4, $lookup['quantityAvailable']);
        $order = $this->call('POST', 'location-orders', $sales + ['stock_location_id' => $site], 201)['data'];
        self::assertSame($site, $order['stock_location_id']);
        $draft = $this->call('GET', 'orders/'.$order['id'].'/fulfillment-draft')['data'];
        self::assertSame(4, $draft['items'][0]['location_available_quantity']);
        $this->call('POST', 'orders/'.$order['id'].'/item-fulfillments', [
            'request_id' => '44444444-4444-4444-8444-444444444444',
            'edit_token' => $draft['edit_token'],
            'status' => 'shipped',
            'items' => [['id' => 1, 'quantity' => 1]],
        ], 201);
        self::assertSame(3, $this->call('GET', 'stock-balances?location_id='.$point)['data'][0]['quantity']);
        $this->call('PATCH', 'orders/'.$order['id'], ['stock_location_id' => $otherSite], 422);

        $vendor = $this->call('POST', 'suppliers', ['name' => 'Supplier'], 201)['data']['id'];
        $purchase = ['vendor_number' => 'LOC-ONLY-1', 'supplier_id' => $vendor, 'items' => [['product_id' => $product, 'quantity' => 3]]];
        $this->call('POST', 'location-purchase-orders', $purchase, 422);
        $po = $this->call('POST', 'location-purchase-orders', $purchase + ['stock_location_id' => $site], 201)['data'];
        self::assertSame($site, $po['stock_location_id']);
        $receipt = $this->call('POST', 'purchase-orders/'.$po['id'].'/item-receipts', [
            'request_id' => '33333333-3333-4333-8333-333333333333',
            'edit_token' => $po['edit_token'],
            'items' => [['id' => 1, 'quantity_to_receive' => 1]],
        ], 201)['data'];
        self::assertSame($site, $receipt['warehouse_id']);
        self::assertSame(4, $this->call('GET', 'stock-balances?location_id='.$point)['data'][0]['quantity']);
        self::assertSame(19, $this->call('GET', 'stock-balances?location_id='.$otherPoint)['data'][0]['quantity']);
    }

    public function testReceiptUsesTheOrderLocationAndUnusedManagedLocationsCanBeDeleted(): void
    {
        [$product, $point] = $this->fixtures();
        $site = $this->call('POST', 'stock-locations', ['name' => 'North'], 201)['data']['id'];
        $unused = $this->call('POST', 'stock-locations', ['name' => 'Unused'], 201)['data']['id'];
        $db = self::getContainer()->get('doctrine')->getConnection();
        $unusedPoint = $this->call('POST', 'locations', ['name' => 'Unused', 'code' => 'UNUSED', 'warehouse_id' => $unused], 201)['data']['id'];
        $db->update('inv_location', ['details' => '{"managed_stock_posting":true}'], ['id' => $unusedPoint]);
        self::getContainer()->get('doctrine')->getManager()->clear();
        $this->call('DELETE', "stock-locations/$unused", [], 204);
        $this->call('GET', "locations/$unusedPoint", [], 404);

        $vendor = $this->call('POST', 'suppliers', ['name' => 'Vendor'], 201)['data']['id'];
        $body = ['supplier_id' => $vendor, 'vendor_number' => 'N-1', 'stock_location_id' => $site, 'items' => [['product_id' => $product, 'quantity' => 4]]];
        $this->call('POST', 'location-purchase-orders', $body + ['receiving_bin_id' => $point], 422);
        $po = $this->call('POST', 'location-purchase-orders', $body, 201)['data'];
        $path = 'purchase-orders/'.$po['id'];
        $draft = $this->call('GET', $path.'/receipt-draft')['data'];
        self::assertSame('North', $draft['warehouse']);
        self::assertArrayNotHasKey('receiving_bin', $draft);

        $receipt = ['request_id' => '11111111-1111-4111-8111-111111111111', 'edit_token' => $draft['edit_token'], 'items' => [['id' => 1, 'quantity_to_receive' => 2]]];
        $bad = $receipt;
        $bad['items'][0]['receiving_location_id'] = $point;
        $this->call('POST', $path.'/item-receipts', $bad, 422);
        $posted = $this->call('POST', $path.'/item-receipts', $receipt, 201)['data'];
        self::assertSame($site, $posted['warehouse_id']);
        self::assertSame(2, $this->call('GET', 'products/'.$product)['data']['stock']);
        $this->call('DELETE', "stock-locations/$site", [], 422);
    }

    public function testSalesOrderBinEligibilityAuditAndPartialFulfillment(): void
    {
        [$product, $first, $second] = $this->fixtures();
        $site = $this->call('POST', 'stock-locations', ['name' => 'Main'], 201)['data']['id'];
        $this->call('PATCH', 'locations/'.$first, ['warehouse_id' => $site]);
        $this->call('PATCH', 'locations/'.$second, ['warehouse_id' => $site, 'parent_id' => $first]);
        $body = ['customer_name' => 'Customer', 'items' => [['product_id' => $product, 'quantity' => 5]]];
        $this->call('POST', 'orders', $body, 422);
        $this->call('POST', 'orders', $body + ['location_id' => 99999], 404);
        $this->call('PATCH', 'locations/'.$first, ['is_active' => false]);
        self::assertSame([], $this->call('GET', 'locations?selectable=true')['data']);
        $this->call('POST', 'orders', $body + ['location_id' => $second], 422);
        $this->call('PATCH', 'locations/'.$first, ['is_active' => true]);
        $order = $this->call('POST', 'orders', $body + ['location_id' => $first], 201)['data'];
        $path = 'orders/'.$order['id'];
        $this->call('PATCH', $path, ['location_id' => $second]);
        $order = $this->call('GET', $path)['data'];
        self::assertSame($second, $order['details']['location_id']);
        self::assertSame('inventory-api', $order['details']['sales_history'][0]['actor']);
        $this->call('PATCH', 'locations/'.$first, ['is_active' => false], 422);
        $anotherSite = $this->call('POST', 'stock-locations', ['name' => 'Other'], 201)['data']['id'];
        $this->call('PATCH', 'locations/'.$second, ['warehouse_id' => $anotherSite], 422);
        $this->call('POST', 'stock-adjustments', ['product_id' => $product, 'location_id' => $first, 'quantity' => 10], 201);
        $this->call('POST', 'stock-adjustments', ['product_id' => $product, 'location_id' => $second, 'quantity' => 3], 201);
        $draft = $this->call('GET', $path.'/fulfillment-draft')['data'];
        self::assertSame(3, $draft['items'][0]['location_available_quantity']);
        $fulfillment = $this->call('POST', $path.'/item-fulfillments', ['request_id' => '22222222-2222-4222-8222-222222222222', 'edit_token' => $draft['edit_token'], 'status' => 'shipped', 'items' => [['id' => 1, 'quantity' => 2]]], 201)['data'];
        self::assertSame($site, $fulfillment['location_id']);
        self::assertSame('Main', $fulfillment['location']);
        self::assertArrayNotHasKey('location_id', $fulfillment['items'][0]);
        self::assertSame('partially_fulfilled', $this->call('GET', $path)['data']['status']);
        $this->call('PATCH', $path, ['location_id' => $first], 422);

        $this->client->jsonRequest('PATCH', '/api/v1/locations/'.$second, ['is_active' => false], ['HTTP_AUTHORIZATION' => 'Bearer invalid']);
        self::assertResponseStatusCodeSame(401);
    }

    public function testNormalizedPurchaseOrdersPersistRelationalLinesAndReceiptMovementLinks(): void
    {
        [$p, , , $po, $receipt] = $this->receiptFixture();
        $db = self::getContainer()->get('doctrine')->getConnection();
        $id = $po['id'];
        self::assertSame([], json_decode($db->fetchOne('SELECT items FROM inv_document WHERE id = ?', [$id]), true));
        self::assertSame([], json_decode($db->fetchOne('SELECT details FROM inv_document WHERE id = ?', [$id]), true));
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_purchase_order_line WHERE purchase_order_id = ?', [$id]));
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_item_receipt_line WHERE receipt_id = ?', [$receipt['id']]));
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_movement WHERE item_receipt_id = ? AND item_receipt_line_id IS NOT NULL', [$receipt['id']]));
        $lineId = $db->fetchOne('SELECT id FROM inv_purchase_order_line WHERE purchase_order_id = ? AND line_key = 1', [$id]);
        $current = $this->call('GET', "purchase-orders/$id")['data'];
        $edit = $this->call('PATCH', "purchase-orders/$id", ['edit_token' => $current['edit_token'], 'items' => [['id' => 1, 'quantity' => 7, 'unit_price' => '.8765432101'], ['id' => 2, 'quantity' => 3]]])['data'];
        self::assertSame('0.8765', $edit['items'][0]['unit_price']);
        self::assertSame($lineId, $db->fetchOne('SELECT id FROM inv_purchase_order_line WHERE purchase_order_id = ? AND line_key = 1', [$id]));
        self::assertSame('0.1235', $this->call('GET', 'item-receipts/'.$receipt['id'])['data']['items'][0]['unit_cost']);
        $event = json_decode($db->fetchOne("SELECT payload FROM inv_purchase_order_event WHERE purchase_order_id = ? AND event_type = 'items_edited' ORDER BY id DESC LIMIT 1", [$id]), true);
        self::assertSame(['quantity' => 5, 'rate' => '0.1235'], $event['changes'][0]['before']);
        self::assertSame(['quantity' => 7, 'rate' => '0.8765'], $event['changes'][0]['after']);
        self::assertSame(5, $this->call('GET', "products/$p")['data']['stock']);
        $this->call('PATCH', "products/$p", ['name' => 'Catalog renamed after ordering']);
        self::assertSame('Brick', $this->call('GET', "purchase-orders/$id")['data']['items'][0]['name']);
    }

    public function testNormalizedRecordsIgnoreLegacyJsonAndKeepReadTokensStable(): void
    {
        [, , , $po, $receipt] = $this->receiptFixture();
        $registry = self::getContainer()->get('doctrine');
        $db = $registry->getConnection();
        $db->update('inv_document', ['items' => '[{"id":999,"quantity":999}]', 'details' => '{"currency":"BAD","warehouse_id":999}', 'vendor_number' => 'obsolete archive'], ['id' => $po['id']]);
        $db->update('inv_item_receipt', ['items' => '[]', 'details' => '{"revision":999,"voided":true}'], ['id' => $receipt['id']]);
        $registry->getManager()->clear();
        $current = $this->call('GET', 'purchase-orders/'.$po['id'])['data'];
        self::assertSame($po['vendor_number'], $current['vendor_number']);
        self::assertSame([1, 2], array_column($current['items'], 'id'));
        $posted = $this->call('GET', 'item-receipts/'.$receipt['id'])['data'];
        self::assertSame(0, $posted['revision']);
        self::assertSame('posted', $posted['status']);
        self::assertSame(8, $posted['total_quantity']);
        $registry->getManager()->flush();
        $registry->getManager()->clear();
        self::assertSame($current['edit_token'], $this->call('GET', 'purchase-orders/'.$po['id'])['data']['edit_token']);
        self::assertSame($posted['edit_token'], $this->call('GET', 'item-receipts/'.$receipt['id'])['data']['edit_token']);
    }

    public function testNormalizedReceiptRemovalRetainsRowsAndEveryCorrectionMovementLink(): void
    {
        [, , , $po, $receipt] = $this->receiptFixture();
        $id = $receipt['id'];
        $this->call('PATCH', "item-receipts/$id", $this->receiptCorrection($receipt, []));
        $db = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_item_receipt_line WHERE receipt_id = ? AND quantity = 0 AND removed_at IS NOT NULL', [$id]));
        self::assertSame(4, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_movement WHERE item_receipt_id = ? AND item_receipt_line_id IS NOT NULL', [$id]));
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_item_receipt_revision WHERE receipt_id = ?', [$id]));
        $current = $this->call('GET', 'purchase-orders/'.$po['id'])['data'];
        $this->call('PATCH', 'purchase-orders/'.$po['id'], ['edit_token' => $current['edit_token'], 'items' => [['id' => 1, 'quantity' => 5]]]);
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_purchase_order_line WHERE purchase_order_id = ? AND removed_at IS NOT NULL', [$po['id']]));
        self::assertSame(0, (int) $db->fetchOne('SELECT SUM(received_quantity) FROM inv_purchase_order_line WHERE purchase_order_id = ?', [$po['id']]));
    }

    public function testNormalizedUnreceivedPurchaseOrderCanBeDeletedWithoutOrphaningItsRows(): void
    {
        [$p] = $this->fixtures();
        $vendor = $this->call('POST', 'vendors', ['name' => 'Unposted PO vendor'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $vendor, 'items' => [['product_id' => $p, 'quantity' => 2]]], 201)['data']['id'];
        $this->call('POST', "purchase-orders/$po/close");
        $this->call('DELETE', "purchase-orders/$po", [], 204);
        $db = self::getContainer()->get('doctrine')->getConnection();
        foreach (['inv_purchase_order_line', 'inv_purchase_order_event'] as $table) {
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE purchase_order_id = ?', [$po]));
        }
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_purchase_order WHERE document_id = ?', [$po]));
        self::assertSame(0, $this->call('GET', 'stock-movements')['meta']['total']);
    }

    private function fulfillOrder(int $orderId, ?array $items = null, string $status = 'shipped', int $expected = 201): array
    {
        $draft = $this->call('GET', "orders/$orderId/fulfillment-draft")['data'];
        $items ??= array_map(static fn ($l) => ['id' => $l['id'], 'quantity' => $l['quantity']], $draft['items']);

        return $this->call('POST', "orders/$orderId/item-fulfillments", ['request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'edit_token' => $draft['edit_token'], 'status' => $status, 'items' => $items], $expected)['data'] ?? [];
    }

    public function testSalesOrderCommitmentsSurviveCompetingOrdersAndEdits(): void
    {
        [$product, $location] = $this->fixtures();
        $create = fn (int $quantity) => $this->call('POST', 'orders', [
            'customer_name' => 'Commitment buyer',
            'location_id' => $location,
            'items' => [['product_id' => $product, 'quantity' => $quantity]],
        ], 201)['data'];
        $order = $create(1);
        $this->call('POST', 'stock-adjustments', ['product_id' => $product, 'location_id' => $location, 'quantity' => 5], 201);
        $other = $create(4);
        self::assertSame(4, $other['items'][0]['committed_quantity']);
        self::assertSame(0, $other['items'][0]['backordered_quantity']);

        $order = $this->call('PATCH', 'orders/'.$order['id'], [
            'edit_token' => $order['edit_token'],
            'items' => [['id' => 1, 'quantity' => 5]],
        ])['data'];
        self::assertSame(1, $order['items'][0]['committed_quantity']);
        self::assertSame(4, $order['items'][0]['backordered_quantity']);
        $this->fulfillOrder($order['id'], [['id' => 1, 'quantity' => 2]], expected: 422);
        $otherLine = $this->call('GET', 'orders/'.$other['id'])['data']['items'][0];
        self::assertSame(4, $otherLine['committed_quantity']);
        self::assertSame(0, $otherLine['backordered_quantity']);

        $this->fulfillOrder($order['id'], [['id' => 1, 'quantity' => 1]]);
        $orderLine = $this->call('GET', 'orders/'.$order['id'])['data']['items'][0];
        self::assertSame(0, $orderLine['committed_quantity']);
        self::assertSame(4, $orderLine['backordered_quantity']);
        $this->call('POST', 'orders/'.$other['id'].'/close');
        self::assertSame(0, $this->call('GET', 'orders/'.$other['id'])['data']['items'][0]['committed_quantity']);
        $orderLine = $this->call('GET', 'orders/'.$order['id'])['data']['items'][0];
        self::assertSame(4, $orderLine['committed_quantity']);
        self::assertSame(0, $orderLine['backordered_quantity']);
    }

    public function testChangingAnOrderShipFromBinReleasesItsOldCommitment(): void
    {
        [$product, $from, $to] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $product, 'location_id' => $from, 'quantity' => 3], 201);
        $this->call('POST', 'stock-adjustments', ['product_id' => $product, 'location_id' => $to, 'quantity' => 1], 201);
        $create = fn () => $this->call('POST', 'orders', [
            'customer_name' => 'Bin buyer',
            'location_id' => $from,
            'items' => [['product_id' => $product, 'quantity' => 3]],
        ], 201)['data'];
        $order = $create();
        $waiting = $create();
        self::assertSame(3, $order['items'][0]['committed_quantity']);
        self::assertSame(0, $waiting['items'][0]['committed_quantity']);

        $moved = $this->call('PATCH', 'orders/'.$order['id'], [
            'edit_token' => $order['edit_token'],
            'location_id' => $to,
        ])['data'];
        self::assertSame(1, $moved['items'][0]['committed_quantity']);
        self::assertSame(3, $this->call('GET', 'orders/'.$waiting['id'])['data']['items'][0]['committed_quantity']);
    }

    public function testWarehouseBucketsFollowDemandReceiptsAndNegativeShipments(): void
    {
        [$p,$a] = $this->fixtures();
        $w = $this->call('POST', 'warehouses', ['name' => 'Buckets warehouse'], 201)['data']['id'];
        $other = $this->call('POST', 'warehouses', ['name' => 'Other buckets warehouse'], 201)['data']['id'];
        $this->call('PATCH', "locations/$a", ['warehouse_id' => $w]);
        $vendor = $this->call('POST', 'vendors', ['name' => 'Bucket vendor'], 201)['data']['id'];
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 3], 201);
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $vendor, 'warehouse_id' => $w, 'items' => [['product_id' => $p, 'quantity' => 10]]], 201)['data'];
        $order = $this->call('POST', 'orders', ['customer_name' => 'Backorder buyer', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 5]]], 201)['data'];
        $bucket = $this->call('GET', "products/$p/inventory")['data'][0];
        self::assertSame([10, 3, 0, 2, 3], array_map(static fn ($k) => $bucket[$k], ['quantityOnOrder', 'quantityOnHand', 'quantityAvailable', 'quantityBackOrdered', 'quantityCommitted']));
        self::assertSame($w, $bucket['warehouse_id']);
        $backorder = $this->call('GET', 'dashboard')['data']['backorderedInventory'];
        self::assertSame(-2, $backorder['data'][0]['available_quantity']);
        self::assertSame(0, $backorder['data'][0]['quantity_needed']);
        self::assertSame(10, $backorder['data'][0]['on_order_quantity']);
        $shipment = $this->fulfillOrder($order['id']);
        self::assertSame(-2, $this->call('GET', "products/$p")['data']['stock']);
        $bucket = $this->call('GET', "products/$p/inventory")['data'][0];
        self::assertSame(0, $bucket['quantityCommitted']);
        self::assertSame(2, $bucket['quantityBackOrdered']);
        self::assertSame(0, $bucket['quantityAvailable']);
        $receipt = $this->call('POST', 'purchase-orders/'.$po['id'].'/item-receipts', ['edit_token' => $po['edit_token'], 'request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'items' => [['id' => 1, 'quantity_to_receive' => 4]]], 201)['data'];
        $bucket = $this->call('GET', "products/$p/inventory")['data'][0];
        self::assertSame(6, $bucket['quantityOnOrder']);
        self::assertSame(2, $bucket['quantityOnHand']);
        self::assertSame(2, $bucket['quantityAvailable']);
        self::assertSame(0, $bucket['quantityBackOrdered']);
        $rows = $this->call('GET', "products/$p/warehouse-levels")['data'];
        self::assertSame(0, array_column($rows, null, 'warehouse_id')[$other]['quantityOnHand']);
        $this->call('PATCH', 'item-fulfillments/'.$shipment['id'], ['edit_token' => $shipment['edit_token'], 'request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'items' => [['id' => 1, 'quantity' => 3]]]);
        $bucket = $this->call('GET', "products/$p/inventory")['data'][0];
        self::assertSame(4, $bucket['quantityOnHand']);
        self::assertSame(2, $bucket['quantityCommitted']);
        self::assertSame(2, $bucket['quantityAvailable']);
        $product = $this->call('GET', "products/$p")['data'];
        self::assertSame(4, $product['quantityOnHand']);
        self::assertSame(2, $product['quantityCommitted']);
        self::assertCount(1, $product['warehouse_inventory']);
        $list = $this->call('GET', "products?warehouse_id=$w")['data'][0];
        self::assertSame(6, $list['quantityOnOrder']);
        self::assertSame(2, $list['quantityAvailable']);
    }

    public function testPurchaseOrderListUsesOrderDates(): void
    {
        [$product] = $this->fixtures();
        $supplier = $this->call('POST', 'vendors', ['name' => 'Order date vendor'], 201)['data']['id'];
        $orders = [];
        foreach (['2026-03-01', '2026-01-01', '2026-02-01'] as $date) {
            $orders[] = $this->call('POST', 'purchase-orders', [
                'supplier_id' => $supplier,
                'order_date' => $date,
                'items' => [['product_id' => $product, 'quantity' => 1]],
            ], 201)['data']['id'];
        }
        [$newest, $oldest, $middle] = $orders;
        self::assertSame([$newest, $middle, $oldest], array_column($this->call('GET', 'purchase-orders')['data'], 'id'));
        self::assertSame([$oldest, $middle, $newest], array_column($this->call('GET', 'purchase-orders?sort_by=order_date&sort_dir=asc')['data'], 'id'));
        $row = $this->call('GET', 'purchase-orders?per_page=1&page=2')['data'][0];
        self::assertSame($middle, $row['id']);
        self::assertSame('2026-02-01', $row['order_date']);
        self::assertSame([$middle], array_column($this->call('GET', 'purchase-orders?date_from=2026-02-01&date_to=2026-02-01')['data'], 'id'));
    }

    public function testSalesOrderListUsesOrderDatesAndSortsEveryDisplayedColumnBeforePagination(): void
    {
        [$p,$a] = $this->fixtures();
        $orders = [];
        foreach ([['2026-03-01', 'Zulu', 'Z-REF', '2.00', 'SORT-300'], ['2026-01-01', 'Alpha', 'A-REF', '10.00', 'SORT-100'], ['2026-02-01', 'Middle', 'M-REF', '3.00', 'SORT-200']] as [$date,$customer,$reference,$rate,$number]) {
            $orders[] = $this->call('POST', 'orders', ['order_date' => $date, 'customer_name' => $customer, 'channel_order_number' => $reference, 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 1, 'unit_price' => $rate]]], 201)['data'];
            self::getContainer()->get('doctrine')->getConnection()->update('inv_document', ['number' => $number], ['id' => $orders[array_key_last($orders)]['id']]);
        }
        self::getContainer()->get('doctrine')->getManager()->clear();
        [$newest,$oldest,$middle] = array_column($orders, 'id');
        $this->call('POST', "orders/$oldest/cancel");
        self::assertSame([$newest, $middle, $oldest], array_column($this->call('GET', 'orders')['data'], 'id'));
        foreach (['order_date' => [$oldest, $middle, $newest], 'customer_name' => [$oldest, $middle, $newest], 'channel_order_number' => [$oldest, $middle, $newest], 'number' => [$oldest, $middle, $newest], 'total' => [$newest, $middle, $oldest], 'status' => [$oldest, $newest, $middle]] as $field => $expected) {
            // Same-status ties use the same deterministic ID direction.
            self::assertSame($expected, array_column($this->call('GET', "orders?sort_by=$field&sort_dir=asc")['data'], 'id'), $field);
            self::assertSame(array_reverse($expected), array_column($this->call('GET', "orders?sort_by=$field&sort_dir=desc")['data'], 'id'), $field);
        }
        $row = $this->call('GET', 'orders?per_page=1&page=2')['data'][0];
        self::assertSame($middle, $row['id']);
        self::assertSame('2026-02-01', $row['order_date']);
        self::assertSame('M-REF', $row['channel_order_number']);
        self::assertSame('Middle', $row['customer_name']);
        self::assertSame([$middle], array_column($this->call('GET', 'orders?date_from=2026-02-01&date_to=2026-02-01')['data'], 'id'));
        $this->call('GET', 'orders?sort_by=unsupported', [], 422);
        $this->call('GET', 'orders?sort_by=order_date&sort_dir=invalid', [], 422);
    }

    public function testSalesOrderPasteValidatesItemsAndPricesWithoutChangingOrdersOrStock(): void
    {
        [$p,$a] = $this->fixtures();
        $other = $this->call('POST', 'products', ['sku' => 'SECOND-SALE', 'name' => 'Brick'], 201)['data']['id'];
        $this->call('POST', 'products', ['sku' => 'INACTIVE-SALE', 'name' => 'Inactive', 'is_active' => false], 201);
        $order = $this->call('POST', 'orders', ['customer_name' => 'Paste buyer', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 2, 'unit_price' => '1.25']]], 201)['data'];
        $order = $this->call('GET', 'orders/'.$order['id'])['data'];
        $rows = [['item' => ' part-1 ', 'quantity' => '3', 'rate' => '.1234567890'], ['item' => 'Brick', 'quantity' => '1', 'rate' => '.07'], ['item' => 'INACTIVE-SALE', 'quantity' => '0', 'rate' => '-1'], ['item' => 'MISSING', 'quantity' => '1.5', 'rate' => '1.12345678901']];
        $preview = $this->call('POST', 'orders/items/validate', ['rows' => $rows]);
        self::assertFalse($preview['valid']);
        self::assertSame($p, $preview['data'][0]['item']['id']);
        self::assertSame('0.1235', $preview['data'][0]['rate']);
        self::assertArrayHasKey('item', $preview['data'][1]['errors']);
        foreach (['item', 'quantity', 'rate'] as $key) {
            self::assertArrayHasKey($key, $preview['data'][2]['errors']);
        }
        self::assertSame($order, $this->call('GET', 'orders/'.$order['id'])['data']);
        self::assertSame(0, $this->call('GET', 'stock-movements')['meta']['total']);
        $rows[1]['product_id'] = $other;
        $corrected = $this->call('POST', 'orders/items/validate', ['rows' => array_slice($rows, 0, 2)]);
        self::assertTrue($corrected['valid']);
        self::assertSame($other, $corrected['data'][1]['item']['id']);
        self::assertSame('0.07', $corrected['data'][1]['rate']);
        $rows[0]['product_id'] = $other;
        self::assertFalse($this->call('POST', 'orders/items/validate', ['rows' => [$rows[0]]])['valid']);
        $this->call('POST', 'orders/items/validate', ['rows' => []], 422);
        $this->call('POST', 'orders/items/validate', ['rows' => [['item' => 'PART-1', 'quantity' => 1, 'rate' => '1']]], 422);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->call('POST', 'orders/items/validate', ['rows' => [$rows[0]]], 401);
    }

    public function testSalesOrderPasteResolvesMoreThanFiveHundredDistinctItems(): void
    {
        $db = self::getContainer()->get('doctrine')->getConnection();
        $rows = [];
        for ($start = 0; $start < 601; $start += 200) {
            $sql = $params = [];
            for ($i = $start; $i < min(601, $start + 200); ++$i) {
                $sku = 'SALES-PASTE-'.str_pad((string) $i, 4, '0', STR_PAD_LEFT);
                $sql[] = '(?,?,?,?,?,?,?,?,?)';
                $params = [...$params, $sku, $sku, '', '1.25', '0.50', 1, 0, '{}', date('Y-m-d H:i:s')];
                $rows[] = ['item' => $sku, 'quantity' => '2', 'rate' => '.0000500000'];
            }
            $db->executeStatement('INSERT INTO inv_product (sku,name,description,price,cost,is_active,min_stock,details,created_at) VALUES '.implode(',', $sql), $params);
        }
        $result = $this->call('POST', 'orders/items/validate', ['rows' => $rows]);
        self::assertTrue($result['valid']);
        self::assertCount(601, $result['data']);
        self::assertSame('SALES-PASTE-0600', $result['data'][600]['item']['sku']);
        self::assertSame('0.0001', $result['data'][600]['rate']);
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_document'));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_balance'));
    }

    public function testSalesOrdersAreNonPostingAndFulfillmentsSupportPickPackShipAndCorrections(): void
    {
        [$p,$location] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $location, 'quantity' => 10], 201);
        $order = $this->call('POST', 'orders', ['customer_name' => 'New workflow', 'location_id' => $location, 'items' => [['product_id' => $p, 'quantity' => 5, 'unit_price' => '.12345678']]], 201)['data'];
        $id = $order['id'];
        self::assertSame('pending_fulfillment', $order['status']);
        self::assertSame(10, $this->call('GET', "products/$p")['data']['stock']);
        $picked = $this->fulfillOrder($id, [['id' => 1, 'quantity' => 3]], 'picked');
        $fid = $picked['id'];
        self::assertSame('picked', $picked['status']);
        self::assertSame(10, $this->call('GET', "products/$p")['data']['stock']);
        $body = ['request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'edit_token' => $picked['edit_token'], 'status' => 'packed'];
        $packed = $this->call('PATCH', "item-fulfillments/$fid", $body)['data'];
        self::assertSame('packed', $packed['status']);
        self::assertSame(10, $this->call('GET', "products/$p")['data']['stock']);
        $ship = ['request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'edit_token' => $packed['edit_token'], 'status' => 'shipped'];
        $shipped = $this->call('PATCH', "item-fulfillments/$fid", $ship)['data'];
        self::assertSame(7, $this->call('GET', "products/$p")['data']['stock']);
        self::assertSame('partially_fulfilled', $this->call('GET', "orders/$id")['data']['status']);
        self::assertSame($shipped['id'], $this->call('PATCH', "item-fulfillments/$fid", $ship)['data']['id']);
        self::assertSame(7, $this->call('GET', "products/$p")['data']['stock']);
        $edit = ['request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'edit_token' => $shipped['edit_token'], 'items' => [['id' => 1, 'quantity' => 1]]];
        $corrected = $this->call('PATCH', "item-fulfillments/$fid", $edit)['data'];
        self::assertSame(9, $this->call('GET', "products/$p")['data']['stock']);
        $current = $this->call('GET', "orders/$id")['data'];
        self::assertSame(1, $current['items'][0]['shipped_quantity']);
        $this->call('PATCH', "orders/$id", ['edit_token' => $current['edit_token'], 'items' => [['id' => 1, 'quantity' => 3, 'unit_price' => '.234567']]]);
        self::assertSame('0.1235', $this->call('GET', "item-fulfillments/$fid")['data']['items'][0]['unit_rate']);
        $db = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame([], json_decode($db->fetchOne('SELECT items FROM inv_document WHERE id=?', [$id]), true));
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_movement WHERE item_fulfillment_line_id IS NOT NULL'));
        $this->call('PATCH', "orders/$id", ['items' => [['id' => 1, 'quantity' => 0]]], 422);
        $stale = $edit;
        $stale['request_id'] = \Symfony\Component\Uid\Uuid::v4()->toRfc4122();
        $this->call('PATCH', "item-fulfillments/$fid", $stale, 409);
    }

    public function testBatchAndSerialTrackingIsRetiredWithoutChangingHistoricalStock(): void
    {
        [$productId, $locationId] = $this->fixtures();
        $this->call('PATCH', "products/$productId", ['tracking' => 'serial'], 422);
        $this->call('GET', "products/$productId/serials", [], 404);
        $this->call('GET', 'trace-balances', [], 404);
        $this->call('POST', 'stock-adjustments', ['product_id' => $productId, 'location_id' => $locationId, 'quantity' => 2], 201);
        $em = self::getContainer()->get('doctrine')->getManager();
        $product = $em->find(\App\Entity\Inventory\Product::class, $productId);
        $location = $em->find(\App\Entity\Inventory\Location::class, $locationId);
        $product->details['tracking'] = 'serial';
        $serial = new \App\Entity\Inventory\ProductSerial();
        $serial->product = $product;
        $serial->serialNumber = 'HISTORIC';
        $serial->status = 'damaged';
        $trace = new \App\Entity\Inventory\TraceBalance();
        $trace->product = $product;
        $trace->location = $location;
        $trace->serial = $serial->serialNumber;
        $trace->quantity = 1;
        $em->persist($serial);
        $em->persist($trace);
        $em->flush();
        $db = $em->getConnection();
        $historic = $db->fetchAllAssociative('SELECT * FROM inv_trace_balance');
        self::assertArrayNotHasKey('tracking', $this->call('GET', "products/$productId")['data']['details']);
        self::assertSame(1, $this->call('GET', 'stock-balances')['data'][0]['available_quantity']);

        $body = ['customer_name' => 'Buyer', 'location_id' => $locationId];
        $this->call('POST', 'orders', $body + ['items' => [['product_id' => $productId, 'quantity' => 1, 'batch' => 'NEW']]], 422);
        $order = $this->call('POST', 'orders', $body + ['items' => [['product_id' => $productId, 'quantity' => 2]]], 201)['data'];
        $this->fulfillOrder($order['id'], null, 'shipped', 422);
        $this->fulfillOrder($order['id'], [['id' => 1, 'quantity' => 1]]);
        self::assertSame(1, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
        self::assertSame(0, $this->call('GET', 'stock-balances')['data'][0]['available_quantity']);
        self::assertSame($historic, $db->fetchAllAssociative('SELECT * FROM inv_trace_balance'));
    }

    public function testDeletingOneFulfillmentRestoresAvailableStockAndKeepsItsSibling(): void
    {
        [$product, $location] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $product, 'location_id' => $location, 'quantity' => 10], 201);
        $order = $this->call('POST', 'orders', ['customer_name' => 'Split order', 'location_id' => $location, 'items' => [['product_id' => $product, 'quantity' => 5]]], 201)['data'];
        $id = $order['id'];
        $first = $this->fulfillOrder($id, [['id' => 1, 'quantity' => 2]]);
        $sibling = $this->fulfillOrder($id, [['id' => 1, 'quantity' => 3]]);
        $path = 'item-fulfillments/'.$first['id'];
        $body = ['request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'edit_token' => $first['edit_token'], 'status' => 'voided'];
        $this->call('PATCH', $path, $body, 409);
        $body['edit_token'] = $this->call('GET', $path)['data']['edit_token'];
        self::assertSame('voided', $this->call('PATCH', $path, $body)['data']['status']);
        $this->call('PATCH', $path, $body);

        self::assertSame([$sibling['id']], array_column($this->call('GET', "orders/$id/item-fulfillments")['data'], 'id'));
        self::assertSame([$first['id']], array_column($this->call('GET', "orders/$id/item-fulfillments?status=voided")['data'], 'id'));
        $current = $this->call('GET', "orders/$id")['data'];
        self::assertSame('partially_fulfilled', $current['status']);
        self::assertSame(3, $current['items'][0]['shipped_quantity']);
        self::assertSame(7, $this->call('GET', "products/$product")['data']['quantityAvailable']);

        $this->fulfillOrder($id, [['id' => 1, 'quantity' => 2]], 'picked');
        self::assertSame(5, $this->call('GET', "products/$product")['data']['quantityAvailable']);
    }

    public function testFulfillmentReservationsReleaseOnVoidWithoutPosting(): void
    {
        [$p,$a,$b] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 2], 201);
        $o = $this->call('POST', 'orders', ['customer_name' => 'Held serial', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 1]]], 201)['data'];
        $f = $this->fulfillOrder($o['id'], null, 'picked');
        self::assertSame(1, $this->call('GET', 'stock-balances')['data'][0]['available_quantity']);
        $other = $this->call('POST', 'orders', ['customer_name' => 'Competing', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 2]]], 201)['data'];
        $this->fulfillOrder($other['id'], [['id' => 1, 'quantity' => 2]], 'picked', 422);
        $this->call('POST', 'orders/'.$o['id'].'/cancel', [], 422);
        $this->call('PATCH', 'item-fulfillments/'.$f['id'], ['edit_token' => $f['edit_token'], 'request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'items' => []]);
        self::assertSame(2, $this->call('GET', "products/$p")['data']['stock']);
        self::assertSame(1, $this->call('GET', 'stock-movements')['meta']['total']);
        self::assertSame(0, $this->call('GET', 'stock-balances')['data'][0]['available_quantity']);
        self::assertSame(2, $this->call('GET', 'orders/'.$other['id'])['data']['items'][0]['committed_quantity']);
        $this->fulfillOrder($other['id'], [['id' => 1, 'quantity' => 1]]);
        self::assertSame(1, $this->call('GET', "products/$p")['data']['stock']);
    }

    public function testFulfillmentLineRestrictionsPackagesAndRequestValidation(): void
    {
        [$p,$a] = $this->fixtures();
        $o = $this->call('POST', 'orders', ['customer_name' => 'Protected lines', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 4], ['product_id' => $p, 'quantity' => 1]]], 201)['data'];
        $id = $o['id'];
        $f = $this->fulfillOrder($id, [['id' => 1, 'quantity' => 3], ['id' => 2, 'quantity' => 1]]);
        $this->call('PATCH', "orders/$id", ['items' => [['id' => 2, 'quantity' => 1]]], 422);
        $this->call('PATCH', "orders/$id", ['items' => [['id' => 1, 'quantity' => 2], ['id' => 2, 'quantity' => 1]]], 422);
        $db = self::getContainer()->get('doctrine')->getConnection();
        $db->update('inv_sales_order_line', ['tracking_details' => '{"historical_restocked_quantity":2}'], ['sales_order_id' => $id, 'line_key' => 1]);
        self::getContainer()->get('doctrine')->getManager()->clear();
        $fulfillmentPath = 'item-fulfillments/'.$f['id'];
        $this->call('PATCH', $fulfillmentPath, [
            'edit_token' => $this->call('GET', $fulfillmentPath)['data']['edit_token'],
            'request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(),
            'status' => 'voided',
        ], 422);
        self::assertSame('shipped', $this->call('GET', $fulfillmentPath)['data']['status']);
        $body = ['edit_token' => $this->call('GET', 'item-fulfillments/'.$f['id'])['data']['edit_token'], 'request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'items' => [['id' => 1, 'quantity' => 1], ['id' => 2, 'quantity' => 1]]];
        $this->call('PATCH', 'item-fulfillments/'.$f['id'], $body, 422);
        $body['items'][0]['quantity'] = 2;
        $body['packages'] = [['tracking_number' => 'PKG-1', 'weight' => '.1234567890']];
        $edited = $this->call('PATCH', 'item-fulfillments/'.$f['id'], $body)['data'];
        self::assertSame('0.1235', $edited['packages'][0]['weight']);
        self::assertSame($edited['id'], $this->call('PATCH', 'item-fulfillments/'.$f['id'], $body)['data']['id']);
        $body['items'][0]['quantity'] = 3;
        $this->call('PATCH', 'item-fulfillments/'.$f['id'], $body, 409);
        $body['request_id'] = \Symfony\Component\Uid\Uuid::v4()->toRfc4122();
        $body['edit_token'] = $edited['edit_token'];
        $body['packages'][0]['tracking_number'] = 'PKG-2';
        $body['items'][0]['quantity'] = 2;
        $editedAgain = $this->call('PATCH', 'item-fulfillments/'.$f['id'], $body)['data'];
        self::assertSame($edited['packages'][0]['id'], $editedAgain['packages'][0]['id']);
        self::assertSame('PKG-2', $editedAgain['tracking_number']);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->call('GET', 'item-fulfillments/'.$f['id'], [], 401);
        $this->call('GET', "products/$p/inventory", [], 401);
    }

    public function testPickedDuplicateProductLinesCanShipTogetherWithoutDoubleReservation(): void
    {
        [$p,$a] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 4], 201);
        $o = $this->call('POST', 'orders', ['customer_name' => 'Repeated item', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 2], ['product_id' => $p, 'quantity' => 2]]], 201)['data'];
        $f = $this->fulfillOrder($o['id'], null, 'picked');
        self::assertSame(0, $this->call('GET', 'stock-balances')['data'][0]['available_quantity']);
        $this->call('PATCH', 'item-fulfillments/'.$f['id'], ['edit_token' => $f['edit_token'], 'request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'status' => 'shipped']);
        self::assertSame(0, $this->call('GET', "products/$p")['data']['stock']);
        self::assertSame('fulfilled', $this->call('GET', 'orders/'.$o['id'])['data']['status']);
    }

    private function receiptFixture(): array
    {
        [$p] = $this->fixtures();
        $other = $this->call('POST', 'products', ['sku' => 'PART-2', 'name' => 'Second brick'], 201)['data']['id'];
        $vendor = $this->call('POST', 'vendors', ['name' => 'Receipt correction vendor'], 201)['data']['id'];
        $warehouse = $this->call('POST', 'warehouses', ['name' => 'Receipt correction warehouse'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $vendor, 'warehouse_id' => $warehouse, 'items' => [['product_id' => $p, 'quantity' => 5, 'unit_cost' => '0.1235'], ['product_id' => $other, 'quantity' => 3, 'unit_cost' => '0.8765']]], 201)['data'];
        $receipt = $this->call('POST', 'purchase-orders/'.$po['id'].'/item-receipts', ['request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'edit_token' => $po['edit_token'], 'items' => [['id' => 1, 'quantity_to_receive' => 5], ['id' => 2, 'quantity_to_receive' => 3]]], 201)['data'];

        return [$p, $other, $warehouse, $po, $receipt];
    }

    private function receiptCorrection(array $receipt, array $items): array
    {
        return ['items' => $items, 'edit_token' => $receipt['edit_token'], 'request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122()];
    }

    public function testReceiptCorrectionsAdjustStockCountersAndUnlockPoQuantityAndRateEdits(): void
    {
        [$p, $other, $warehouse, $po, $receipt] = $this->receiptFixture();
        $poId = $po['id'];
        $id = $receipt['id'];
        self::assertSame('received', $this->call('GET', "purchase-orders/$poId")['data']['status']);
        $body = $this->receiptCorrection($receipt, [['id' => 1, 'quantity_to_receive' => 2]]);
        $edited = $this->call('PATCH', "item-receipts/$id", $body)['data'];
        self::assertSame(1, $edited['revision']);
        self::assertCount(1, $edited['items']);
        self::assertSame(2, $edited['total_quantity']);
        self::assertSame(8, array_sum(array_column($edited['history'][0]['before'], 'quantity_to_receive')));
        $current = $this->call('GET', "purchase-orders/$poId")['data'];
        self::assertSame([2, 0], array_column($current['items'], 'received_quantity'));
        self::assertSame('partially_received', $current['status']);
        self::assertNotSame($po['edit_token'], $current['edit_token']);
        self::assertSame(2, $this->call('GET', "products/$p")['data']['stock']);
        self::assertSame(0, $this->call('GET', "products/$other")['data']['stock']);
        self::assertSame($edited['items'], array_map(static fn ($line) => $line + ['po_quantity' => 5, 'other_received_quantity' => 0], $current['details']['receipts'][0]['items']));
        self::assertSame($edited['edit_token'], $this->call('PATCH', "item-receipts/$id", $body)['data']['edit_token']);
        self::assertSame(4, $this->call('GET', 'stock-movements')['meta']['total']);
        $bad = $body;
        $bad['items'][0]['quantity_to_receive'] = 1;
        $this->call('PATCH', "item-receipts/$id", $bad, 409);
        $stale = $this->receiptCorrection($receipt, [['id' => 1, 'quantity_to_receive' => 1]]);
        $this->call('PATCH', "item-receipts/$id", $stale, 409);
        $current = $this->call('PATCH', "purchase-orders/$poId", ['edit_token' => $current['edit_token'], 'items' => [['id' => 1, 'quantity' => 4, 'unit_cost' => '.3333333333'], ['id' => 2]]])['data'];
        self::assertSame('0.3333', $current['items'][0]['unit_price']);
        self::assertSame(4, $current['items'][0]['quantity']);
        self::assertSame('0.1235', $this->call('GET', "item-receipts/$id")['data']['items'][0]['unit_cost']);
        $this->call('PATCH', "purchase-orders/$poId", ['edit_token' => $current['edit_token'], 'items' => [['id' => 2]]], 422);
        $this->call('PATCH', "purchase-orders/$poId", ['edit_token' => $current['edit_token'], 'items' => [['id' => 1, 'quantity' => 1], ['id' => 2]]], 422);
        $this->call('PATCH', "purchase-orders/$poId", ['edit_token' => $current['edit_token'], 'items' => [['id' => 1, 'product_id' => $other], ['id' => 2]]], 422);
    }

    public function testRemovingAllReceiptRowsVoidsTheReceiptAndReopensItsPurchaseOrder(): void
    {
        [$p, $other, , $po, $receipt] = $this->receiptFixture();
        $poId = $po['id'];
        $id = $receipt['id'];
        $this->call('POST', "purchase-orders/$poId/close");
        $receipt = $this->call('GET', "item-receipts/$id")['data'];
        $body = $this->receiptCorrection($receipt, []);
        $edited = $this->call('PATCH', "item-receipts/$id", $body)['data'];
        self::assertSame('voided', $edited['status']);
        self::assertSame([], $edited['items']);
        self::assertFalse($edited['can_edit']);
        self::assertSame(0, $edited['total_quantity']);
        self::assertSame(1, $this->call('GET', "purchase-orders/$poId/item-receipts")['meta']['total']);
        $current = $this->call('GET', "purchase-orders/$poId")['data'];
        self::assertSame('pending_receipt', $current['status']);
        self::assertSame([0, 0], array_column($current['items'], 'received_quantity'));
        self::assertEmpty(array_filter($current['items'], static fn ($line) => !empty($line['closed'])));
        self::assertSame(0, $this->call('GET', "products/$p")['data']['stock']);
        self::assertSame(0, $this->call('GET', "products/$other")['data']['stock']);
        self::assertSame('voided', $this->call('PATCH', "item-receipts/$id", $body)['data']['status']);
        self::assertSame(4, $this->call('GET', 'stock-movements')['meta']['total']);
    }

    public function testReceiptCorrectionsRespectOtherReceiptsAndOverReceiptConfirmation(): void
    {
        [$p, , , $po, $first] = $this->receiptFixture();
        $poId = $po['id'];
        $id = $first['id'];
        $current = $this->call('GET', "purchase-orders/$poId")['data'];
        $current = $this->call('PATCH', "purchase-orders/$poId", ['edit_token' => $current['edit_token'], 'items' => [['id' => 1, 'quantity' => 8, 'unit_cost' => '0.1235'], ['id' => 2]]])['data'];
        $second = $this->call('POST', "purchase-orders/$poId/item-receipts", ['request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'edit_token' => $current['edit_token'], 'items' => [['id' => 1, 'quantity_to_receive' => 3]]], 201)['data'];
        $first = $this->call('GET', "item-receipts/$id")['data'];
        self::assertSame(3, $first['items'][0]['other_received_quantity']);
        $body = $this->receiptCorrection($first, [['id' => 1, 'quantity_to_receive' => 6], ['id' => 2, 'quantity_to_receive' => 3]]);
        $this->call('PATCH', "item-receipts/$id", $body, 422);
        $body['confirm_over_receipt'] = true;
        $edited = $this->call('PATCH', "item-receipts/$id", $body)['data'];
        self::assertSame(9, $this->call('GET', "products/$p")['data']['stock']);
        self::assertTrue($edited['history'][0]['over_receipt_confirmed']);
        $fresh = $this->call('GET', 'item-receipts/'.$second['id'])['data'];
        $this->call('PATCH', 'item-receipts/'.$second['id'], $this->receiptCorrection($fresh, []));
        self::assertSame(6, $this->call('GET', "products/$p")['data']['stock']);
        self::assertSame([6, 3], array_column($this->call('GET', "purchase-orders/$poId")['data']['items'], 'received_quantity'));
    }

    public function testReceiptCorrectionsRollBackIfStockIsUnavailableAndRejectIdentityChanges(): void
    {
        [$p, $other, $location, $po, $receipt] = $this->receiptFixture();
        $consumed = $this->call('POST', 'location-orders', ['customer_name' => 'Consumed receipt', 'stock_location_id' => $location, 'items' => [['product_id' => $other, 'quantity' => 3]]], 201)['data']['id'];
        $this->fulfillOrder($consumed);
        $id = $receipt['id'];
        $before = $this->call('GET', 'stock-movements')['meta']['total'];
        $this->call('PATCH', "item-receipts/$id", $this->receiptCorrection($receipt, []), 422);
        self::assertSame($before, $this->call('GET', 'stock-movements')['meta']['total']);
        self::assertSame(5, $this->call('GET', "products/$p")['data']['stock']);
        self::assertSame(0, $this->call('GET', "item-receipts/$id")['data']['revision']);
        self::assertSame([5, 3], array_column($this->call('GET', 'purchase-orders/'.$po['id'])['data']['items'], 'received_quantity'));
        $this->call('PATCH', "item-receipts/$id", $this->receiptCorrection($receipt, [['id' => 99999, 'quantity_to_receive' => 1]]), 422);
        $this->call('PATCH', "item-receipts/$id", $this->receiptCorrection($receipt, [['id' => 1, 'quantity_to_receive' => 1], ['id' => 1, 'quantity_to_receive' => 2]]), 422);
        $bad = $this->receiptCorrection($receipt, [['id' => 1, 'quantity_to_receive' => -1]]);
        $this->call('PATCH', "item-receipts/$id", $bad, 422);
        $bad['items'] = [['id' => 1, 'quantity_to_receive' => 1, 'product_id' => $other]];
        $this->call('PATCH', "item-receipts/$id", $bad, 422);
    }

    public function testReceiptCorrectionsCannotReverseReservedStockAndRequireAuthentication(): void
    {
        [$p, , , , $receipt] = $this->receiptFixture();
        $destination = $this->call('POST', 'locations', ['name' => 'Reserved destination', 'code' => 'RESERVED-DEST'], 201)['data']['id'];
        $postingPoint = (int) self::getContainer()->get('doctrine')->getConnection()->fetchOne('SELECT location_id FROM inv_movement WHERE item_receipt_id = ? LIMIT 1', [$receipt['id']]);
        $transfer = $this->call('POST', 'stock-transfers', ['from_location_id' => $postingPoint, 'to_location_id' => $destination, 'items' => [['product_id' => $p, 'quantity' => 5]]], 201)['data']['id'];
        $this->call('POST', "stock-transfers/$transfer/prepare");
        $body = $this->receiptCorrection($receipt, [['id' => 1, 'quantity_to_receive' => 4], ['id' => 2, 'quantity_to_receive' => 3]]);
        $id = $receipt['id'];
        $this->call('PATCH', "item-receipts/$id", $body, 422);
        self::assertSame(5, $this->call('GET', "products/$p")['data']['stock']);
        self::assertSame(0, $this->call('GET', "item-receipts/$id")['data']['revision']);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->call('PATCH', "item-receipts/$id", $body, 401);
    }

    public function testLegacyReceiptCorrectionPreservesHistoryAndLinksItsReversals(): void
    {
        [$p, $other, , $po, $receipt] = $this->receiptFixture();
        $em = self::getContainer()->get('doctrine')->getManager();
        $legacy = $em->find(\App\Entity\Inventory\ItemReceipt::class, $receipt['id']);
        $legacy->number = 'IR-LEGACY-'.$po['id'].'-1';
        $legacy->details['legacy'] = true;
        $legacy->items[0]['unit_cost'] = null;
        $source = $legacy->purchaseOrder;
        unset($source->details['receipts'][0]['receipt_id']);
        $em->flush();
        $em->clear();
        $id = $receipt['id'];
        $fresh = $this->call('GET', "item-receipts/$id")['data'];
        self::assertTrue($fresh['legacy']);
        $edited = $this->call('PATCH', "item-receipts/$id", $this->receiptCorrection($fresh, [['id' => 1, 'quantity_to_receive' => 4]]))['data'];
        self::assertNull($edited['items'][0]['unit_cost']);
        self::assertSame(4, $this->call('GET', "products/$p")['data']['stock']);
        self::assertSame(0, $this->call('GET', "products/$other")['data']['stock']);
        $source = $this->call('GET', 'purchase-orders/'.$po['id'])['data'];
        self::assertCount(1, $source['details']['receipts']);
        self::assertSame($id, $source['details']['receipts'][0]['receipt_id']);
        self::assertSame([4, 0], array_column($source['items'], 'received_quantity'));
        foreach ($this->call('GET', 'stock-movements')['data'] as $movement) {
            self::assertSame($id, $movement['item_receipt_id']);
        }
    }

    public function testSalesChannelsAreConfigurableRecordsThatCanBeDeactivated(): void
    {
        [$p, $a] = $this->fixtures();
        $amazon = $this->call('POST', 'sales-channels', ['name' => ' Amazon '], 201)['data'];
        self::assertSame('Amazon', $amazon['name']);
        self::assertTrue($amazon['is_active']);
        self::assertTrue($amazon['is_selectable']);
        $bricklink = $this->call('POST', 'sales-channels', ['name' => 'BrickLink'], 201)['data']['id'];
        $ebay = $this->call('POST', 'sales-channels', ['name' => 'eBay'], 201)['data']['id'];
        $this->call('POST', 'sales-channels', ['name' => 'amazon'], 409);
        $this->call('POST', 'sales-channels', ['name' => '  '], 422);
        $this->call('POST', 'sales-channels', ['name' => 'Etsy', 'email' => 'x@example.com'], 422);
        $this->call('PATCH', "sales-channels/$bricklink", ['name' => 'AMAZON'], 409);
        self::assertSame('BrickLink', $this->call('PATCH', "sales-channels/$bricklink", ['name' => 'BrickLink'])['data']['name']);

        $this->call('PATCH', "sales-channels/$ebay", ['is_active' => false]);
        $selectable = array_column($this->call('GET', 'sales-channels?selectable=true&sort_by=name&sort_dir=asc')['data'], 'name');
        self::assertSame(['Amazon', 'BrickLink'], $selectable);
        self::assertSame(['eBay'], array_column($this->call('GET', 'sales-channels?is_active=false')['data'], 'name'));
        self::assertSame(['BrickLink'], array_column($this->call('GET', 'sales-channels?search=brick')['data'], 'name'));
        self::assertFalse($this->call('GET', "sales-channels/$ebay")['data']['is_selectable']);

        $this->call('POST', 'orders', ['sales_channel_id' => $amazon['id'], 'customer_name' => 'Buyer', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 1]]], 201);
        $this->call('DELETE', 'sales-channels/'.$amazon['id'], [], 422);
        $this->call('DELETE', "sales-channels/$ebay", [], 204);
    }

    public function testSalesOrdersRequireAChannelAndKeepCustomerDetailsOnTheOrderOnly(): void
    {
        [$p, $a] = $this->fixtures();
        $db = self::getContainer()->get('doctrine')->getConnection();
        $amazon = $this->call('POST', 'sales-channels', ['name' => 'Amazon'], 201)['data']['id'];
        $retired = $this->call('POST', 'sales-channels', ['name' => 'Retired'], 201)['data']['id'];
        $this->call('PATCH', "sales-channels/$retired", ['is_active' => false]);
        $body = ['customer_name' => 'Ada Buyer', 'customer_email' => 'ada@example.com', 'customer_address' => "1 Brick Lane\nSpringfield", 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 2]]];

        $this->client->jsonRequest('POST', '/api/v1/orders', $body);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Choose a sales channel.', $this->client->getResponse()->getContent());
        $this->call('POST', 'orders', ['sales_channel_id' => 999999] + $body, 404);
        $this->call('POST', 'orders', ['sales_channel_id' => $retired] + $body, 422);
        $this->call('POST', 'orders', ['sales_channel_id' => $amazon, 'customer_id' => 1] + $body, 422);
        $this->call('POST', 'orders', ['sales_channel_id' => $amazon, 'customer_name' => ' '] + $body, 422);
        $this->call('POST', 'orders', ['sales_channel_id' => $amazon, 'customer_name' => str_repeat('x', 256)] + $body, 422);

        $order = $this->call('POST', 'orders', ['sales_channel_id' => $amazon, 'channel_order_number' => '114-0000001-0000001'] + $body, 201)['data'];
        self::assertSame($amazon, $order['sales_channel_id']);
        self::assertSame('Amazon', $order['sales_channel']);
        self::assertSame('114-0000001-0000001', $order['channel_order_number']);
        self::assertStringStartsWith('OR-', $order['number']);
        self::assertNotSame($order['channel_order_number'], $order['number']);
        self::assertSame('Ada Buyer', $order['customer_name']);
        self::assertSame('ada@example.com', $order['customer_email']);
        self::assertSame("1 Brick Lane\nSpringfield", $order['customer_address']);
        self::assertArrayNotHasKey('customer_id', $order);
        $header = $db->fetchAssociative('SELECT * FROM inv_sales_order WHERE document_id = ?', [$order['id']]);
        self::assertArrayNotHasKey('customer_id', $header);
        self::assertSame(['Ada Buyer', 'ada@example.com', "1 Brick Lane\nSpringfield", '114-0000001-0000001'], [$header['customer_name'], $header['customer_email'], $header['customer_address'], $header['channel_order_number']]);

        $edited = $this->call('PATCH', 'orders/'.$order['id'], ['customer_name' => 'Ada B. Buyer', 'customer_email' => 'new@example.com', 'customer_address' => '2 Brick Lane', 'channel_order_number' => '114-0000001-0000002'])['data'];
        self::assertSame(['Ada B. Buyer', 'new@example.com', '2 Brick Lane', '114-0000001-0000002'], [$edited['customer_name'], $edited['customer_email'], $edited['customer_address'], $edited['channel_order_number']]);
        $this->call('PATCH', 'orders/'.$order['id'], ['customer_id' => 1], 422);
        $this->call('PATCH', 'orders/'.$order['id'], ['customer_name' => ''], 422);
        $reloaded = $this->call('GET', 'orders/'.$order['id'])['data'];
        self::assertSame('Ada B. Buyer', $reloaded['customer_name']);
        self::assertSame('Amazon', $reloaded['sales_channel']);
    }

    public function testChannelOrderNumbersAreUniquePerChannelAndBlankNumbersAreAllowed(): void
    {
        [$p, $a] = $this->fixtures();
        $amazon = $this->call('POST', 'sales-channels', ['name' => 'Amazon'], 201)['data']['id'];
        $bricklink = $this->call('POST', 'sales-channels', ['name' => 'BrickLink'], 201)['data']['id'];
        $order = fn (int $channel, ?string $number, int $expected = 201) => $this->call('POST', 'orders', array_filter(['sales_channel_id' => $channel, 'channel_order_number' => $number], static fn ($v) => null !== $v) + ['customer_name' => 'Buyer', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 1]]], $expected)['data'] ?? [];

        $first = $order($amazon, ' 123-ABC ');
        self::assertSame('123-ABC', $first['channel_order_number']);
        $this->client->jsonRequest('POST', '/api/v1/orders', ['sales_channel_id' => $amazon, 'channel_order_number' => '123-abc', 'customer_name' => 'Buyer', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 1]]]);
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString($first['number'], $this->client->getResponse()->getContent());
        $other = $order($bricklink, '123-ABC');
        $blankA = $order($amazon, '');
        $blankB = $order($amazon, '   ');
        $missing = $order($amazon, null);
        self::assertNull($blankA['channel_order_number']);
        self::assertNull($blankB['channel_order_number']);
        self::assertNull($missing['channel_order_number']);
        $order($amazon, str_repeat('9', 256), 422);

        $this->call('PATCH', 'orders/'.$blankA['id'], ['channel_order_number' => '123-ABC'], 409);
        $this->call('PATCH', 'orders/'.$other['id'], ['sales_channel_id' => $amazon], 409);
        $this->call('PATCH', 'orders/'.$first['id'], ['channel_order_number' => '123-ABC']);
        self::assertNull($this->call('PATCH', 'orders/'.$first['id'], ['channel_order_number' => ''])['data']['channel_order_number']);
        self::assertSame('123-ABC', $this->call('PATCH', 'orders/'.$blankA['id'], ['channel_order_number' => '123-ABC'])['data']['channel_order_number']);

        self::assertSame([$blankA['id']], array_column($this->call('GET', 'orders?search=123-abc&sales_channel_id='.$amazon)['data'], 'id'));
        self::assertSame([$other['id']], array_column($this->call('GET', "orders?sales_channel_id=$bricklink")['data'], 'id'));
        $sorted = $this->call('GET', 'orders?sort_by=sales_channel&sort_dir=desc&per_page=1')['data'][0];
        self::assertSame('BrickLink', $sorted['sales_channel']);
        $this->call('GET', 'orders?sort_by=channel_order_number&sort_dir=asc');

        $this->call('PATCH', "sales-channels/$bricklink", ['is_active' => false]);
        $kept = $this->call('PATCH', 'orders/'.$other['id'], ['customer_name' => 'Updated buyer'])['data'];
        self::assertSame($bricklink, $kept['sales_channel_id']);
        self::assertSame('123-XYZ', $this->call('PATCH', 'orders/'.$other['id'], ['sales_channel_id' => $bricklink, 'channel_order_number' => '123-XYZ'])['data']['channel_order_number']);
        $this->call('PATCH', 'orders/'.$missing['id'], ['sales_channel_id' => $bricklink], 422);

        $db = self::getContainer()->get('doctrine')->getConnection();
        $this->expectException(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);
        $db->executeStatement('UPDATE inv_sales_order SET channel_order_key = (SELECT channel_order_key FROM inv_sales_order WHERE document_id = ?) WHERE document_id = ?', [$blankA['id'], $missing['id']]);
    }

    public function testLegacyOrdersWithoutAChannelStayEditableAndFulfillable(): void
    {
        [$product, $location] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $product, 'location_id' => $location, 'quantity' => 2], 201);
        $id = $this->call('POST', 'orders', [
            'customer_name' => 'Legacy buyer', 'customer_address' => '9 Brick Road',
            'location_id' => $location, 'items' => [['product_id' => $product, 'quantity' => 2]],
        ], 201)['data']['id'];
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->getConnection()->update('inv_sales_order', ['sales_channel_id' => null], ['document_id' => $id]);
        $em->clear();

        self::assertNull($this->call('GET', "orders/$id")['data']['sales_channel_id']);
        $this->call('PATCH', "orders/$id", ['customer_name' => 'Updated legacy buyer']);
        $this->call('PATCH', "orders/$id", ['channel_order_number' => 'LEGACY-1'], 422);
        $fulfillment = $this->fulfillOrder($id);
        self::assertSame('Updated legacy buyer', $fulfillment['customer']);
        self::assertSame('fulfilled', $this->call('GET', "orders/$id")['data']['status']);
        self::assertStringContainsString('9 Brick Road', self::getContainer()->get(\App\Inventory\Fulfillment::class)->html($id, 1));
    }

    public function testFulfillmentShippingAndDocumentsUseTheOrderSnapshotAndChannel(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 10], 201);
        $channel = $this->call('POST', 'sales-channels', ['name' => 'eBay'], 201)['data']['id'];
        $order = $this->call('POST', 'orders', ['sales_channel_id' => $channel, 'channel_order_number' => 'EB-77', 'customer_name' => 'Snapshot Name', 'customer_email' => 'snapshot@example.com', 'customer_address' => 'Snapshot Street', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 3]]], 201)['data']['id'];

        $queue = $this->call('GET', 'orders/fulfillment-queue?search=eb-77')['data'];
        self::assertSame([['eBay', 'EB-77', 'Snapshot Name']], array_map(static fn ($r) => [$r['sales_channel'], $r['channel_order_number'], $r['customer']], $queue));
        $draft = $this->call('GET', "orders/$order/fulfillment-draft")['data'];
        self::assertSame(['Snapshot Name', 'Snapshot Street', 'eBay', 'EB-77'], [$draft['customer'], $draft['customer_address'], $draft['sales_channel'], $draft['channel_order_number']]);
        $shipment = $this->fulfillOrder($order, [['id' => 1, 'quantity' => 2]]);
        self::assertSame(['Snapshot Name', 'eBay', 'EB-77'], [$shipment['customer'], $shipment['sales_channel'], $shipment['channel_order_number']]);
        self::assertSame('partially_fulfilled', $this->call('GET', "orders/$order")['data']['status']);
        self::assertSame([$shipment['id']], array_column($this->call('GET', 'item-fulfillments?search=EB-77')['data'], 'id'));
        $this->call('PATCH', "orders/$order", ['customer_name' => 'Changed after shipping'], 422);
        self::assertSame('EB-77-A', $this->call('PATCH', "orders/$order", ['channel_order_number' => 'EB-77-A'])['data']['channel_order_number']);

        $fulfillment = self::getContainer()->get(\App\Inventory\Fulfillment::class);
        foreach ([$fulfillment->html($order), $fulfillment->html($order, 1)] as $html) {
            self::assertStringContainsString('eBay · Channel order # EB-77-A', $html);
            self::assertStringContainsString('Snapshot Name', $html);
            self::assertStringContainsString('Snapshot Street', $html);
            self::assertStringNotContainsString('Record', $html);
        }
        $this->client->request('GET', "/api/v1/orders/$order/document");
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('%PDF-', $this->client->getResponse()->getContent());
        $this->call('POST', "orders/$order/email-invoice", [], 404);
        $this->call('POST', "orders/$order/email", [], 404);
        self::assertQueuedEmailCount(0);
    }

    private function call(string $method, string $path, array $body = [], int $expected = 200): array
    {
        // Fixtures supply references; requirement/rejection tests use explicit bad values or raw HTTP.
        if ('PATCH' === $method && preg_match('~^orders/(\d+)$~', $path, $match) && !array_key_exists('edit_token', $body)) {
            $body['edit_token'] = $this->call('GET', 'orders/'.$match[1])['data']['edit_token'];
        }
        if ('POST' === $method && in_array($path, ['orders', 'location-orders'], true) && !array_key_exists('sales_channel_id', $body)) {
            $body['sales_channel_id'] = $this->fixtureChannel ??= $this->call('POST', 'sales-channels', ['name' => 'Fixture channel'], 201)['data']['id'];
        }
        if ('POST' === $method && 'purchase-orders' === $path && 201 === $expected && !array_key_exists('vendor_number', $body)) {
            $body['vendor_number'] = 'FIXTURE-'.bin2hex(random_bytes(6));
        }
        if ('POST' === $method && 'replenishment/drafts' === $path && 201 === $expected && !isset($body['vendor_numbers'])) {
            $body['vendor_numbers'] = [];
            $rows = self::getContainer()->get(\App\Inventory\ReplenishmentService::class)->suggestions(false, false);
            foreach ($rows as $row) {
                if (in_array($row['id'], $body['product_ids'], true) && $row['supplier_id']) {
                    $body['vendor_numbers'][$row['supplier_id'].':'.$row['currency']] = 'REORDER-'.($body['request_id'] ?? 'test').'-'.$row['supplier_id'].'-'.$row['currency'];
                }
            }
        }
        $this->client->jsonRequest($method, '/api/v1/'.$path, $body);
        self::assertResponseStatusCodeSame($expected, $this->client->getResponse()->getContent());

        return json_decode($this->client->getResponse()->getContent(), true) ?? [];
    }

    private function fixtures(): array
    {
        $p = $this->call('POST', 'products', ['sku' => 'PART-1', 'name' => 'Brick', 'price' => '1.25'], 201)['data']['id'];
        $a = $this->call('POST', 'locations', ['name' => 'A', 'code' => 'A'], 201)['data']['id'];
        $b = $this->call('POST', 'locations', ['name' => 'B', 'code' => 'B'], 201)['data']['id'];

        return [$p, $a, $b];
    }

    public function testProductRelatedRecordsMatchTransactionLinesAcrossPages(): void
    {
        [$product, $from, $to] = $this->fixtures();
        $other = $this->call('POST', 'products', ['sku' => 'OTHER', 'name' => 'Other item'], 201)['data']['id'];
        $vendor = $this->call('POST', 'vendors', ['name' => 'Related records vendor'], 201)['data']['id'];
        $warehouse = $this->call('POST', 'warehouses', ['name' => 'Related records warehouse'], 201)['data']['id'];
        $line = ['product_id' => $product, 'quantity' => 1];
        $adjustment = $this->call('POST', 'stock-adjustments', ['product_id' => $product, 'location_id' => $from, 'quantity' => 10], 201)['data'];
        $order = $this->call('POST', 'orders', ['customer_name' => 'Buyer', 'location_id' => $from, 'items' => [$line, $line]], 201)['data'];
        $fulfillment = $this->fulfillOrder($order['id']);
        $purchase = $this->call('POST', 'purchase-orders', ['supplier_id' => $vendor, 'warehouse_id' => $warehouse, 'items' => [$line, ['product_id' => $other, 'quantity' => 1]]], 201)['data'];
        $receipt = $this->call('POST', "purchase-orders/{$purchase['id']}/item-receipts", [
            'request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(),
            'edit_token' => $purchase['edit_token'],
            'items' => [['id' => 1, 'quantity_to_receive' => 1]],
        ], 201)['data'];
        $count = $this->call('POST', 'stock-audits', ['location_id' => $from, 'items' => [$line]], 201)['data'];
        $transfer = $this->call('POST', 'stock-transfers', ['from_location_id' => $from, 'to_location_id' => $to, 'items' => [$line]], 201)['data'];

        $path = "products/$product/related-records";
        $first = $this->call('GET', "$path?per_page=4");
        $second = $this->call('GET', "$path?page=2&per_page=4");
        self::assertSame(['total' => 7, 'current_page' => 1, 'per_page' => 4], $first['meta']);
        self::assertCount(4, $first['data']);
        self::assertCount(3, $second['data']);
        self::assertEquals([
            'orders' => $order['id'],
            'purchase-orders' => $purchase['id'],
            'stock-adjustments' => $adjustment['id'],
            'stock-audits' => $count['id'],
            'stock-transfers' => $transfer['id'],
            'item-fulfillments' => $fulfillment['id'],
            'item-receipts' => $receipt['id'],
        ], array_column([...$first['data'], ...$second['data']], 'id', 'resource'));

        self::assertEquals([
            'orders' => -2,
            'purchase-orders' => 1,
            'stock-adjustments' => 10,
            'stock-audits' => -7,
            'stock-transfers' => 1,
            'item-fulfillments' => -2,
            'item-receipts' => 1,
        ], array_column([...$first['data'], ...$second['data']], 'quantity', 'resource'));

        $otherRecords = $this->call('GET', "products/$other/related-records");
        self::assertSame(['purchase-orders'], array_column($otherRecords['data'], 'resource'));
        $this->call('GET', 'products/999999/related-records', expected: 404);
    }

    public function testProductOperationsAreAtomicAndDoNotCopyStock(): void
    {
        [$p, $a] = $this->fixtures();
        $copy = $this->call('POST', "products/$p/duplicate", ['sku' => 'COPY-1'], 201)['data'];
        self::assertSame(0, $copy['stock']);
        $id = $copy['id'];
        $this->call('POST', 'products/bulk/price', ['ids' => [$p, $id], 'type' => 'percentage', 'value' => '10']);
        self::assertSame('1.375', $this->call('GET', "products/$p")['data']['price']);
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 1], 201);
        $this->call('POST', 'products/bulk/delete', ['ids' => [$id, $p]], 422);
        self::assertSame('COPY-1', $this->call('GET', "products/$id")['data']['sku']);
        $this->call('POST', 'products/bulk/price', ['ids' => [$id], 'type' => 'fixed', 'value' => '-20']);
        self::assertSame('0.00', $this->call('GET', "products/$id")['data']['price']);
    }

    public function testWarehouseLevelsAndDefault(): void
    {
        [$p, $a, $b] = $this->fixtures();
        $w = $this->call('POST', 'warehouses', ['name' => 'North'], 201)['data']['id'];
        $x = $this->call('POST', 'warehouses', ['name' => 'South'], 201)['data']['id'];
        $this->call('PATCH', "locations/$a", ['warehouse_id' => $w]);
        $this->call('PATCH', "locations/$b", ['warehouse_id' => $x]);
        $this->call('POST', "warehouses/$w/set-default");
        $this->call('POST', "warehouses/$x/set-default");
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 5], 201);
        $rows = $this->call('PUT', "products/$p/warehouse-levels", ['levels' => [['warehouse_id' => $w, 'min_stock' => 6, 'max_stock' => 10]]])['data'];
        self::assertTrue($rows[0]['low_stock']);
        self::assertFalse($rows[0]['is_default']);
        self::assertTrue($rows[1]['is_default']);
        self::assertCount(1, $this->call('GET', "stock-balances?warehouse_id=$w")['data']);
        self::assertCount(0, $this->call('GET', "stock-balances?warehouse_id=$x")['data']);
        $this->call('PUT', "products/$p/warehouse-levels", ['levels' => [['warehouse_id' => $w, 'min_stock' => 20, 'max_stock' => 10]]], 422);
    }

    public function testLegacyCycleCountDraftCanStillBeReviewedAndCompleted(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 5], 201);
        $this->call('GET', 'cycle-counts', [], 404);
        $this->call('POST', 'cycle-counts/1/run', [], 404);
        $id = $this->call('POST', 'stock-audits', ['location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 0]]], 201)['data']['id'];
        $em = self::getContainer()->get('doctrine')->getManager();
        $audit = $em->find(\App\Entity\Inventory\Document::class, $id);
        $audit->details['count_required'] = true;
        $audit->details['cycle_schedule_id'] = 1;
        $em->flush();
        $this->call('POST', "stock-audits/$id/complete", [], 422);
        $this->call('POST', "stock-audits/$id/items/1/count", ['quantity' => 4]);
        $this->call('POST', "stock-audits/$id/items/1/review");
        $this->call('POST', "stock-audits/$id/items/1/count", ['quantity' => 3]);
        $this->call('POST', "stock-audits/$id/complete", [], 422);
        self::assertCount(2, $this->call('GET', "stock-audits/$id/items/1/counts")['data']);
        $this->call('POST', "stock-audits/$id/items/1/review");
        $this->call('POST', "stock-audits/$id/complete");
        self::assertSame(3, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
    }

    public function testFulfillmentDocumentsAndTracking(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 5], 201);
        $id = $this->call('POST', 'orders', ['location_id' => $a, 'customer_name' => '<script>buyer</script>', 'items' => [['product_id' => $p, 'quantity' => 3]]], 201)['data']['id'];
        $this->call('POST', "orders/$id/process");
        $this->call('POST', "orders/$id/ship", ['items' => [['id' => 1, 'quantity' => 1]], 'carrier' => 'Manual']);
        self::assertCount(1, $this->call('GET', 'shipments')['data']);
        $this->call('PATCH', "orders/$id/shipments/1", ['tracking_number' => 'TRACK-1']);
        self::assertSame('TRACK-1', $this->call('GET', 'shipments?search=TRACK-1')['data'][0]['tracking_number']);
        $carrier = $this->call('POST', 'carriers', ['name' => ' Parcel Express '], 201)['data'];
        self::assertSame('Parcel Express', $carrier['name']);
        $this->call('POST', 'carriers', ['name' => 'parcel express'], 409);
        self::assertSame([$carrier['id']], array_column($this->call('GET', 'carriers?search=parcel')['data'], 'id'));
        $shipment = $this->call('GET', 'shipments')['data'][0];
        $path = 'item-fulfillments/'.$shipment['fulfillment_id'];
        $updated = $this->call('PATCH', $path, [
            'request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(),
            'edit_token' => $shipment['edit_token'],
            'carrier_id' => $carrier['id'],
            'tracking_number' => 'MASTER-2',
            'packages' => [['tracking_number' => 'PARCEL-2']],
        ])['data'];
        self::assertSame($carrier['id'], $updated['carrier_id']);
        self::assertSame('Parcel Express', $updated['carrier']);
        self::assertSame('MASTER-2', $updated['tracking_number']);
        self::assertSame('PARCEL-2', $updated['packages'][0]['tracking_number']);
        self::assertCount(1, $this->call('GET', 'shipments?search=parcel')['data']);
        $html = self::getContainer()->get(\App\Inventory\Fulfillment::class)->html($id, 1);
        self::assertStringNotContainsString('Unit price', $html);
        self::assertStringNotContainsString('1.25', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        foreach (["orders/$id/pick-list", "orders/$id/shipments/1/packing-slip"] as $path) {
            $this->client->request('GET', '/api/v1/'.$path);
            self::assertResponseIsSuccessful();
            self::assertStringStartsWith('%PDF-', $this->client->getResponse()->getContent());
        }
    }

    public function testOrderCancellationRestocksExactlyOnce(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 10], 201);
        $order = $this->call('POST', 'orders', ['customer_name' => 'Buyer', 'customer_email' => 'buyer@example.com', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 3], ['product_id' => $p, 'quantity' => 2]]], 201)['data']['id'];
        self::assertSame(10, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
        $this->call('POST', "orders/$order/cancel");
        $this->call('POST', "orders/$order/cancel");
        self::assertSame(10, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
        self::assertCount(1, $this->call('GET', 'stock-movements')['data']);
    }

    public function testPartialReceiptAndTransfer(): void
    {
        [$p, $a, $b] = $this->fixtures();
        $supplier = $this->call('POST', 'suppliers', ['name' => 'Supplier', 'email' => 'supplier@example.com'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $supplier, 'items' => [['product_id' => $p, 'quantity' => 10]]], 201)['data']['id'];
        $this->call('POST', "purchase-orders/$po/send");
        $receipt = ['items' => [['id' => 1, 'quantity_to_receive' => 4, 'receiving_location_id' => $a]]];
        self::assertSame('partially_received', $this->call('POST', "purchase-orders/$po/receive", $receipt)['data']['status']);
        $receipt['items'][0]['quantity_to_receive'] = 6;
        self::assertSame('received', $this->call('POST', "purchase-orders/$po/receive", $receipt)['data']['status']);
        $transfer = $this->call('POST', 'stock-transfers', ['from_location_id' => $a, 'to_location_id' => $b, 'items' => [['product_id' => $p, 'quantity' => 3]]], 201)['data']['id'];
        foreach (['prepare', 'ship', 'complete'] as $action) {
            $this->call('POST', "stock-transfers/$transfer/$action");
        }
        $balances = $this->call('GET', 'stock-balances')['data'];
        self::assertSame(3, $balances[0]['quantity']);
        self::assertSame(7, $balances[1]['quantity']);
    }

    public function testInsufficientStockRollsBackEveryLine(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 5], 201);
        $order = $this->call('POST', 'orders', ['customer_name' => 'Buyer', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 3], ['product_id' => $p, 'quantity' => 3]]], 201)['data']['id'];
        $this->fulfillOrder($order, null, 'picked', 422);
        // A failed Doctrine transaction closes the manager; reconnect to the same SQLite connection.
        $connection = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame(5, (int) $connection->fetchOne('SELECT quantity FROM inv_balance'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM inv_movement'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM inv_document'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM inv_item_fulfillment'));
    }

    public function testInvalidPayloadAndMissingRecords(): void
    {
        $this->call('GET', 'products/999', [], 404);
        $this->call('POST', 'products', ['name' => 'Missing SKU'], 422);
    }

    public function testOverReceiptIsAtomic(): void
    {
        [$p, $a, $b] = $this->fixtures();
        $supplier = $this->call('POST', 'suppliers', ['name' => 'Supplier', 'email' => 'supplier@example.com'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $supplier, 'items' => [['product_id' => $p, 'quantity' => 5]]], 201)['data']['id'];
        $this->call('POST', "purchase-orders/$po/send");
        $this->call('POST', "purchase-orders/$po/receive", ['items' => [['id' => 1, 'quantity_to_receive' => 6, 'receiving_location_id' => $a]]], 422);
        $connection = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM inv_movement'));
        self::assertSame('pending_receipt', $connection->fetchOne('SELECT status FROM inv_document'));
    }

    public function testUnknownFieldsAreRejected(): void
    {
        $this->call('POST', 'products', ['name' => 'Brick', 'sku' => 'PART', 'stock' => 100], 422);
    }

    public function testAdjustmentListExcludesSalesAndCancellationReturns(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 5], 201);
        $order = $this->call('POST', 'orders', ['customer_name' => 'Buyer', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 2]]], 201)['data']['id'];
        $f = $this->fulfillOrder($order);
        $this->call('PATCH', 'item-fulfillments/'.$f['id'], ['edit_token' => $f['edit_token'], 'request_id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'status' => 'voided']);
        $this->call('POST', "orders/$order/cancel");
        self::assertSame(1, $this->call('GET', 'stock-adjustments')['meta']['total']);
        self::assertSame(3, $this->call('GET', 'stock-movements')['meta']['total']);
    }

    public function testUnsupportedDocumentFieldsAreRejected(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('POST', 'orders', ['customer_name' => 'Buyer', 'supplier_id' => 1, 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 1]]], 422);
    }

    public function testUnsupportedLineFieldsAreRejected(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('POST', 'orders', ['customer_name' => 'Buyer', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 1, 'discount' => '10.00']]], 422);
    }

    public function testStockOverflowRollsBack(): void
    {
        [$p, $a] = $this->fixtures();
        for ($i = 0; $i < 2; ++$i) {
            $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 1000000000], 201);
        }
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 1000000000], 422);
        $connection = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame(2000000000, (int) $connection->fetchOne('SELECT quantity FROM inv_balance'));
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM inv_movement'));
    }

    public function testMissingAndInvalidTokensAreRejected(): void
    {
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->call('GET', 'products', [], 401);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer wrong-token');
        $this->call('GET', 'products', [], 401);
        $this->call('POST', 'products', ['sku' => 'NO', 'name' => 'Unauthorized'], 401);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer inventory-functional-test-token');
        self::assertSame(0, $this->call('GET', 'products')['meta']['total']);
    }

    public function testUnconfiguredTokenRejectsAccess(): void
    {
        putenv('INVENTORY_API_TOKEN=');
        $_ENV['INVENTORY_API_TOKEN'] = $_SERVER['INVENTORY_API_TOKEN'] = '';
        $this->call('GET', 'products', [], 401);
    }

    public function testPricingEditsPaymentsAndRefunds(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 10], 201);
        $body = ['customer_name' => 'Buyer', 'location_id' => $a, 'shipping' => '2.00', 'tax' => '1.00', 'discount_value' => '1.80', 'items' => [['product_id' => $p, 'quantity' => 4, 'unit_price' => '5.00', 'discount_type' => 'fixed', 'discount_value' => '2.00', 'tax' => '0.50']]];
        $order = $this->call('POST', 'orders', $body, 201)['data'];
        self::assertSame('19.70', $order['total']);
        $id = $order['id'];
        $updated = $this->call('PATCH', "orders/$id", ['items' => [['id' => 1, 'product_id' => $p, 'quantity' => 2, 'unit_price' => '5.00', 'tax' => '0.00', 'discount_type' => 'fixed', 'discount_value' => '0.00']]])['data'];
        self::assertSame('11.20', $updated['total']);
        self::assertSame(10, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
        self::assertSame('paid', $this->call('POST', "orders/$id/pay", ['amount' => '11.20', 'reference' => 'PAY-1'])['data']['payment_status']);
        $this->call('POST', "orders/$id/process");
        $this->call('POST', "orders/$id/ship", ['tracking_number' => 'TRACK']);
        self::assertSame(8, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
        self::assertSame('partial', $this->call('POST', "orders/$id/refund", ['amount' => '5.00', 'reference' => 'REF-1'])['data']['payment_status']);
    }

    public function testIndependentProductsAndWarehouses(): void
    {
        $warehouse = $this->call('POST', 'warehouses', ['name' => 'Main'], 201)['data']['id'];
        $location = $this->call('POST', 'locations', ['name' => 'Bin', 'code' => 'B', 'warehouse_id' => $warehouse, 'aisle' => '1'], 201)['data']['id'];
        $product = $this->call('POST', 'products', ['name' => 'Brick', 'sku' => 'BRICK'], 201)['data']['id'];
        $variant = $this->call('POST', 'products', ['name' => 'Red brick', 'sku' => 'RED', 'barcode' => '12345'], 201)['data']['id'];
        $this->call('POST', 'stock-adjustments', ['product_id' => $variant, 'location_id' => $location, 'quantity' => 5], 201);
        $consumed = $this->call('POST', 'orders', ['customer_name' => 'Buyer', 'location_id' => $location, 'items' => [['product_id' => $variant, 'quantity' => 2]]], 201)['data']['id'];
        $this->fulfillOrder($consumed);
        self::assertSame(3, $this->call('GET', "products/$variant")['data']['stock']);
        self::assertSame(0, $this->call('GET', "products/$product")['data']['stock']);
        self::assertSame($warehouse, $this->call('GET', "locations/$location")['data']['warehouse_id']);
        self::assertSame(2, $this->call('GET', 'products')['meta']['total']);
    }

    public function testInventoryCategoriesAreRemoved(): void
    {
        [$product] = $this->fixtures();
        $this->call('GET', 'categories', [], 404);
        $this->call('POST', 'products/bulk/category', ['ids' => [$product], 'category_id' => 1], 404);
        $this->call('PATCH', "products/$product", ['category_id' => 1], 422);
        self::assertArrayNotHasKey('category_id', $this->call('GET', "products/$product")['data']);
        self::assertArrayNotHasKey('stockByCategory', $this->call('GET', 'dashboard')['data']);
    }

    public function testTransferPreparationReservesAndCancellationReleasesStock(): void
    {
        [$p, $a, $b] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 10], 201);
        $id = $this->call('POST', 'stock-transfers', ['from_location_id' => $a, 'to_location_id' => $b, 'items' => [['product_id' => $p, 'quantity' => 7]]], 201)['data']['id'];
        $this->call('POST', "stock-transfers/$id/prepare");
        self::assertSame(3, $this->call('GET', 'stock-balances')['data'][0]['available_quantity']);
        $this->call('POST', "stock-transfers/$id/cancel");
        self::assertSame(10, $this->call('GET', 'stock-balances')['data'][0]['available_quantity']);
    }

    public function testDeletingStockAdjustmentsReversesStockOnceAndRetainsHistory(): void
    {
        [$product, $location] = $this->fixtures();
        $adjust = fn (int $quantity) => $this->call('POST', 'stock-adjustments', [
            'product_id' => $product, 'location_id' => $location, 'quantity' => $quantity,
        ], 201)['data']['id'];
        $increase = $adjust(5);
        $decrease = $adjust(-2);
        $this->call('DELETE', "stock-adjustments/$increase", [], 422);
        self::assertSame(3, $this->call('GET', 'stock-balances')['data'][0]['quantity']);

        $this->call('DELETE', "stock-adjustments/$decrease", [], 204);
        self::assertSame(5, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
        $this->call('DELETE', "stock-adjustments/$increase", [], 204);
        $this->call('DELETE', "stock-adjustments/$increase", [], 404);
        $this->call('GET', "stock-adjustments/$increase", [], 404);
        self::assertSame([], $this->call('GET', 'stock-adjustments')['data']);
        self::assertSame(0, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
        self::assertSame([-5, 2, -2, 5], array_column($this->call('GET', 'stock-movements')['data'], 'quantity'));
        $related = $this->call('GET', "products/$product/related-records")['data'];
        self::assertSame(array_fill(0, 4, 'stock-movements'), array_column($related, 'resource'));

        $committed = $adjust(2);
        $this->call('POST', 'orders', [
            'customer_name' => 'Reserved stock buyer',
            'location_id' => $location,
            'items' => [['product_id' => $product, 'quantity' => 2]],
        ], 201);
        $this->call('DELETE', "stock-adjustments/$committed", [], 422);
        self::assertSame(2, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
    }

    public function testStockCountCreatesOnlyTheDifference(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 10], 201);
        $id = $this->call('POST', 'stock-audits', ['location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 8]]], 201)['data']['id'];
        $this->call('POST', "stock-audits/$id/complete");
        self::assertSame(8, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
        self::assertSame(-2, $this->call('GET', 'stock-movements')['data'][0]['quantity']);
    }

    public function testStockCountsCanBeDeletedWhilePreservingPostedAdjustments(): void
    {
        [$product, $location] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $product, 'location_id' => $location, 'quantity' => 10], 201);
        $count = fn (int $quantity) => $this->call('POST', 'stock-audits', [
            'location_id' => $location, 'items' => [['product_id' => $product, 'quantity' => $quantity]],
        ], 201)['data']['id'];

        foreach (['draft', 'cancel', 'complete'] as $state) {
            $path = 'stock-audits/'.$count(10);
            if ('draft' !== $state) {
                $this->call('POST', "$path/$state");
            }
            self::assertTrue($this->call('GET', $path)['data']['can_delete']);
            $this->call('DELETE', $path, [], 204);
            $this->call('GET', $path, [], 404);
        }
        $posted = 'stock-audits/'.$count(8);
        $this->call('POST', "$posted/complete");
        self::assertTrue($this->call('GET', $posted)['data']['can_delete']);
        $movements = $this->call('GET', 'stock-movements');
        self::assertSame(2, $movements['meta']['total']);
        $this->call('DELETE', $posted, [], 204);
        $this->call('GET', $posted, [], 404);
        self::assertSame(8, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
        self::assertSame($movements, $this->call('GET', 'stock-movements'));
    }

    public function testProductsSortByDisplayedStockAcrossPaginationAndWarehouseScopes(): void
    {
        [$p, $a, $b] = $this->fixtures();
        $q = $this->call('POST', 'products', ['sku' => 'SORT-Q', 'name' => 'Q'], 201)['data']['id'];
        $zero = $this->call('POST', 'products', ['sku' => 'SORT-ZERO', 'name' => 'Zero'], 201)['data']['id'];
        $negative = $this->call('POST', 'products', ['sku' => 'SORT-NEGATIVE', 'name' => 'Negative'], 201)['data']['id'];
        $tie = $this->call('POST', 'products', ['sku' => 'SORT-TIE', 'name' => 'Tie'], 201)['data']['id'];
        $w = $this->call('POST', 'warehouses', ['name' => 'Sort warehouse'], 201)['data']['id'];
        $other = $this->call('POST', 'warehouses', ['name' => 'Other warehouse'], 201)['data']['id'];
        $this->call('PATCH', "locations/$a", ['warehouse_id' => $w]);
        $this->call('PATCH', "locations/$b", ['warehouse_id' => $other]);
        $db = self::getContainer()->get('doctrine')->getConnection();
        foreach ([[$p, $a, 5], [$p, $b, 5], [$q, $a, 1], [$q, $b, 100], [$negative, $a, -3], [$tie, $a, 10]] as [$product, $location, $quantity]) {
            $db->insert('inv_balance', ['product_id' => $product, 'location_id' => $location, 'quantity' => $quantity, 'created_at' => date('Y-m-d H:i:s')]);
        }
        $asc = $this->call('GET', 'products?sort_by=stock&sort_dir=asc');
        self::assertSame([$negative, $zero, $p, $tie, $q], array_column($asc['data'], 'id'));
        self::assertSame([-3, 0, 10, 10, 101], array_column($asc['data'], 'stock'));
        $desc = $this->call('GET', 'products?sort_by=stock&sort_dir=desc&per_page=2');
        self::assertSame([$q, $tie], array_column($desc['data'], 'id'));
        self::assertSame(5, $desc['meta']['total']);
        self::assertSame([$p, $zero], array_column($this->call('GET', 'products?sort_by=stock&sort_dir=desc&per_page=2&page=2')['data'], 'id'));
        $scoped = $this->call('GET', 'products?sort_by=stock&sort_dir=asc&warehouse_id='.$w);
        self::assertSame([$negative, $zero, $q, $p, $tie], array_column($scoped['data'], 'id'));
        self::assertSame([-3, 0, 1, 5, 10], array_column($scoped['data'], 'stock'));
        $filtered = $this->call('GET', 'products?sort_by=stock&sort_dir=asc&search=SORT-&per_page=2');
        self::assertSame([$negative, $zero], array_column($filtered['data'], 'id'));
        self::assertSame(4, $filtered['meta']['total']);
        $this->call('GET', 'products?sort_by=stock&sort_dir=invalid', [], 422);
        $this->call('GET', 'suppliers?sort_by=stock', [], 422);
    }

    public function testCustomerEndpointsAreRemoved(): void
    {
        $this->call('GET', 'customers', [], 404);
        $this->call('POST', 'customers', ['name' => 'Removed'], 404);
        $this->call('GET', 'customers/1', [], 404);
        $this->call('GET', 'customers/1/orders', [], 404);
    }

    public function testApprovalsGateShippingAndStatusUpdates(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 5], 201);
        $order = $this->call('POST', 'orders', ['approval_required' => true, 'customer_name' => 'Buyer', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 1]]], 201)['data']['id'];
        $this->call('POST', "orders/$order/approve");
        $this->call('POST', "orders/$order/process");
        self::assertSame('shipped', $this->fulfillOrder($order)['status']);
        self::assertSame('fulfilled', $this->call('GET', "orders/$order")['data']['status']);
    }

    public function testPendingApprovalCannotBeBypassedByPatch(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 5], 201);
        $order = $this->call('POST', 'orders', ['approval_required' => true, 'customer_name' => 'Buyer', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 1]]], 201)['data']['id'];
        $this->call('PATCH', "orders/$order", ['status' => 'processing']);
        $this->call('PATCH', "orders/$order", ['status' => 'shipped'], 422);
    }

    public function testPartialShippingAndPartialPurchaseCancellation(): void
    {
        [$p, $a] = $this->fixtures();
        $supplier = $this->call('POST', 'suppliers', ['name' => 'Supplier', 'email' => 'supplier@example.com'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $supplier, 'items' => [['product_id' => $p, 'quantity' => 10]]], 201)['data']['id'];
        $this->call('POST', "purchase-orders/$po/send");
        $this->call('POST', "purchase-orders/$po/receive", ['items' => [['id' => 1, 'quantity_to_receive' => 5, 'receiving_location_id' => $a]]]);
        $this->call('POST', "purchase-orders/$po/close");
        $order = $this->call('POST', 'orders', ['customer_name' => 'Buyer', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 4]]], 201)['data']['id'];
        $this->call('POST', "orders/$order/process");
        self::assertSame('partially_fulfilled', $this->call('POST', "orders/$order/ship", ['items' => [['id' => 1, 'quantity' => 2]]])['data']['status']);
        self::assertSame('fulfilled', $this->call('POST', "orders/$order/ship")['data']['status']);
    }

    public function testCountDetectsInterveningStockMovement(): void
    {
        [$p, $a] = $this->fixtures();
        $id = $this->call('POST', 'stock-audits', ['location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 8]]], 201)['data']['id'];
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 1], 201);
        $this->call('POST', "stock-audits/$id/complete", [], 422);
        $connection = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame(1, (int) $connection->fetchOne('SELECT quantity FROM inv_balance'));
    }

    public function testBarcodeImportExportAndPdf(): void
    {
        $import = $this->call('POST', 'products/import', ['rows' => [['name' => 'Imported', 'sku' => 'IMP', 'barcode' => '9876', 'price' => '1.00']]])['data'][0];
        self::assertSame($import['id'], $this->call('GET', 'barcode-lookup/9876')['data']['id']);
        $this->client->request('GET', '/api/v1/products/export');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');
        $csv = $this->client->getInternalResponse()->getContent();
        self::assertStringContainsString('IMP,Imported', $csv);
        $supplier = $this->call('POST', 'suppliers', ['name' => 'Supplier', 'email' => 'supplier@example.com'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $supplier, 'items' => [['product_id' => $import['id'], 'quantity' => 1]]], 201)['data']['id'];
        $this->client->request('GET', "/api/v1/purchase-orders/$po/document");
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('%PDF-', $this->client->getResponse()->getContent());
    }

    public function testAttachmentUploadDownloadAndDelete(): void
    {
        [$p] = $this->fixtures();
        $path = tempnam(sys_get_temp_dir(), 'inventory-image-');
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
        try {
            $file = new \Symfony\Component\HttpFoundation\File\UploadedFile($path, 'brick.png', 'image/png', null, true);
            $this->client->request('POST', "/api/v1/products/$p/attachments", [], ['file' => $file]);
            self::assertResponseStatusCodeSame(201, $this->client->getResponse()->getContent());
            $id = json_decode($this->client->getResponse()->getContent(), true)['data']['id'];
            $this->client->request('GET', "/api/v1/products/$p/attachments/$id");
            self::assertResponseIsSuccessful();
            self::assertSame(file_get_contents($path), $this->client->getResponse()->getContent());
            $this->call('DELETE', "products/$p/attachments/$id", [], 204);
        } finally {
            unlink($path);
        }
    }

    public function testSalesReturnsEndpointsAreRemoved(): void
    {
        $this->call('GET', 'order-returns', [], 404);
        $this->call('POST', 'order-returns', [], 404);
        $this->call('POST', 'orders/1/return', [], 404);
    }

    public function testCountAndDirectTransferCompletion(): void
    {
        [$p, $a, $b] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 2], 201);
        $count = $this->call('POST', 'stock-audits', ['location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 2]]], 201)['data']['id'];
        $this->call('POST', "stock-audits/$count/complete");
        $transfer = $this->call('POST', 'stock-transfers', ['from_location_id' => $a, 'to_location_id' => $b, 'items' => [['product_id' => $p, 'quantity' => 1]]], 201)['data']['id'];
        $this->call('POST', "stock-transfers/$transfer/complete");
        self::assertSame(2, $this->call('GET', "products/$p")['data']['stock']);
    }

    public function testCsvImportAndCatalogFilters(): void
    {
        [$p, $a] = $this->fixtures();
        $path = tempnam(sys_get_temp_dir(), 'inventory-csv-');
        file_put_contents($path, "sku,name,price,min_stock,is_active\nCSV-1,Imported,2.25,4,true\n");
        try {
            $file = new \Symfony\Component\HttpFoundation\File\UploadedFile($path, 'products.csv', 'text/csv', null, true);
            $this->client->request('POST', '/api/v1/products/import-csv', [], ['file' => $file]);
            self::assertResponseIsSuccessful();
            self::assertSame(2, $this->call('GET', 'products?low_stock=true')['meta']['total']);
            $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 1], 201);
            self::assertSame(1, $this->call('GET', "products?location_id=$a")['meta']['total']);
            self::assertSame(1, $this->call('GET', 'products?low_stock=true')['meta']['total']);
        } finally {
            unlink($path);
        }
    }

    public function testSupplierPricesAndDocumentEmailQueue(): void
    {
        putenv('INVENTORY_MAIL_FROM=inventory@example.com');
        $_ENV['INVENTORY_MAIL_FROM'] = $_SERVER['INVENTORY_MAIL_FROM'] = 'inventory@example.com';
        [$p] = $this->fixtures();
        $supplier = $this->call('POST', 'suppliers', ['name' => 'Supplier', 'email' => 'supplier@example.com', 'code' => 'SUP-1'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $supplier, 'currency' => 'USD', 'items' => [['product_id' => $p, 'quantity' => 5, 'unit_cost' => '0.75', 'supplier_sku' => 'SUP-BRICK']]], 201)['data']['id'];
        self::assertSame('0.75', $this->call('GET', "suppliers/$supplier/price-history")['data'][0]['items'][0]['unit_cost']);
        $this->call('POST', "purchase-orders/$po/email", [], 202);
        self::assertQueuedEmailCount(1);
        $email = self::getMailerMessage();
        self::assertEmailAttachmentCount($email, 1);
        self::assertEmailAddressContains($email, 'To', 'supplier@example.com');
    }

    public function testOrderEditFailurePreservesOriginalAllocation(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 5], 201);
        $order = $this->call('POST', 'orders', ['customer_name' => 'Buyer', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 2]]], 201)['data']['id'];
        $this->fulfillOrder($order, null, 'picked');
        $this->call('PATCH', "orders/$order", ['items' => [['id' => 1, 'product_id' => $p, 'quantity' => 1]]], 422);
        $connection = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame(5, (int) $connection->fetchOne('SELECT quantity FROM inv_balance'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM inv_movement'));
        self::assertSame(2, (int) $connection->fetchOne('SELECT quantity FROM inv_sales_order_line WHERE sales_order_id = ?', [$order]));
    }

    public function testFailedPurchaseOrderEmailDoesNotMarkSent(): void
    {
        [$p] = $this->fixtures();
        $supplier = $this->call('POST', 'suppliers', ['name' => 'No email'], 201)['data']['id'];
        $po = $this->call('POST', 'purchase-orders', ['supplier_id' => $supplier, 'items' => [['product_id' => $p, 'quantity' => 1]]], 201)['data']['id'];
        $this->call('POST', "purchase-orders/$po/send", [], 422);
        self::assertSame('pending_receipt', self::getContainer()->get('doctrine')->getConnection()->fetchOne('SELECT status FROM inv_document WHERE id = ?', [$po]));
        self::assertQueuedEmailCount(0);
    }

    public function testRefundCannotExceedReceivedPayments(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 1], 201);
        $order = $this->call('POST', 'orders', ['customer_name' => 'Buyer', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 1]]], 201)['data']['id'];
        $this->call('POST', "orders/$order/pay", ['amount' => '1.00', 'reference' => 'ONE']);
        $this->call('POST', "orders/$order/refund", ['amount' => '1.01'], 422);
        $details = $this->call('GET', "orders/$order")['data']['details'];
        self::assertCount(1, $details['payments']);
    }

    public function testDashboardEmptyAndAuthenticated(): void
    {
        $dashboard = $this->call('GET', 'dashboard')['data'];
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSame(0, $dashboard['stats']['totalProducts']);
        self::assertSame('0.00', $dashboard['stats']['totalValue']);
        self::assertCount(7, $dashboard['stockMovements']);
        self::assertSame([], $dashboard['recentOrders']);
        self::assertSame(['data' => [], 'meta' => ['total' => 0, 'current_page' => 1, 'per_page' => 20, 'total_quantity_needed' => 0]], $dashboard['backorderedInventory']);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->call('GET', 'dashboard', [], 401);
    }

    public function testDashboardAggregatesAllCatalogBatchesButReturnsOnlyTopWidgetRows(): void
    {
        [$p, $location] = $this->fixtures();
        $db = self::getContainer()->get('doctrine')->getConnection();
        for ($start = 0; $start < 1103; $start += 200) {
            $values = $params = [];
            for ($i = $start; $i < min(1103, $start + 200); ++$i) {
                $values[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?)';
                $params = [...$params, 'MEM-'.$i, 'Memory product '.$i, '', '0.07', '0.03', (int) (1102 !== $i), 1, '{"reorder_point":5,"max_stock":10}', '2000-01-01 00:00:00'];
            }
            $db->executeStatement('INSERT INTO inv_product (sku, name, description, price, cost, is_active, min_stock, details, created_at) VALUES '.implode(',', $values), $params);
        }
        $ids = $db->fetchAllKeyValue("SELECT sku, id FROM inv_product WHERE sku LIKE 'MEM-%'");
        foreach (['MEM-0' => 50, 'MEM-1100' => 100, 'MEM-1101' => -7, 'MEM-1102' => 1000] as $sku => $quantity) {
            $db->insert('inv_balance', ['product_id' => $ids[$sku], 'location_id' => $location, 'quantity' => $quantity, 'created_at' => '2000-01-01 00:00:00']);
        }
        $vendor = $this->call('POST', 'suppliers', ['name' => 'Memory supplier'], 201)['data']['id'];
        $this->call('POST', 'purchase-orders', ['supplier_id' => $vendor, 'items' => [['product_id' => (int) $ids['MEM-2'], 'quantity' => 6]]], 201);
        $dashboard = $this->call('GET', 'dashboard')['data'];
        self::assertSame(1104, $dashboard['stats']['totalProducts']);
        self::assertSame(1101, $dashboard['stats']['lowStockProducts']);
        self::assertSame('10.01', $dashboard['stats']['totalValue']);
        self::assertSame(2, $dashboard['stats']['deadStockCount']);
        self::assertSame('4.50', $dashboard['stats']['deadStockValue']);
        self::assertSame(['MEM-1100', 'MEM-0'], array_column($dashboard['topProducts'], 'sku'));
        self::assertSame('MEM-1101', $dashboard['lowStockProducts'][0]['sku']);
        self::assertSame(['MEM-1101'], array_column($dashboard['backorderedInventory']['data'], 'sku'));
        self::assertSame(7, $dashboard['backorderedInventory']['meta']['total_quantity_needed']);
        self::assertSame(['MEM-1101', 'PART-1', 'MEM-1', 'MEM-3', 'MEM-4'], array_column($dashboard['reorderSuggestions'], 'sku'));
        self::assertSame(['PART-1', 'MEM-1102', 'MEM-1101', 'MEM-1100', 'MEM-1099'], array_column($dashboard['recentProducts'], 'sku'));
        foreach (['lowStockProducts', 'recentProducts', 'reorderSuggestions'] as $widget) {
            self::assertCount(5, $dashboard[$widget]);
        }
        $incoming = array_values(array_filter($dashboard['lowStockProducts'], static fn ($row) => 'MEM-2' === $row['sku']))[0];
        self::assertSame(6, $incoming['on_order_quantity']);
        self::assertFalse($incoming['needs_reorder']);
    }

    public function testDashboardAggregatesDocumentsBeyondTheFirstBatchWithStableRecentOrdering(): void
    {
        $db = self::getContainer()->get('doctrine')->getConnection();
        $last = 0;
        for ($i = 1; $i <= 105; ++$i) {
            $db->insert('inv_document', ['kind' => 'orders', 'number' => 'MEM-ORDER-'.$i, 'status' => 'pending', 'details' => json_encode(['currency' => 'USD', 'order_date' => date('Y-m-d')]), 'items' => json_encode([['quantity' => 1, 'unit_price' => '1.01', 'discount_type' => 'fixed', 'discount_value' => '0.00', 'tax' => '0.00']]), 'created_at' => date('Y-m-d H:i:s')]);
            $last = (int) $db->lastInsertId();
        }
        $dashboard = $this->call('GET', 'dashboard')['data'];
        self::assertSame(105, $dashboard['stats']['totalOrders']);
        self::assertSame(105, $dashboard['stats']['pendingOrders']);
        self::assertSame('106.05', $dashboard['stats']['revenueThisMonth']);
        self::assertSame('106.05', $dashboard['stats']['outstandingReceivables']);
        self::assertSame(range($last, $last - 4), array_column($dashboard['recentOrders'], 'id'));
    }

    public function testDashboardBackordersUseNegativeAvailableStockAndExportAllRows(): void
    {
        [$p, $a, $b] = $this->fixtures();
        $reserved = $this->call('POST', 'products', ['sku' => 'RESERVED', 'name' => 'Reserved product'], 201)['data']['id'];
        $low = $this->call('POST', 'products', ['sku' => 'LOW', 'name' => 'Low but available', 'min_stock' => 10], 201)['data']['id'];
        $inactive = $this->call('POST', 'products', ['sku' => '=SUM(1,2)', 'name' => ' =1+1, inactive', 'is_active' => false], 201)['data']['id'];
        $db = self::getContainer()->get('doctrine')->getConnection();
        foreach ([[$p, $a, -5], [$p, $b, 2], [$reserved, $a, 2], [$low, $a, 2], [$inactive, $a, -1]] as [$product, $location, $quantity]) {
            $db->insert('inv_balance', ['product_id' => $product, 'location_id' => $location, 'quantity' => $quantity, 'created_at' => date('Y-m-d H:i:s')]);
        }
        $db->insert('inv_document', ['kind' => 'stock-transfers', 'number' => 'BACKORDER-TRANSFER', 'status' => 'prepared', 'details' => json_encode(['from_location_id' => $a, 'to_location_id' => $b]), 'items' => json_encode([['id' => 1, 'product_id' => $reserved, 'quantity' => 5]]), 'created_at' => date('Y-m-d H:i:s')]);
        $vendor = $this->call('POST', 'suppliers', ['name' => 'Incoming vendor'], 201)['data']['id'];
        $this->call('POST', 'purchase-orders', ['supplier_id' => $vendor, 'items' => [['product_id' => $reserved, 'quantity' => 10], ['product_id' => $p, 'quantity' => 1]]], 201);
        $dashboard = $this->call('GET', 'dashboard')['data']['backorderedInventory'];
        self::assertSame([$p, $inactive, $reserved], array_column($dashboard['data'], 'id'));
        self::assertSame([-3, -1, -3], array_column($dashboard['data'], 'available_quantity'));
        self::assertSame([1, 0, 10], array_column($dashboard['data'], 'on_order_quantity'));
        self::assertSame([2, 1, 0], array_column($dashboard['data'], 'quantity_needed'));
        self::assertSame(3, $dashboard['meta']['total_quantity_needed']);
        self::assertSame(3, $dashboard['meta']['total']);
        self::assertSame($dashboard, $this->call('GET', 'dashboard/backorders'));
        $page = $this->call('GET', 'dashboard/backorders?page=2&per_page=2');
        self::assertSame([$reserved], array_column($page['data'], 'id'));
        self::assertSame(3, $page['meta']['total']);
        self::assertSame(3, $page['meta']['total_quantity_needed']);
        $ascending = $this->call('GET', 'dashboard/backorders?direction=asc&per_page=1');
        self::assertSame(0, $ascending['data'][0]['quantity_needed']);
        $available = $this->call('GET', 'dashboard/backorders?sort=available_quantity&per_page=1');
        self::assertSame(-1, $available['data'][0]['available_quantity']);
        $this->call('GET', 'dashboard/backorders?sort=name', [], 422);
        $this->call('GET', 'dashboard/backorders?page=0', [], 422);
        $this->call('GET', 'dashboard/backorders?per_page=101', [], 422);
        $this->client->request('GET', '/api/v1/dashboard/backorders/export');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');
        self::assertStringContainsString('backordered-inventory.csv', $this->client->getResponse()->headers->get('Content-Disposition'));
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $this->client->getInternalResponse()->getContent());
        rewind($stream);
        $rows = [];
        while (false !== ($row = fgetcsv($stream, escape: ''))) {
            $rows[] = $row;
        }
        fclose($stream);
        self::assertCount(4, $rows);
        self::assertSame(['SKU', 'Name', 'Available quantity', 'Quantity needed'], $rows[0]);
        self::assertSame(['PART-1', 'Brick', '-3', '2'], $rows[1]);
        self::assertSame('0', $rows[2][3]);
        self::assertSame(["'=SUM(1,2)", "'=1+1, inactive", '-1', '1'], $rows[3]);
        for ($index = 1; $index <= 22; ++$index) {
            $extra = $this->call('POST', 'products', ['sku' => 'BACKORDER-'.$index, 'name' => 'Backorder '.$index], 201)['data']['id'];
            $db->insert('inv_balance', ['product_id' => $extra, 'location_id' => $a, 'quantity' => -1, 'created_at' => date('Y-m-d H:i:s')]);
        }
        $page = $this->call('GET', 'dashboard/backorders');
        self::assertCount(20, $page['data']);
        self::assertSame(25, $page['meta']['total']);
        self::assertCount(5, $this->call('GET', 'dashboard/backorders?page=2')['data']);
        self::assertCount(20, $this->call('GET', 'dashboard')['data']['backorderedInventory']['data']);
        $this->client->request('GET', '/api/v1/dashboard/backorders/export');
        self::assertResponseIsSuccessful();
        self::assertCount(26, explode("\n", trim($this->client->getInternalResponse()->getContent())));

        $db->update('inv_product', ['sku' => '3001-05'], ['id' => $p]);
        $db->update('inv_product', ['sku' => 'A&B'], ['id' => $inactive]);
        $this->client->request('GET', '/api/v1/dashboard/backorders/wanted-list');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/xml; charset=UTF-8');
        self::assertFalse($this->client->getResponse()->headers->has('Content-Disposition'));
        $xml = simplexml_load_string($this->client->getInternalResponse()->getContent());
        self::assertSame('INVENTORY', $xml->getName());
        self::assertCount(24, $xml->ITEM);
        self::assertSame([], $xml->xpath('//ITEM[ITEMID="RESERVED" or MINQTY=0]'));
        self::assertSame(['ITEMTYPE' => 'P', 'ITEMID' => '3001', 'COLOR' => '5', 'MINQTY' => '2'], (array) $xml->ITEM[0]);
        self::assertSame(['ITEMTYPE' => 'P', 'ITEMID' => 'A&B', 'MINQTY' => '1'], (array) $xml->ITEM[1]);

        $db->update('inv_product', ['element_ids' => '["6016172","6016173"]'], ['id' => $p]);
        $db->update('inv_product', ['preferred_vendor_id' => '300526'], ['id' => $reserved]);
        $db->update('inv_product', ['element_ids' => '[407026,4158848]'], ['id' => $inactive]);
        $db->update('inv_product', ['preferred_vendor_id' => '4548180'], ['id' => $extra]);
        $db->update('inv_product', ['preferred_vendor_id' => '6016173'], ['id' => $p]);
        $this->client->request('GET', '/api/v1/dashboard/backorders/pick-a-brick');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');
        self::assertResponseHeaderSame('Content-Disposition', 'attachment; filename="lego-pick-a-brick.csv"');
        self::assertSame("elementId,quantity\r\n6016173,2\r\n4548180,1\r\n", $this->client->getInternalResponse()->getContent());

        $this->client->request('GET', '/api/v1/dashboard/backorders/table');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/html; charset=UTF-8');
        $html = $this->client->getInternalResponse()->getContent();
        self::assertSame(25, substr_count($html, '<tr><td>'));
        self::assertStringContainsString('<td>A&amp;B</td>', $html);
        self::assertStringContainsString('<td>RESERVED</td><td>Reserved product</td><td>-3</td><td>10</td><td>0</td>', $html);

        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->call('GET', 'dashboard/backorders', [], 401);
        $this->client->request('GET', '/api/v1/dashboard/backorders/export');
        self::assertResponseStatusCodeSame(401);
    }

    public function testDashboardCountsIndependentProductsWithoutDoubleCounting(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('PATCH', "products/$p", ['min_stock' => 10]);
        $variant = $this->call('POST', 'products', ['name' => 'Red', 'sku' => 'RED', 'price' => '2.00', 'cost' => '0.50'], 201)['data']['id'];
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 2], 201);
        $this->call('POST', 'stock-adjustments', ['product_id' => $variant, 'location_id' => $a, 'quantity' => 3], 201);
        $dashboard = $this->call('GET', 'dashboard')['data'];
        self::assertSame(2, $dashboard['stats']['totalProducts']);
        self::assertSame(1, $dashboard['stats']['lowStockProducts']);
        self::assertSame('8.50', $dashboard['stats']['totalValue']);
        self::assertSame(2, $dashboard['lowStockProducts'][0]['stock']);
        self::assertSame(8, $dashboard['reorderSuggestions'][0]['suggested_quantity']);
        self::assertArrayNotHasKey('has_variants', $dashboard['reorderSuggestions'][0]);
        self::assertSame(5, array_sum(array_column($dashboard['stockMovements'], 'inbound')));
    }

    public function testDashboardSeparatesCurrenciesAndClampsIndividualReceivables(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 20], 201);
        $base = ['customer_name' => 'Buyer', 'location_id' => $a, 'items' => [['product_id' => $p, 'quantity' => 1, 'unit_price' => '10.00']]];
        $one = $this->call('POST', 'orders', $base + ['currency' => 'USD'], 201)['data']['id'];
        $this->call('POST', "orders/$one/pay", ['amount' => '15.00']);
        $this->call('POST', 'orders', $base + ['currency' => 'USD'], 201);
        $this->call('POST', 'orders', $base + ['currency' => 'EUR'], 201);
        $cancelled = $this->call('POST', 'orders', $base + ['currency' => 'USD'], 201)['data']['id'];
        $this->call('POST', "orders/$cancelled/cancel");
        $old = $this->call('POST', 'orders', $base + ['currency' => 'USD', 'order_date' => '2000-01-01'], 201)['data']['id'];
        $dashboard = $this->call('GET', 'dashboard')['data'];
        self::assertSame('20.00', $dashboard['stats']['revenueThisMonth']);
        self::assertSame([['currency' => 'USD', 'amount' => '20.00'], ['currency' => 'EUR', 'amount' => '10.00']], $dashboard['stats']['byCurrency']['revenueThisMonth']);
        self::assertSame('20.00', $dashboard['stats']['outstandingReceivables']);
        self::assertSame(5, $dashboard['stats']['totalOrders']);
        self::assertSame($old, $dashboard['recentOrders'][0]['id']);
    }

    public function testDashboardDeadStockAndSupplierReorderContext(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('PATCH', "products/$p", ['min_stock' => 10, 'cost' => '0.50']);
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 2], 201);
        $supplier = $this->call('POST', 'suppliers', ['name' => 'Supplier'], 201)['data']['id'];
        $this->call('POST', "products/$p/suppliers", ['supplier_id' => $supplier, 'currency' => 'EUR', 'cost_price' => '0.75'], 201);
        $this->call('POST', 'purchase-orders', ['supplier_id' => $supplier, 'currency' => 'EUR', 'items' => [['product_id' => $p, 'quantity' => 5, 'unit_cost' => '0.75']]], 201);
        self::getContainer()->get('doctrine')->getConnection()->executeStatement('UPDATE inv_product SET created_at = ? WHERE id = ?', ['2000-01-01 00:00:00', $p]);
        $dashboard = $this->call('GET', 'dashboard')['data'];
        self::assertSame(1, $dashboard['stats']['deadStockCount']);
        self::assertSame('1.00', $dashboard['stats']['deadStockValue']);
        self::assertSame($supplier, $dashboard['reorderSuggestions'][0]['supplier_id']);
        self::assertSame('EUR', $dashboard['reorderSuggestions'][0]['currency']);
        self::assertSame('0.75', $dashboard['reorderSuggestions'][0]['unit_cost']);
        self::assertSame(1, $dashboard['stats']['pendingPurchaseOrders']);
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => -1], 201);
        self::assertSame(0, $this->call('GET', 'dashboard')['data']['stats']['deadStockCount']);
    }

    public function testSupplierCatalogPrimarySwitchAndVariantLinks(): void
    {
        [$p] = $this->fixtures();
        $one = $this->call('POST', 'suppliers', ['name' => 'One'], 201)['data']['id'];
        $two = $this->call('POST', 'suppliers', ['name' => 'Two'], 201)['data']['id'];
        $a = $this->call('POST', "products/$p/suppliers", ['supplier_id' => $one, 'cost_price' => '0.25', 'currency' => 'USD', 'supplier_sku' => 'ONE', 'minimum_order_quantity' => 5], 201)['data'];
        self::assertTrue($a['is_primary']);
        $b = $this->call('POST', "products/$p/suppliers", ['supplier_id' => $two, 'cost_price' => '0.50'], 201)['data']['id'];
        $updated = $this->call('PATCH', "products/$p/suppliers/$b", ['is_primary' => true, 'cost_price' => '0.75', 'currency' => 'EUR', 'lead_time_days' => 7])['data'];
        self::assertSame('0.75', $updated['cost_price']);
        self::assertSame('EUR', $updated['currency']);
        self::assertSame(7, $updated['lead_time_days']);
        $links = $this->call('GET', "products/$p/suppliers")['data'];
        self::assertSame($b, $links[0]['id']);
        self::assertFalse($links[1]['is_primary']);
        self::assertSame($p, $this->call('GET', "suppliers/$one/products")['data'][0]['product_id']);
        $this->call('DELETE', "products/$p/suppliers/$b", [], 204);
        self::assertSame(1, $this->call('GET', "products/$p/suppliers")['meta']['total']);
    }

    public function testReplenishmentDraftsAreIdempotentAndAccountForIncomingStock(): void
    {
        [$p, $a] = $this->fixtures();
        $this->call('PATCH', "products/$p", ['min_stock' => 4, 'reorder_point' => 4, 'max_stock' => 10]);
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 2], 201);
        $supplier = $this->call('POST', 'suppliers', ['name' => 'Supplier', 'email' => 'supplier@example.com'], 201)['data']['id'];
        $this->call('POST', "products/$p/suppliers", ['supplier_id' => $supplier, 'cost_price' => '0.50', 'currency' => 'EUR', 'minimum_order_quantity' => 5], 201);
        $suggestion = $this->call('GET', 'replenishment')['data'][0];
        self::assertSame(8, $suggestion['suggested_quantity']);
        self::assertSame(2, $suggestion['available_quantity']);
        $body = ['request_id' => '00000000-0000-4000-8000-000000000001', 'product_ids' => [$p]];
        $result = $this->call('POST', 'replenishment/drafts', $body, 201)['data'];
        self::assertSame($result, $this->call('POST', 'replenishment/drafts', $body, 201)['data']);
        $po = $result['purchase_orders'][0];
        self::assertSame('pending_receipt', $po['status']);
        self::assertSame('EUR', $po['details']['currency']);
        self::assertSame('4.00', $po['total']);
        self::assertSame(0, $this->call('GET', 'replenishment')['meta']['total']);
        self::assertSame(2, $this->call('GET', 'stock-balances')['data'][0]['quantity']);
        self::assertQueuedEmailCount(0);
        $id = $po['id'];
        $this->call('POST', "purchase-orders/$id/send");
        $this->call('POST', "purchase-orders/$id/receive", ['items' => [['id' => 1, 'quantity_to_receive' => 2, 'receiving_location_id' => $a]]]);
        self::assertSame(0, $this->call('GET', 'replenishment')['meta']['total']);
        $this->call('POST', "purchase-orders/$id/close");
        self::assertSame(6, $this->call('GET', 'replenishment')['data'][0]['suggested_quantity']);
    }

    public function testReplenishmentGroupsBySupplierAndCurrency(): void
    {
        [$p] = $this->fixtures();
        $other = $this->call('POST', 'products', ['name' => 'Other', 'sku' => 'OTHER', 'min_stock' => 2], 201)['data']['id'];
        $this->call('PATCH', "products/$p", ['min_stock' => 3]);
        $supplier = $this->call('POST', 'suppliers', ['name' => 'Supplier'], 201)['data']['id'];
        foreach ([$p => 'USD', $other => 'EUR'] as $id => $currency) {
            $this->call('POST', "products/$id/suppliers", ['supplier_id' => $supplier, 'cost_price' => '0.25', 'currency' => $currency], 201);
        }
        $orders = $this->call('POST', 'replenishment/drafts', ['request_id' => '00000000-0000-4000-8000-000000000002', 'product_ids' => [$p, $other]], 201)['data']['purchase_orders'];
        self::assertCount(2, $orders);
        self::assertNotSame($orders[0]['details']['currency'], $orders[1]['details']['currency']);
    }

    public function testReplenishmentBlockedSelectionRollsBackWholeBatch(): void
    {
        [$p] = $this->fixtures();
        $other = $this->call('POST', 'products', ['name' => 'No supplier', 'sku' => 'NONE', 'min_stock' => 2], 201)['data']['id'];
        $supplier = $this->call('POST', 'suppliers', ['name' => 'Supplier'], 201)['data']['id'];
        $this->call('POST', "products/$p/suppliers", ['supplier_id' => $supplier], 201);
        $this->call('POST', 'replenishment/drafts', ['request_id' => '00000000-0000-4000-8000-000000000003', 'product_ids' => [$p, $other]], 422);
        $db = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_document'));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_reorder_batch'));
    }

    public function testReplenishmentUsesReservedQuantityAndIndependentProductCatalog(): void
    {
        [$p, $a, $b] = $this->fixtures();
        $this->call('PATCH', "products/$p", ['min_stock' => 4]);
        $this->call('POST', 'stock-adjustments', ['product_id' => $p, 'location_id' => $a, 'quantity' => 5], 201);
        $transfer = $this->call('POST', 'stock-transfers', ['from_location_id' => $a, 'to_location_id' => $b, 'items' => [['product_id' => $p, 'quantity' => 2]]], 201)['data']['id'];
        $this->call('POST', "stock-transfers/$transfer/prepare");
        $supplier = $this->call('POST', 'suppliers', ['name' => 'Supplier'], 201)['data']['id'];
        $this->call('POST', "products/$p/suppliers", ['supplier_id' => $supplier, 'minimum_order_quantity' => 3], 201);
        $row = $this->call('GET', 'replenishment')['data'][0];
        self::assertSame(2, $row['reserved_quantity']);
        self::assertSame(3, $row['available_quantity']);
        self::assertSame(3, $row['suggested_quantity']);
        $variant = $this->call('POST', 'products', ['sku' => 'V', 'name' => 'Independent item', 'min_stock' => 2], 201)['data']['id'];
        $this->call('POST', "products/$variant/suppliers", ['supplier_id' => $supplier], 201);
        $order = $this->call('POST', 'replenishment/drafts', ['request_id' => '00000000-0000-4000-8000-000000000004', 'product_ids' => [$variant]], 201)['data']['purchase_orders'][0];
        self::assertSame($variant, $order['items'][0]['product_id']);
        self::assertArrayNotHasKey('product_variant_id', $order['items'][0]);
    }

    public function testReplenishmentRejectsReusedRequestIdWithDifferentSelection(): void
    {
        [$p] = $this->fixtures();
        $supplier = $this->call('POST', 'suppliers', ['name' => 'Supplier'], 201)['data']['id'];
        $this->call('POST', "products/$p/suppliers", ['supplier_id' => $supplier], 201);
        $body = ['request_id' => '00000000-0000-4000-8000-000000000005', 'product_ids' => [$p]];
        $this->call('POST', 'replenishment/drafts', $body, 201);
        $body['product_ids'] = [$p + 100];
        $this->call('POST', 'replenishment/drafts', $body, 409);
        self::assertSame(1, (int) self::getContainer()->get('doctrine')->getConnection()->fetchOne('SELECT COUNT(*) FROM inv_document'));
    }

    public function testReplenishmentRejectsStaleReviewedPurchasingTerms(): void
    {
        [$p] = $this->fixtures();
        $supplier = $this->call('POST', 'suppliers', ['name' => 'Supplier'], 201)['data']['id'];
        $link = $this->call('POST', "products/$p/suppliers", ['supplier_id' => $supplier, 'cost_price' => '0.50'], 201)['data']['id'];
        $fingerprint = $this->call('GET', 'replenishment')['data'][0]['fingerprint'];
        $this->call('PATCH', "products/$p/suppliers/$link", ['cost_price' => '0.75']);
        $this->call('POST', 'replenishment/drafts', ['request_id' => '00000000-0000-4000-8000-000000000006', 'product_ids' => [$p], 'expected' => [$p => $fingerprint]], 409);
        $db = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM inv_document'));
    }

    public function testSupplierCatalogLinkCannotBeChangedThroughAnotherProduct(): void
    {
        [$p] = $this->fixtures();
        $other = $this->call('POST', 'products', ['name' => 'Other', 'sku' => 'OTHER'], 201)['data']['id'];
        $supplier = $this->call('POST', 'suppliers', ['name' => 'Supplier'], 201)['data']['id'];
        $link = $this->call('POST', "products/$p/suppliers", ['supplier_id' => $supplier], 201)['data']['id'];
        $this->call('PATCH', "products/$other/suppliers/$link", ['cost_price' => '1.00'], 404);
        self::assertSame('0.00', self::getContainer()->get('doctrine')->getConnection()->fetchOne('SELECT cost_price FROM inv_product_supplier WHERE id = ?', [$link]));
    }

    public function testReplenishmentFiltersAndPaginationKeepAccurateTotals(): void
    {
        [$p] = $this->fixtures();
        $this->call('POST', 'products', ['name' => 'Blocked', 'sku' => 'BLOCK'], 201);
        $supplier = $this->call('POST', 'suppliers', ['name' => 'Supply company'], 201)['data']['id'];
        $this->call('POST', "products/$p/suppliers", ['supplier_id' => $supplier], 201);
        $ready = $this->call('GET', 'replenishment?eligible=true&per_page=1');
        self::assertSame(1, $ready['meta']['total']);
        self::assertSame($p, $ready['data'][0]['id']);
        self::assertSame(1, $this->call('GET', 'replenishment?eligible=false')['meta']['total']);
        self::assertSame(1, $this->call('GET', 'replenishment?search=Supply')['meta']['total']);
        self::assertSame([], $this->call('GET', 'replenishment?page=2&per_page=1&eligible=true')['data']);
    }

    public function testSupplierCatalogRejectsEmptyCurrencyWithoutCreatingLink(): void
    {
        [$p] = $this->fixtures();
        $supplier = $this->call('POST', 'suppliers', ['name' => 'Supplier'], 201)['data']['id'];
        $this->call('POST', "products/$p/suppliers", ['supplier_id' => $supplier, 'currency' => ''], 422);
        self::assertSame(0, (int) self::getContainer()->get('doctrine')->getConnection()->fetchOne('SELECT COUNT(*) FROM inv_product_supplier'));
    }
}
