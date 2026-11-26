<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Account\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

final class AccountUserRepository extends ServiceEntityRepository implements UserLoaderInterface, PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function loadUserByIdentifier(string $identifier): ?User
    {
        return $this->findOneBy(['email' => strtolower(trim($identifier))]);
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, #[\SensitiveParameter] string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException();
        }

        $em = $this->getEntityManager();
        $changed = $em->createQuery('UPDATE '.User::class.' u SET u.passwordHash = :hash WHERE u.id = :id AND u.passwordHash = :previous')
            ->setParameters(['hash' => $newHashedPassword, 'id' => $user->id, 'previous' => $user->getPassword()])
            ->execute();
        if (0 === $changed) {
            throw new BadCredentialsException('Credentials changed during sign-in.');
        }
        $em->refresh($user);
    }
}
