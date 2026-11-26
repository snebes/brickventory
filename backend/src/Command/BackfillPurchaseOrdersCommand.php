<?php

declare(strict_types=1);

namespace App\Command;

use App\Inventory\PurchaseOrderSchemaBackfill;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'inventory:purchase-orders:backfill', description: 'Inspect legacy purchasing data, or resume its normalized backfill without reposting stock.')]
final readonly class BackfillPurchaseOrdersCommand
{
    public function __construct(private PurchaseOrderSchemaBackfill $backfill)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Option(description: 'Apply the resumable backfill after a clean inspection; run with PO/receipt writers paused.')] bool $apply = false): int
    {
        $report = $this->backfill->inspect();
        $report['normalized_issues'] = $this->backfill->verify();
        $io->writeln(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        if ($report['issues'] || $report['normalized_issues']) {
            return Command::FAILURE;
        }
        if ($apply) {
            $count = $this->backfill->apply(fn ($id) => $io->writeln('Backfilled PO '.$id));
            $io->success($count.' purchase orders backfilled. No inventory was posted.');
        }

        return Command::SUCCESS;
    }
}
