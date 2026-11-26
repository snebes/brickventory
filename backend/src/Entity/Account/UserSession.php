<?php

declare(strict_types=1);

namespace App\Entity\Account;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'account_session')]
#[ORM\Index(name: 'account_session_expiry', columns: ['expires_at'])]
class UserSession
{
    #[ORM\Id, ORM\Column(length: 64)]
    public string $tokenHash;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public User $user;

    #[ORM\Column]
    public \DateTimeImmutable $expiresAt;
}
