<?php

// SPDX-License-Identifier: AGPL-3.0-only
// Adapted from Inventoros; see docs/upstream/Inventoros-NOTICE.

declare(strict_types=1);

namespace App\Controller;

use App\Dto\Inventory\Payload;
use App\Dto\Inventory\PurchaseOrderItemQuery;
use App\Dto\Inventory\PurchaseOrderPastePayload;
use App\Inventory\InventoryService;
use App\Inventory\PickABrickCatalog;
use App\Inventory\ProductRelatedRecords;
use App\Inventory\PurchaseOrderItemLookup;
use App\Inventory\PurchaseOrderPasteValidator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1', format: 'json')]
final class InventoryController extends AbstractController
{
    public function __construct(private InventoryService $inventory, private \App\Inventory\InventoryBuckets $buckets)
    {
    }

    #[Route('/purchase-orders/items/validate', methods: ['POST'], priority: 30)]
    public function validatePastedItems(#[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false])] PurchaseOrderPastePayload $payload, PurchaseOrderPasteValidator $validator): JsonResponse
    {
        $response = $this->json($validator->validate($payload));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/purchase-orders/items', methods: ['GET'], priority: 30)]
    public function purchaseOrderItems(#[MapQueryString(validationFailedStatusCode: 422, mapWhenEmpty: true)] PurchaseOrderItemQuery $query, PurchaseOrderItemLookup $lookup): JsonResponse
    {
        $response = $this->json($lookup->search($query));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/barcode-lookup/{barcode}', methods: ['GET'])]
    public function barcode(string $barcode): JsonResponse
    {
        return $this->json(['data' => $this->inventory->barcode($barcode)]);
    }

    #[Route('/products/import-csv', methods: ['POST'], priority: 10)]
    public function importCsv(#[\Symfony\Component\HttpKernel\Attribute\MapUploadedFile(constraints: new \Symfony\Component\Validator\Constraints\File(maxSize: '15M', mimeTypes: ['text/plain', 'text/csv', 'application/csv']))] \Symfony\Component\HttpFoundation\File\UploadedFile $file): JsonResponse
    {
        return $this->json(['data' => $this->inventory->importCsv($file)]);
    }

    #[Route('/products/import', methods: ['POST'], priority: 10)]
    public function import(#[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false])] Payload $payload): JsonResponse
    {
        return $this->json(['data' => $this->inventory->importProducts($payload->rows ?? [])]);
    }

    #[Route('/purchase-orders/preview', methods: ['POST'], priority: 20)]
    public function previewPurchaseOrder(#[MapRequestPayload(serializationContext: ['allow_extra_attributes' => false])] Payload $payload): JsonResponse
    {
        return $this->json(['data' => $this->inventory->previewPurchaseOrder($payload->values())]);
    }

    #[Route('/products/export', methods: ['GET'], priority: 10)]
    public function export(): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        return new \Symfony\Component\HttpFoundation\StreamedResponse(function (): void {
            $stream = fopen('php://output', 'wb');
            fputcsv($stream, ['sku', 'name', 'description', 'price', 'cost', 'barcode', 'min_stock', 'is_active'], escape: '');
            foreach ($this->inventory->exportProducts() as $row) {
                // Prevent spreadsheet formulas in user-controlled fields.
                $row = array_map(static fn ($value) => is_string($value) && preg_match('/^[=+@\\-\\t\\r]/', $value) ? "'".$value : $value, $row);
                fputcsv($stream, $row, escape: '');
            }
            fclose($stream);
        }, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="products.csv"']);
    }

    #[Route('/{resource}', methods: ['GET'])]
    public function index(string $resource, Request $request): JsonResponse
    {
        $result = $this->inventory->listing($resource, max(1, $request->query->getInt('page', 1)), min(100, max(1, $request->query->getInt('per_page', 15))), $request->query->get('status'), $request->query->has('product_id') ? $request->query->getInt('product_id') : null, $request->query->all());
        if ('products' === $resource) {
            $result['data'] = $this->buckets->enrich($result['data'], $request->query->has('warehouse_id') ? $request->query->getInt('warehouse_id') : null);
        }

        return $this->json($result);
    }

    #[Route('/suppliers/{id}/price-history', methods: ['GET'], requirements: ['id' => '\\d+'])]
    public function supplierPrices(int $id, Request $request): JsonResponse
    {
        return $this->json($this->inventory->supplierPrices($id, max(1, $request->query->getInt('page', 1)), min(100, max(1, $request->query->getInt('per_page', 15)))));
    }

    #[Route('/products/{id}/related-records', methods: ['GET'], requirements: ['id' => '\\d+'])]
    public function productRelatedRecords(int $id, Request $request, ProductRelatedRecords $records): JsonResponse
    {
        $this->inventory->getProduct($id);

        return $this->json($records->listing($id, max(1, $request->query->getInt('page', 1)), min(100, max(1, $request->query->getInt('per_page', 25)))));
    }

    #[Route('/{resource}/{id}', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(string $resource, int $id, PickABrickCatalog $catalog): JsonResponse
    {
        $record = $this->inventory->get($resource, $id);
        $data = $this->inventory->view($record);
        if ($record instanceof \App\Entity\Inventory\Document && 'stock-audits' === $resource) {
            $data['can_delete'] = $this->inventory->canDeleteStockCount($record);
        }
        if ('products' === $resource) {
            $data = $this->buckets->enrich([$data], includeWarehouses: true)[0];
            $data['pick_a_brick_prices'] = $catalog->forProduct($data);
        }

        return $this->json(['data' => $data]);
    }

    #[Route('/location-{resource}', methods: ['POST'], requirements: ['resource' => 'orders|purchase-orders'], priority: 10)]
    public function createLocationOrder(string $resource, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false])] Payload $payload): JsonResponse
    {
        if (null === $payload->stock_location_id) {
            throw new \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException('Choose an order location.');
        }

        return $this->create($resource, $payload);
    }

    #[Route('/{resource}', methods: ['POST'])]
    public function create(string $resource, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false])] Payload $payload): JsonResponse
    {
        return $this->json(['data' => $this->inventory->view($this->inventory->create($resource, $payload->values()))], 201);
    }

    #[Route('/{resource}/{id}', methods: ['PUT', 'PATCH'], requirements: ['id' => '\d+'])]
    public function update(string $resource, int $id, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false])] Payload $payload): JsonResponse
    {
        return $this->json(['data' => $this->inventory->view($this->inventory->update($resource, $id, $payload->values()))]);
    }

    #[Route('/{resource}/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(string $resource, int $id): JsonResponse
    {
        $this->inventory->delete($resource, $id);

        return new JsonResponse(null, 204);
    }

    #[Route('/{resource}/{id}/{action}', methods: ['POST'], requirements: ['resource' => 'orders|purchase-orders|stock-transfers|stock-audits', 'id' => '\d+', 'action' => 'close|reopen|cancel|process|ship|deliver|send|receive|prepare|complete|pay|refund|submit|approve|reject|revert-shipment'])]
    public function action(string $resource, int $id, string $action, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false])] Payload $payload = new Payload()): JsonResponse
    {
        return $this->json(['data' => $this->inventory->view($this->inventory->action($resource, $id, $action, $payload->values()))]);
    }
}
