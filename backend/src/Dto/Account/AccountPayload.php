<?php

declare(strict_types=1);

namespace App\Dto\Account;

final readonly class AccountPayload
{
    public function __construct(
        public ?string $name = null,
        public ?string $email = null,
        #[\SensitiveParameter] public ?string $password = null,
        #[\SensitiveParameter] public ?string $current_password = null,
        #[\SensitiveParameter] public ?string $token = null,
    ) {
    }
}
