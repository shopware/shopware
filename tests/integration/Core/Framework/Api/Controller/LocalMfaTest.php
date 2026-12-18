<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use OTPHP\TOTP;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Mfa\LocalMfa;
use Shopware\Core\Framework\Api\Mfa\ResetMfaCommand;
use Shopware\Core\Framework\Api\Mfa\TotpSecrets;
use Shopware\Core\Framework\Api\OAuth\RefreshTokenRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\RateLimiter\DisableRateLimiterCompilerPass;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestUser;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class LocalMfaTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    public function testSetupAndReplayProtection(): void
    {
        $old = $this->login([]);
        static::assertArrayHasKey('access_token', $old);
        $setup = $this->login(['mfa_action' => 'setup']);
        static::assertSame('mfa_setup', $setup['error']);
        static::assertStringStartsWith('data:image/svg+xml;base64,', $setup['qr']);
        static::assertArrayNotHasKey('access_token', $setup);

        static::assertNotSame('', $setup['secret']);
        $otp = TOTP::createFromSecret($setup['secret']);
        $confirm = ['mfa_action' => 'confirm', 'mfa_ticket' => $setup['ticket']];
        static::assertSame('mfa_invalid', $this->login($confirm + ['totp' => 'invalid'])['error']);
        $code = $otp->now();
        $new = $this->login($confirm + ['totp' => $code]);
        static::assertArrayHasKey('access_token', $new);
        static::assertSame('mfa_expired', $this->login($confirm + ['totp' => $code])['error']);
        static::assertSame('mfa_required', $this->login([])['error']);
        static::assertSame('mfa_required', $this->login(['scope' => 'user-verified'])['error']);
        static::assertSame('mfa_invalid', $this->login(['totp' => $code])['error']);
        static::assertArrayNotHasKey('access_token', $this->login(['grant_type' => 'refresh_token', 'refresh_token' => $old['refresh_token']]));
        static::assertSame(Response::HTTP_UNAUTHORIZED, $this->readStatus($old['access_token']));
        static::assertSame(Response::HTTP_OK, $this->readStatus($new['access_token']));
    }

    public function testOnlyAVerifiedAdministratorCanResetAnotherUser(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $target = TestUser::createNewTestUser($connection);
        $url = '/api/_action/user/' . $target->getUserId() . '/reset-mfa';
        $client = $this->getBrowser(false);
        $token = $this->login([])['access_token'];
        $client->jsonRequest('POST', $url, [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        static::assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());
        static::assertArrayNotHasKey($target->getUserId(), static::getContainer()->get(LocalMfa::class)->states());
        $user = TestUser::createNewTestUser($connection);
        $token = $this->login(['scope' => 'user-verified', 'username' => $user->getName(), 'password' => $user->getPassword()])['access_token'];
        $client->jsonRequest('POST', $url, [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        static::assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());

        $token = $this->login(['scope' => 'user-verified'])['access_token'];
        $client->jsonRequest('POST', $url, [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        static::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        static::assertSame('mfa_reset_required', $this->login(['username' => $target->getName(), 'password' => $target->getPassword()])['error']);
    }

    public function testCodeLimitFollowsTheAccountAcrossSetupTicketsAndClientIps(): void
    {
        DisableRateLimiterCompilerPass::disableNoLimit();
        try {
            $setup = $this->login(['mfa_action' => 'setup']);
            $confirm = ['mfa_action' => 'confirm', 'mfa_ticket' => $setup['ticket']];
            static::assertSame('mfa_invalid', $this->login($confirm)['error']);
            for ($i = 0; $i < 5; ++$i) {
                static::assertSame('mfa_invalid', $this->login($confirm + ['totp' => 'invalid'])['error']);
            }

            static::assertArrayHasKey('access_token', $this->login([]));
            $newSetup = $this->login(['mfa_action' => 'setup']);
            static::assertSame('mfa_setup', $newSetup['error']);
            static::assertNotSame('', $newSetup['secret']);
            $response = $this->login([
                'mfa_action' => 'confirm',
                'mfa_ticket' => $newSetup['ticket'],
                'totp' => TOTP::createFromSecret($newSetup['secret'])->now(),
            ], ip: '192.0.2.1');
            static::assertSame('mfa_throttled', $response['error']);
            static::assertArrayNotHasKey('access_token', $response);

            $other = TestUser::createNewTestUser(static::getContainer()->get(Connection::class));
            $credentials = ['username' => $other->getName(), 'password' => $other->getPassword()];
            $setup = $this->login($credentials + ['mfa_action' => 'setup']);
            static::assertNotSame('', $setup['secret']);
            $response = $this->login($credentials + [
                'mfa_action' => 'confirm',
                'mfa_ticket' => $setup['ticket'],
                'totp' => TOTP::createFromSecret($setup['secret'])->now(),
            ]);
            static::assertArrayHasKey('access_token', $response);
        } finally {
            DisableRateLimiterCompilerPass::enableNoLimit();
            static::getContainer()->get('cache.rate_limiter')->clear();
        }
    }

    public function testSuccessfulConfirmationResetsTheLimitForSubsequentLogins(): void
    {
        DisableRateLimiterCompilerPass::disableNoLimit();
        try {
            $setup = $this->login(['mfa_action' => 'setup']);
            $confirm = ['mfa_action' => 'confirm', 'mfa_ticket' => $setup['ticket']];
            static::assertSame('mfa_invalid', $this->login($confirm + ['totp' => 'invalid'])['error']);
            static::assertNotSame('', $setup['secret']);
            $code = TOTP::createFromSecret($setup['secret'])->now();
            static::assertArrayHasKey('access_token', $this->login($confirm + ['totp' => $code]));

            static::assertSame('mfa_required', $this->login([])['error']);
            for ($i = 0; $i < 5; ++$i) {
                static::assertSame('mfa_invalid', $this->login(['totp' => 'invalid'])['error']);
            }
            static::assertSame('mfa_throttled', $this->login(['totp' => 'invalid', 'scope' => 'user-verified'])['error']);
        } finally {
            DisableRateLimiterCompilerPass::enableNoLimit();
            static::getContainer()->get('cache.rate_limiter')->clear();
        }
    }

    public function testResetTicketIsSingleUseAndNeverDisablesMfa(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $command = new CommandTester(new ResetMfaCommand($connection, static::getContainer()->get(LocalMfa::class)));
        $command->execute(['username' => 'admin'], ['interactive' => false]);
        $command->assertCommandIsSuccessful();
        $ticket = substr(trim($command->getDisplay()), -48);
        static::assertSame('mfa_reset_required', $this->login(['mfa_action' => 'setup'])['error']);
        static::assertSame('mfa_reset_required', $this->login(['mfa_ticket' => 'wrong'])['error']);
        $setup = $this->login(['mfa_ticket' => $ticket]);
        static::assertSame('mfa_setup', $setup['error']);
        static::assertSame('mfa_reset_required', $this->login(['mfa_ticket' => $ticket])['error']);
        static::assertNotSame('', $setup['secret']);
        $response = $this->login(['mfa_action' => 'confirm', 'mfa_ticket' => $setup['ticket'], 'totp' => TOTP::createFromSecret($setup['secret'])->now()]);
        static::assertArrayHasKey('access_token', $response);
        static::assertSame('mfa_required', $this->login([])['error']);
    }

    public function testRefreshValidationLocksTheTokenUntilRotationFinishes(): void
    {
        $params = static::getContainer()->get(Connection::class)->getParams();
        $reader = DriverManager::getConnection($params);
        $other = DriverManager::getConnection($params);
        $token = Uuid::randomHex();
        try {
            $other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
            $other->insert('refresh_token', [
                'id' => Uuid::randomBytes(),
                'user_id' => $other->fetchOne('SELECT id FROM user WHERE username = ?', ['admin']),
                'token_id' => $token,
                'issued_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'expires_at' => (new \DateTimeImmutable('+1 hour'))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ]);
            $reader->beginTransaction();
            static::assertFalse((new RefreshTokenRepository($reader))->isRefreshTokenRevoked($token));
            $this->expectException(LockWaitTimeoutException::class);
            $other->delete('refresh_token', ['token_id' => $token]);
        } finally {
            $reader->close();
            $other->delete('refresh_token', ['token_id' => $token]);
            $other->close();
        }
    }

    public function testEncryptedCredentialUsesExpectedLegacyFormat(): void
    {
        $setup = $this->login(['mfa_action' => 'setup']);
        static::assertNotSame('', $setup['secret']);
        $this->login(['mfa_action' => 'confirm', 'mfa_ticket' => $setup['ticket'], 'totp' => TOTP::createFromSecret($setup['secret'])->now()]);
        $connection = static::getContainer()->get(Connection::class);
        $row = $connection->fetchAssociative('SELECT user_id, totp_secrets FROM user_mfa JOIN user ON user.id = user_id WHERE username = \'admin\'');
        static::assertIsArray($row);
        $encrypted = $row['totp_secrets'];
        static::assertIsString($encrypted);
        static::assertStringNotContainsString($setup['secret'], $encrypted);
        $size = \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($encrypted, $size),
            'administration.totp:' . Uuid::fromBytesToHex($row['user_id']),
            substr($encrypted, 0, $size),
            Hasher::hashSecretBinary('admin-auth:' . static::getContainer()->getParameter('kernel.secret'))
        );
        static::assertIsString($plaintext);
        static::assertSame(['active' => $setup['secret']], json_decode($plaintext, true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testReplacementKeepsTheOldSeedUntilConfirmationAndResetClearsBoth(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $id = $connection->fetchOne('SELECT id FROM user WHERE username = \'admin\'');
        $owner = Uuid::fromBytesToHex($id);
        $secrets = static::getContainer()->get(TotpSecrets::class);
        $otp = TOTP::generate();
        $connection->insert('user_mfa', [
            'user_id' => $id,
            'active' => 1,
            'totp_secrets' => $secrets->encrypt($owner, $otp->getSecret(), pending: null),
        ]);

        $replacement = $this->login(['mfa_action' => 'setup', 'totp' => $otp->now()]);
        static::assertSame('mfa_setup', $replacement['error']);
        $encrypted = $connection->fetchOne('SELECT totp_secrets FROM user_mfa WHERE user_id = ?', [$id]);
        static::assertSame($otp->getSecret(), $secrets->decrypt($owner, $encrypted, pending: false));
        static::assertSame($replacement['secret'], $secrets->decrypt($owner, $encrypted, pending: true));

        static::getContainer()->get(LocalMfa::class)->reset($owner, null);
        static::assertNull($connection->fetchOne('SELECT totp_secrets FROM user_mfa WHERE user_id = ?', [$id]));
        static::assertSame('mfa_reset_required', $this->login([])['error']);
    }

    private function readStatus(string $access): int
    {
        $client = $this->getBrowser(false);
        $client->request('GET', '/api/_action/user/mfa', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $access]);

        return $client->getResponse()->getStatusCode();
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array<string, string>
     */
    private function login(array $fields, string $ip = '127.0.0.1'): array
    {
        $client = $this->getBrowser(false);
        $client->jsonRequest('POST', '/api/oauth/token', $fields + [
            'client_id' => 'administration',
            'grant_type' => 'password',
            'username' => 'admin',
            'password' => 'shopware',
            'scope' => 'write',
        ], ['REMOTE_ADDR' => $ip]);
        $content = $client->getResponse()->getContent();
        static::assertNotFalse($content);

        return json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
    }
}
