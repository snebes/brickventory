<?php

declare(strict_types=1);

namespace App\MessageHandler\BrickLink;

use App\Message\BrickLink\SyncBrickLinkItemsMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class SyncBrickLinkItemsMessageHandler extends AbstractBrickLinkMessageHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function __invoke(SyncBrickLinkItemsMessage $message): void
    {
    }
}
