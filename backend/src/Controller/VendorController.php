<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\Inventory\VendorPayload;
use App\Inventory\InventoryService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/vendors', format: 'json', priority: 40)]
final class VendorController extends AbstractController
{
    public function __construct(private readonly InventoryService $inventory)
    {
    }

    private function view(array $record): array
    {
        return ['id' => $record['id'], 'name' => $record['name']];
    }

    #[Route('', methods: ['GET'])]
    public function index(Request $r): JsonResponse
    {
        $result = $this->inventory->listing('suppliers', max(1, $r->query->getInt('page', 1)), min(100, max(1, $r->query->getInt('per_page', 20))), null, null, ['vendor_name_only' => true] + array_intersect_key($r->query->all(), array_flip(['search', 'is_active', 'sort_by', 'sort_dir'])));
        $result['data'] = array_map($this->view(...), $result['data']);

        return $this->json($result);
    }

    #[Route('/{id}', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): JsonResponse
    {
        return $this->json(['data' => $this->view($this->inventory->view($this->inventory->get('suppliers', $id)))]);
    }

    #[Route('', methods: ['POST'])]
    public function create(#[MapRequestPayload(serializationContext: ['allow_extra_attributes' => false])] VendorPayload $body): JsonResponse
    {
        return $this->json(['data' => $this->view($this->inventory->view($this->inventory->create('suppliers', ['name' => trim($body->name)])))], 201);
    }

    #[Route('/{id}', methods: ['PATCH', 'PUT'], requirements: ['id' => '\d+'])]
    public function update(int $id, #[MapRequestPayload(serializationContext: ['allow_extra_attributes' => false])] VendorPayload $body): JsonResponse
    {
        return $this->json(['data' => $this->view($this->inventory->view($this->inventory->update('suppliers', $id, ['name' => trim($body->name)])))]);
    }

    #[Route('/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id): Response
    {
        $this->inventory->delete('suppliers', $id);

        return new Response('', 204);
    }
}
