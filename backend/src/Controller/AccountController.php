<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\Account\AccountPayload;
use App\Entity\Account\User;
use App\Security\Accounts;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerException;
use Symfony\Component\Mime\Email;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1', format: 'json')]
final class AccountController extends AbstractController
{
    public function __construct(private readonly Accounts $accounts)
    {
    }

    #[Route('/auth/login', methods: ['POST'])]
    public function login(): JsonResponse
    {
        $user = $this->account();

        return $this->privateJson(['token' => $this->accounts->openSession($user), 'user' => $this->view($user)]);
    }

    #[Route('/account', methods: ['GET'])]
    public function profile(): JsonResponse
    {
        return $this->privateJson(['user' => $this->view($this->account())]);
    }

    #[Route('/account', methods: ['PATCH'])]
    public function update(#[MapRequestPayload(acceptFormat: 'json')] AccountPayload $body): JsonResponse
    {
        $user = $this->account();
        $this->accounts->saveName($user, $body->name);

        return $this->privateJson(['user' => $this->view($user)]);
    }

    #[Route('/account/password', methods: ['POST'])]
    public function password(#[MapRequestPayload(acceptFormat: 'json')] AccountPayload $body): Response
    {
        $this->accounts->changePassword($this->account(), $body->current_password, $body->password);

        return new Response(status: 204, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/account/session', methods: ['DELETE'])]
    public function logout(Request $request): Response
    {
        if (preg_match('/^Bearer\s+(\S+)$/iD', $request->headers->get('Authorization', ''), $matches)) {
            $this->accounts->revokeSession($matches[1]);
        }

        return new Response(status: 204, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/admin/users', methods: ['POST'])]
    public function createUser(#[MapRequestPayload(acceptFormat: 'json')] AccountPayload $body): JsonResponse
    {
        $user = $this->accounts->create($body->email, $body->name, $body->password, admin: false, temporary: true);

        return $this->privateJson(['user' => $this->view($user)], 201);
    }

    #[Route('/auth/reset/request', methods: ['POST'])]
    public function requestReset(
        Request $request,
        #[MapRequestPayload(acceptFormat: 'json')] AccountPayload $body,
        #[Autowire(service: 'limiter.account_reset')] RateLimiterFactoryInterface $ipLimiter,
        #[Autowire(service: 'limiter.account_reset_email')] RateLimiterFactoryInterface $emailLimiter,
        #[Autowire(env: 'INVENTORY_APP_URL')] string $appUrl,
        #[Autowire(env: 'INVENTORY_MAIL_FROM')] string $from,
        MailerInterface $mailer,
        LoggerInterface $logger,
    ): JsonResponse {
        $appUrl = rtrim($appUrl, '/');
        if (!filter_var($appUrl, FILTER_VALIDATE_URL) || !preg_match('~^https?://[^/?#@]+$~iD', $appUrl) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            throw new ServiceUnavailableHttpException(message: 'Password reset email is not configured.');
        }
        $email = strtolower(trim($body->email ?? ''));
        if ($ipLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()
            && strlen($email) <= 180 && filter_var($email, FILTER_VALIDATE_EMAIL)
            && $emailLimiter->create(hash('sha256', $email))->consume()->isAccepted()
            && ($reset = $this->accounts->beginReset($email))) {
            $link = $appUrl.'/reset-password#token='.$reset['token'];
            try {
                $mailer->send((new Email())->from($from)->to($reset['email'])->subject('Reset your Brickventory password')
                    ->text("Open this link to reset your Brickventory password. It expires in 30 minutes.\n\n".$link."\n\nIf you did not request a reset, you can ignore this email."));
            } catch (TransportExceptionInterface|MessengerException) {
                $logger->error('Could not send the account password reset email.');
            }
        }

        return $this->privateJson(['message' => 'If an account matches that email, you’ll receive a password reset link.'], 202);
    }

    #[Route('/auth/reset/complete', methods: ['POST'])]
    public function completeReset(#[MapRequestPayload(acceptFormat: 'json')] AccountPayload $body): Response
    {
        $this->accounts->resetPassword($body->token, $body->password);

        return new Response(status: 204, headers: ['Cache-Control' => 'no-store']);
    }

    private function account(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('An account is required.');
        }

        return $user;
    }

    private function view(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'admin' => $user->admin, 'mustChangePassword' => $user->mustChangePassword];
    }

    private function privateJson(array $body, int $status = 200): JsonResponse
    {
        return $this->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
