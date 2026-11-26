<?php

declare(strict_types=1);

namespace App\Entity\Account;

use App\Repository\AccountUserRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: AccountUserRepository::class)]
#[ORM\Table(name: 'account_user')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 180, unique: true)]
    public string $email;

    #[ORM\Column(length: 120)]
    public string $name;

    #[ORM\Column(length: 255)]
    private string $passwordHash;

    #[ORM\Column]
    public bool $admin;

    #[ORM\Column]
    public bool $mustChangePassword;

    #[ORM\Column(length: 64, nullable: true, unique: true)]
    public ?string $resetTokenHash = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $resetExpiresAt = null;

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    public function getRoles(): array
    {
        if ($this->mustChangePassword) {
            return ['ROLE_ACCOUNT'];
        }

        return [$this->admin ? 'ROLE_ADMIN' : 'ROLE_USER'];
    }

    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    public function setPasswordHash(#[\SensitiveParameter] string $hash): void
    {
        $this->passwordHash = $hash;
    }

    public function eraseCredentials(): void
    {
    }
}
