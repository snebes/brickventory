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

    #[Route('/api/v1/dashboard/backorders/pick-a-brick', methods: ['GET'], priority: 20)]
    public function pickABrick(BackorderedInventory $inventory): StreamedResponse
    {
        return new StreamedResponse($inventory->writePickABrickCsv(...), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="lego-pick-a-brick.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    #[Route('/api/v1/dashboard/backorders/wanted-list', methods: ['GET'], priority: 20)]
    public function wantedList(BackorderedInventory $inventory): StreamedResponse
    {
        return new StreamedResponse($inventory->writeWantedList(...), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    #[Route('/api/v1/dashboard/backorders/table', methods: ['GET'], priority: 20)]
    public function backorderTable(BackorderedInventory $inventory): StreamedResponse
    {
        return new StreamedResponse(static function () use ($inventory): void {
            echo <<<'HTML'
                <!doctype html>
                <html lang="en"><head><meta charset="utf-8">
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <title>Backordered Inventory</title>
                <style>
                    body { font: 14px system-ui, sans-serif; margin: 2rem; color: #202834 }
                    table { width: 100%; border-collapse: collapse }
                    th, td { padding: .6rem; border-bottom: 1px solid #ccd3db; text-align: left }
                    :is(th, td):nth-child(n+3) { text-align: right; font-variant-numeric: tabular-nums }
                    tr { break-inside: avoid }
                </style></head>
                <body><h1>Backordered Inventory</h1>
                <table><thead><tr><th>SKU</th><th>Product</th><th>Available</th><th>On order</th><th>Quantity needed</th></tr></thead><tbody>
                HTML;
            foreach ($inventory->rows() as $item) {
                printf('<tr><td>%s</td><td>%s</td><td>%d</td><td>%d</td><td>%d</td></tr>',
                    htmlspecialchars($item['sku']), htmlspecialchars($item['name']),
                    $item['available_quantity'], $item['on_order_quantity'], $item['quantity_needed']);
            }
            echo '</tbody></table></body></html>';
        }, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
