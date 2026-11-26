<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\Inventory\ItemReceiptEditPayload;
use App\Dto\Inventory\ItemReceiptPayload;
use App\Dto\Inventory\ItemReceiptQuery;
use App\Inventory\InventoryService;
use App\Inventory\ItemReceiptEditing;
use App\Inventory\ItemReceipts;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1', format: 'json', priority: 40)]
final class ItemReceiptController extends AbstractController
{
    #[Route('/purchase-orders/{id}/receipt-draft', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function draft(int $id, ItemReceipts $receipts): JsonResponse
    {
        $response = $this->json(['data' => $receipts->draft($id)]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/item-receipts', methods: ['GET'])]
    public function index(#[MapQueryString(validationFailedStatusCode: 422, mapWhenEmpty: true)] ItemReceiptQuery $query, ItemReceipts $receipts): JsonResponse
    {
        return $this->json($receipts->listing($query));
    }

    #[Route('/purchase-orders/{id}/item-receipts', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function purchaseOrder(int $id, #[MapQueryString(validationFailedStatusCode: 422, mapWhenEmpty: true)] ItemReceiptQuery $query, ItemReceipts $receipts): JsonResponse
    {
        return $this->json($receipts->listing($query, $id));
    }

    #[Route('/item-receipts/{id}', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id, ItemReceipts $receipts): JsonResponse
    {
        return $this->json(['data' => $receipts->view($receipts->get($id))]);
    }

    #[Route('/item-receipts/{id}', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(int $id, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false])] ItemReceiptEditPayload $payload, ItemReceiptEditing $editing, ItemReceipts $receipts): JsonResponse
    {
        return $this->json(['data' => $receipts->view($editing->edit($id, $payload->values()))]);
    }

    #[Route('/purchase-orders/{id}/item-receipts', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function create(int $id, #[MapRequestPayload(acceptFormat: 'json', serializationContext: ['allow_extra_attributes' => false])] ItemReceiptPayload $payload, InventoryService $inventory, ItemReceipts $receipts): JsonResponse
    {
        return $this->json(['data' => $receipts->view($inventory->createItemReceipt($id, $payload->values()))], 201);
    }
}
