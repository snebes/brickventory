<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Controller;

use App\Dto\Inventory\BackorderQuery;
use App\Inventory\BackorderedInventory;
use App\Inventory\DashboardService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

final class DashboardController extends AbstractController
{
    #[Route('/api/v1/dashboard', methods: ['GET'], priority: 20, format: 'json')]
    public function __invoke(DashboardService $dashboard): JsonResponse
    {
        $response = $this->json(['data' => $dashboard->overview()]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/api/v1/dashboard/backorders', methods: ['GET'], priority: 20, format: 'json')]
    public function backorders(#[MapQueryString(validationFailedStatusCode: 422, mapWhenEmpty: true)] BackorderQuery $query, BackorderedInventory $inventory): JsonResponse
    {
        $response = $this->json($inventory->page($query->page, $query->per_page, $query->sort, $query->direction));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/api/v1/dashboard/backorders/export', methods: ['GET'], priority: 20)]
    public function exportBackorders(BackorderedInventory $inventory): StreamedResponse
    {
        return new StreamedResponse(static function () use ($inventory): void {
            $stream = fopen('php://output', 'wb');
            fputcsv($stream, ['SKU', 'Name', 'Available quantity', 'Quantity needed'], escape: '');
            foreach ($inventory->rows() as $item) {
                // Escape user-controlled labels as in the existing product exports.
                $labels = array_map(static fn ($value) => preg_match('/^\s*[=+@-]/u', $value) ? "'".$value : $value, [$item['sku'], $item['name']]);
                fputcsv($stream, [...$labels, $item['available_quantity'], $item['quantity_needed']], escape: '');
            }
            fclose($stream);
        }, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="backordered-inventory.csv"', 'Cache-Control' => 'no-store']);
    }
}
