<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Account\User;
use App\Entity\Account\UserSession;
use App\Repository\AccountUserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

final readonly class Accounts
{
    public function __construct(
        private EntityManagerInterface $em,
        private AccountUserRepository $users,
        private UserPasswordHasherInterface $hasher,
    ) {
    }

    public function create(?string $email, ?string $name, #[\SensitiveParameter] ?string $password, bool $admin, bool $temporary): User
    {
        $user = new User();
        $user->email = strtolower(trim($email ?? ''));
        $this->rename($user, $name);
        if (strlen($user->email) > 180 || !filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            throw new UnprocessableEntityHttpException('Enter a valid email address.');
        }
        $user->admin = $admin;
        $user->mustChangePassword = $temporary;
        $user->setPasswordHash($this->hash($user, $password));
        try {
            $this->em->persist($user);
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ConflictHttpException('An account already uses this email address.');
        }

        return $user;
    }

    public function rename(User $user, ?string $name): void
    {
        $name = trim($name ?? '');
        if ('' === $name || mb_strlen($name) > 120) {
            throw new UnprocessableEntityHttpException('Enter a name of 1 to 120 characters.');
        }
        $user->name = $name;
    }

    public function saveName(User $user, ?string $name): void
    {
        $this->rename($user, $name);
        $this->em->flush();
    }

    public function openSession(User $user): string
    {
        $verifiedHash = $user->getPassword();

        return $this->em->wrapInTransaction(function () use ($user, $verifiedHash): string {
            $this->em->refresh($user, LockMode::PESSIMISTIC_WRITE);
            if (!hash_equals($verifiedHash, $user->getPassword())) {
                throw new BadCredentialsException('Credentials changed during sign-in.');
            }
            $this->em->createQuery('DELETE '.UserSession::class.' s WHERE s.user = :user AND s.expiresAt <= :now')
                ->setParameters(['user' => $user, 'now' => new \DateTimeImmutable()])
                ->execute();
            $token = 'bv_'.bin2hex(random_bytes(32));
            $session = new UserSession();
            $session->tokenHash = hash('sha256', $token);
            $session->user = $user;
            $session->expiresAt = new \DateTimeImmutable('+8 hours');
            $this->em->persist($session);

            return $token;
        });
    }

    public function sessionUser(#[\SensitiveParameter] string $token): ?User
    {
        if (!preg_match('/^bv_[a-f0-9]{64}$/D', $token)) {
            return null;
        }
        $session = $this->em->find(UserSession::class, hash('sha256', $token));

        return $session && $session->expiresAt > new \DateTimeImmutable() ? $session->user : null;
    }

    public function revokeSession(#[\SensitiveParameter] string $token): void
    {
        $session = $this->em->find(UserSession::class, hash('sha256', $token));
        if ($session) {
            $this->em->remove($session);
            $this->em->flush();
        }
    }

    public function changePassword(User $user, #[\SensitiveParameter] ?string $current, #[\SensitiveParameter] ?string $password): void
    {
        $this->em->wrapInTransaction(function () use ($user, $current, $password): void {
            $this->em->refresh($user, LockMode::PESSIMISTIC_WRITE);
            if (!$this->hasher->isPasswordValid($user, $current ?? '')) {
                throw new UnprocessableEntityHttpException('The current password is incorrect.');
            }
            $this->replacePassword($user, $password);
        });
    }

    public function setPassword(string $email, #[\SensitiveParameter] string $password): void
    {
        $user = $this->users->loadUserByIdentifier($email) ?? throw new NotFoundHttpException('Account not found.');
        $this->em->wrapInTransaction(function () use ($user, $password): void {
            $this->em->refresh($user, LockMode::PESSIMISTIC_WRITE);
            $this->replacePassword($user, $password);
        });
    }

    /** @return array{email: string, token: string}|null */
    public function beginReset(string $email): ?array
    {
        $user = $this->users->loadUserByIdentifier($email);
        if (!$user) {
            return null;
        }

        return $this->em->wrapInTransaction(function () use ($user): ?array {
            $this->em->refresh($user, LockMode::PESSIMISTIC_WRITE);
            if ($user->resetExpiresAt && $user->resetExpiresAt > new \DateTimeImmutable('+29 minutes')) {
                return null;
            }
            $token = 'br_'.bin2hex(random_bytes(32));
            $user->resetTokenHash = hash('sha256', $token);
            $user->resetExpiresAt = new \DateTimeImmutable('+30 minutes');

            return ['email' => $user->email, 'token' => $token];
        });
    }

    public function resetPassword(#[\SensitiveParameter] ?string $token, #[\SensitiveParameter] ?string $password): void
    {
        if (!preg_match('/^br_[a-f0-9]{64}$/D', $token ?? '')) {
            throw new UnprocessableEntityHttpException('This reset link is invalid or expired.');
        }
        $hash = hash('sha256', $token);
        $user = $this->users->findOneBy(['resetTokenHash' => $hash]);
        if (!$user) {
            throw new UnprocessableEntityHttpException('This reset link is invalid or expired.');
        }
        $this->em->wrapInTransaction(function () use ($hash, $user, $password): void {
            $this->em->refresh($user, LockMode::PESSIMISTIC_WRITE);
            if (!hash_equals($hash, $user->resetTokenHash ?? '') || !$user->resetExpiresAt || $user->resetExpiresAt <= new \DateTimeImmutable()) {
                throw new UnprocessableEntityHttpException('This reset link is invalid or expired.');
            }
            $this->replacePassword($user, $password);
        });
    }

    private function replacePassword(User $user, #[\SensitiveParameter] ?string $password): void
    {
        if (null !== $password && $this->hasher->isPasswordValid($user, $password)) {
            throw new UnprocessableEntityHttpException('Choose a password different from your current password.');
        }
        $user->setPasswordHash($this->hash($user, $password));
        $user->mustChangePassword = false;
        $user->resetTokenHash = null;
        $user->resetExpiresAt = null;
        $this->em->createQuery('DELETE '.UserSession::class.' s WHERE s.user = :user')
            ->setParameter('user', $user)
            ->execute();
    }

    private function hash(User $user, #[\SensitiveParameter] ?string $password): string
    {
        if (null === $password || mb_strlen($password) < 12 || strlen($password) > 72 || '' === trim($password) || str_contains($password, "\0")) {
            throw new UnprocessableEntityHttpException('Use at least 12 characters and at most 72 bytes for the password.');
        }

        return $this->hasher->hashPassword($user, $password);
    }
}
