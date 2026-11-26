<?php

declare(strict_types=1);

namespace App\Command;

use App\Inventory\SalesOrderSchemaBackfill;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'inventory:sales-orders:backfill', description: 'Inspect or resume normalized sales orders/fulfillments without reposting legacy stock.')]
final readonly class BackfillSalesOrdersCommand
{
    public function __construct(private SalesOrderSchemaBackfill $backfill)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Option(description: 'Apply the resumable backfill with order/fulfillment writers paused.')] bool $apply = false): int
    {
        $report = $this->backfill->inspect();
        $report['normalized_issues'] = $this->backfill->verify();
        $io->writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        if ($report['issues'] || $report['normalized_issues']) {
            return Command::FAILURE;
        }
        if ($apply) {
            $io->success($this->backfill->apply(fn ($id) => $io->writeln('Backfilled sales order '.$id)).' orders backfilled; stock quantities unchanged.');
        }

        return Command::SUCCESS;
    }
}
