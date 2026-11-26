<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

final readonly class InventoryTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(
        #[Autowire(env: 'INVENTORY_API_TOKEN')]
        #[\SensitiveParameter]
        private string $token,
        private Accounts $accounts,
    ) {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        if ('' !== $this->token && hash_equals($this->token, $accessToken)) {
            return new UserBadge('inventory-api');
        }
        if ($user = $this->accounts->sessionUser($accessToken)) {
            return new UserBadge($user->getUserIdentifier(), static fn () => $user);
        }

        throw new BadCredentialsException('Invalid API token.');
    }
}
