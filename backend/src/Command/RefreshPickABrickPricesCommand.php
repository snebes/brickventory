<?php

declare(strict_types=1);

namespace App\Command;

use App\Inventory\PickABrickCatalog;
use App\Inventory\PickABrickImages;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:inventory:refresh-pick-a-brick', description: 'Refresh US Pick-A-Brick prices, availability and missing images from LEGO.')]
final readonly class RefreshPickABrickPricesCommand
{
    public function __invoke(
        PickABrickCatalog $catalog,
        PickABrickImages $images,
        SymfonyStyle $io,
        #[Option(description: 'Only download images missing from the stored catalog.')]
        bool $imagesOnly = false,
    ): int {
        if (!$imagesOnly) {
            $io->success(sprintf('Refreshed %d LEGO listings.', $catalog->refresh()));
        }

        $saved = $failed = 0;
        foreach ($images->downloadMissing() as $id => $ok) {
            if ($ok) {
                ++$saved;
            } else {
                ++$failed;
                $io->writeln("No usable image for $id.");
            }
            if (0 === ($saved + $failed) % 500) {
                $io->writeln("Saved $saved images, $failed unavailable.");
            }
        }
        $io->writeln("Saved $saved images, $failed unavailable.");

        return $failed ? 1 : 0;
    }
}
