<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\Inventory\FulfillmentPayload;
use App\Dto\Inventory\FulfillmentQuery;
use App\Inventory\ItemFulfillments;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1', format: 'json', priority: 45)]
final class ItemFulfillmentController extends AbstractController
{
    #[Route('/orders/items/validate', methods: ['POST'])]
    public function validatePastedItems(#[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false])] \App\Dto\Inventory\PurchaseOrderPastePayload $payload, \App\Inventory\PurchaseOrderPasteValidator $validator): JsonResponse
    {
        $response = $this->json($validator->validate($payload, salesOrder: true));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/orders/items', methods: ['GET'])]
    public function items(#[MapQueryString(validationFailedStatusCode: 422, mapWhenEmpty: true)] \App\Dto\Inventory\PurchaseOrderItemQuery $query, \App\Inventory\SalesOrderItemLookup $lookup, \App\Inventory\InventoryBuckets $buckets): JsonResponse
    {
        $result = $lookup->search($query);
        if (null !== $query->stock_location_id) {
            $result['data'] = $buckets->enrich($result['data'], $query->stock_location_id);
        }

        return $this->json($result);
    }

    #[Route('/orders/fulfillment-queue', methods: ['GET'])]
    public function queue(#[MapQueryString(validationFailedStatusCode: 422, mapWhenEmpty: true)] FulfillmentQuery $query, ItemFulfillments $service): JsonResponse
    {
        return $this->json($service->queue($query));
    }

    #[Route('/orders/{id}/fulfillment-draft', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function draft(int $id, ItemFulfillments $service): JsonResponse
    {
        $r = $this->json(['data' => $service->draft($id)]);
        $r->headers->set('Cache-Control', 'no-store');

        return $r;
    }

    #[Route('/item-fulfillments', methods: ['GET'])]
    public function index(#[MapQueryString(validationFailedStatusCode: 422, mapWhenEmpty: true)] FulfillmentQuery $query, ItemFulfillments $service): JsonResponse
    {
        return $this->json($service->listing($query));
    }

    #[Route('/orders/{id}/item-fulfillments', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function related(int $id, #[MapQueryString(validationFailedStatusCode: 422, mapWhenEmpty: true)] FulfillmentQuery $query, ItemFulfillments $service): JsonResponse
    {
        return $this->json($service->listing(new FulfillmentQuery($query->page, $query->per_page, $query->search, $query->status, $id)));
    }

    #[Route('/item-fulfillments/{id}', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id, ItemFulfillments $service): JsonResponse
    {
        $r = $this->json(['data' => $service->view($service->get($id))]);
        $r->headers->set('Cache-Control', 'no-store');

        return $r;
    }

    #[Route('/orders/{id}/item-fulfillments', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function create(int $id, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false])] FulfillmentPayload $payload, ItemFulfillments $service): JsonResponse
    {
        return $this->json(['data' => $service->view($service->create($id, $payload->values()))], 201);
    }

    #[Route('/item-fulfillments/{id}', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(int $id, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false])] FulfillmentPayload $payload, ItemFulfillments $service): JsonResponse
    {
        return $this->json(['data' => $service->view($service->update($id, $payload->values()))]);
    }
}
