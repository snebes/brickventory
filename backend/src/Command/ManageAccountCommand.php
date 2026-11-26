<?php

declare(strict_types=1);

namespace App\Command;

use App\Security\Accounts;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

#[AsCommand(name: 'inventory:user', description: 'Create an account or set its password.')]
final readonly class ManageAccountCommand
{
    public function __construct(private Accounts $accounts)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Email address used to sign in.')] string $email,
        #[Option(description: 'Display name for a new account.')] ?string $name = null,
        #[Option(description: 'Create an administrator.')] bool $admin = false,
        #[Option(description: 'Set the password for an existing account.')] bool $setPassword = false,
        #[Option(description: 'Read one password line from standard input.')] bool $passwordStdin = false,
    ): int {
        if (($setPassword && (null !== $name || $admin)) || (!$setPassword && !trim($name ?? ''))) {
            $io->error('Provide --name when creating an account. Use --set-password alone to change an existing account.');

            return Command::INVALID;
        }
        if ($passwordStdin) {
            $line = fgets(STDIN, 75);
            $password = false === $line ? '' : rtrim($line, "\r\n");
        } else {
            $password = $io->askQuestion((new Question('Password'))->setHidden(true)->setHiddenFallback(false));
            $confirmation = $io->askQuestion((new Question('Confirm password'))->setHidden(true)->setHiddenFallback(false));
            if (!is_string($password) || $password !== $confirmation) {
                $io->error('The passwords do not match.');

                return Command::INVALID;
            }
        }
        try {
            if ($setPassword) {
                $this->accounts->setPassword($email, $password);
            } else {
                $this->accounts->create($email, $name, $password, $admin, temporary: false);
            }
        } catch (HttpExceptionInterface $error) {
            $io->error($error->getMessage());

            return Command::FAILURE;
        }
        $io->success($setPassword ? 'Password set and existing sessions revoked.' : 'Account created.');

        return Command::SUCCESS;
    }
}
