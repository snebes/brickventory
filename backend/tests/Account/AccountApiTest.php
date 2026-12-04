<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Entity\Account\User;
use App\Entity\Account\UserSession;
use App\Entity\Inventory\SalesChannel;
use App\Security\Accounts;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AccountApiTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        foreach (['DATABASE_URL' => 'sqlite:///:memory:', 'INVENTORY_APP_URL' => 'https://inventory.example.test', 'INVENTORY_MAIL_FROM' => 'inventory@example.test', 'INVENTORY_API_TOKEN' => 'account-test-integration'] as $name => $value) {
            putenv($name.'='.$value);
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
        $this->client = self::createClient();
        $this->client->disableReboot();
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->getConfiguration()->setUseSchemaEditorApi(true);
        (new SchemaTool($em))->createSchema([$em->getClassMetadata(User::class), $em->getClassMetadata(UserSession::class), $em->getClassMetadata(SalesChannel::class)]);
    }

    public function testAdminCreatesATemporaryAccountAndOnlyNamedUsersCanManageTheirAccount(): void
    {
        $email = 'admin-'.bin2hex(random_bytes(4)).'@example.test';
        $accounts = self::getContainer()->get(Accounts::class);
        $accounts->create($email, 'Admin', 'Admin passphrase here', true, false);
        $this->call('POST', 'auth/login', ['email' => $email, 'password' => 'wrong'], 401);
        $admin = $this->login(strtoupper($email), 'Admin passphrase here');
        self::assertTrue($admin['user']['admin']);
        $db = self::getContainer()->get('doctrine')->getConnection();
        self::assertNotSame('Admin passphrase here', $db->fetchOne('SELECT password_hash FROM account_user'));
        self::assertSame(hash('sha256', $admin['token']), $db->fetchOne('SELECT token_hash FROM account_session'));

        $body = ['name' => 'Regular', 'email' => 'regular-'.bin2hex(random_bytes(4)).'@example.test', 'password' => 'Temporary passphrase here'];
        $this->call('POST', 'admin/users', $body, 403, 'account-test-integration');
        $created = $this->call('POST', 'admin/users', $body, 201, $admin['token'])['user'];
        self::assertFalse($created['admin']);
        self::assertTrue($created['mustChangePassword']);
        self::assertArrayNotHasKey('password', $created);
        $this->call('POST', 'admin/users', $body, 409, $admin['token']);

        $temporary = $this->login($body['email'], $body['password'])['token'];
        $this->call('GET', 'products', [], 403, $temporary);
        $this->call('PATCH', 'account', ['name' => 'Too early'], 403, $temporary);
        $this->call('POST', 'admin/users', $body, 403, $temporary);
        self::assertTrue($this->call('GET', 'account', [], 200, $temporary)['user']['mustChangePassword']);
        $this->call('POST', 'account/password', ['current_password' => $body['password'], 'password' => $body['password']], 422, $temporary);
        $this->call('POST', 'account/password', ['current_password' => $body['password'], 'password' => 'Changed passphrase now'], 204, $temporary);
        $this->call('GET', 'account', [], 401, $temporary);
        $this->call('POST', 'auth/login', ['email' => $body['email'], 'password' => $body['password']], 401);

        $regular = $this->login($body['email'], 'Changed passphrase now');
        self::assertFalse($regular['user']['mustChangePassword']);
        $this->call('GET', 'sales-channels', [], 200, $regular['token']);
        $this->call('POST', 'admin/users', $body, 403, $regular['token']);
        self::assertSame('Updated name', $this->call('PATCH', 'account', ['name' => 'Updated name'], 200, $regular['token'])['user']['name']);
        $expired = $this->login($body['email'], 'Changed passphrase now')['token'];
        $db->update('account_session', ['expires_at' => '2000-01-01 00:00:00'], ['token_hash' => hash('sha256', $expired)]);
        $this->call('GET', 'account', [], 401, $expired);
        $this->call('DELETE', 'account/session', [], 204, $regular['token']);
        $this->call('GET', 'account', [], 401, $regular['token']);
    }

    public function testPasswordResetIsSingleUseAndRevokesExistingSessions(): void
    {
        $email = 'reset-'.bin2hex(random_bytes(4)).'@example.test';
        $accounts = self::getContainer()->get(Accounts::class);
        $accounts->create($email, 'Reset User', 'Original passphrase', false, false);
        $token = $this->login($email, 'Original passphrase')['token'];
        $unknown = $this->call('POST', 'auth/reset/request', ['email' => 'missing-'.bin2hex(random_bytes(4)).'@example.test'], 202);
        $known = $this->call('POST', 'auth/reset/request', ['email' => $email], 202);
        self::assertSame($unknown, $known);
        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        $text = $mail->getTextBody() ?? '';
        self::assertMatchesRegularExpression('~https://inventory\.example\.test/reset-password#token=br_[a-f0-9]{64}~', $text);
        preg_match('/br_[a-f0-9]{64}/', $text, $matches);
        $reset = $matches[0];
        $db = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame(hash('sha256', $reset), $db->fetchOne('SELECT reset_token_hash FROM account_user'));

        $body = ['token' => $reset, 'password' => 'New reset passphrase'];
        $this->call('POST', 'auth/reset/complete', $body, 204);
        $this->call('POST', 'auth/reset/complete', $body, 422);
        $this->call('GET', 'account', [], 401, $token);
        $this->login($email, 'New reset passphrase');
    }

    public function testLoginThrottlingAppliesAcrossEmailCaseVariants(): void
    {
        $email = 'throttle-'.bin2hex(random_bytes(4)).'@example.test';
        self::getContainer()->get(Accounts::class)->create($email, 'Throttled User', 'Valid long passphrase', false, false);
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $this->call('POST', 'auth/login', ['email' => $email, 'password' => 'wrong'], 401);
        }

        $result = $this->call('POST', 'auth/login', ['email' => strtoupper($email), 'password' => 'Valid long passphrase'], 401);
        self::assertStringContainsString('Too many failed login attempts', $result['error']);
    }

    private function login(string $email, string $password): array
    {
        return $this->call('POST', 'auth/login', ['email' => $email, 'password' => $password], 200);
    }

    private function call(string $method, string $path, array $body, int $status, ?string $token = null): array
    {
        $this->client->jsonRequest($method, '/api/v1/'.$path, $body, $token ? ['HTTP_AUTHORIZATION' => 'Bearer '.$token] : []);
        self::assertResponseStatusCodeSame($status, $this->client->getResponse()->getContent());

        return json_decode($this->client->getResponse()->getContent(), true) ?? [];
    }
}
