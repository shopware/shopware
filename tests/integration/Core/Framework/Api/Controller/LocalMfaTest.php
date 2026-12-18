<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use OTPHP\TOTP;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\SecretStore\RotateSecretsCommand;
use Shopware\Core\Framework\Adapter\SecretStore\SecretStore;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Mfa\LocalMfa;
use Shopware\Core\Framework\Api\Mfa\ResetMfaCommand;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\RateLimiter\DisableRateLimiterCompilerPass;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestUser;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1797590011ImportLegacyTotpSecrets;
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

    public function testLegacyCredentialRemainsRequiredAndReusesTheSeed(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $id = $connection->fetchOne('SELECT id FROM user WHERE username = \'admin\'');
        $owner = Uuid::fromBytesToHex($id);
        $otp = TOTP::generate();
        $ciphertext = $this->encryptLegacySecret($owner, $otp->getSecret());
        $connection->insert('user_totp', ['user_id' => $id, 'active' => 1, 'legacy_secret' => $ciphertext]);
        static::assertSame('mfa_required', $this->login([])['error']);
        static::assertArrayHasKey('access_token', $this->login(['totp' => $otp->now()]));
        static::assertNull($connection->fetchOne('SELECT legacy_secret FROM user_totp WHERE user_id = ?', [$id]));
        static::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM secret_store WHERE owner_id = ?', [$owner]));
    }

    public function testUpgradeMovesTheSecretBeforeLoginAndAcceptsTheExistingAuthenticator(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $id = $connection->fetchOne('SELECT id FROM user WHERE username = \'admin\'');
        $owner = Uuid::fromBytesToHex($id);
        $otp = TOTP::generate();
        $connection->insert('user_totp', [
            'user_id' => $id,
            'active' => 1,
            'legacy_secret' => $this->encryptLegacySecret($owner, $otp->getSecret()),
        ]);

        (new Migration1797590011ImportLegacyTotpSecrets())->update($connection);

        static::assertNull($connection->fetchOne('SELECT legacy_secret FROM user_totp WHERE user_id = ?', [$id]));
        static::assertSame($otp->getSecret(), static::getContainer()->get(SecretStore::class)->get('administration.totp', $owner));
        static::assertSame('mfa_required', $this->login([])['error']);
        static::assertArrayHasKey('access_token', $this->login(['totp' => $otp->now()]));
    }

    public function testRotationImportsActiveAndPendingSecretsBeforeAnyLogin(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $id = $connection->fetchOne('SELECT id FROM user WHERE username = \'admin\'');
        $owner = Uuid::fromBytesToHex($id);
        $otp = TOTP::generate();
        $pending = TOTP::generate();
        $connection->insert('user_totp', [
            'user_id' => $id,
            'active' => 1,
            'last_step' => 42,
            'setup_hash' => random_bytes(32),
            'setup_until' => 1800000000,
            'legacy_secret' => $this->encryptLegacySecret($owner, $otp->getSecret()),
            'legacy_pending' => $this->encryptLegacySecret($owner, $pending->getSecret(), pending: true),
        ]);
        $before = $connection->fetchAssociative('SELECT * FROM user_totp WHERE user_id = ?', [$id]);
        static::assertIsArray($before);

        $command = new CommandTester(static::getContainer()->get(RotateSecretsCommand::class));
        $command->execute([]);
        $command->assertCommandIsSuccessful();
        $before['legacy_secret'] = null;
        $before['legacy_pending'] = null;
        static::assertSame($before, $connection->fetchAssociative('SELECT * FROM user_totp WHERE user_id = ?', [$id]));
        static::assertStringContainsString('Imported 2 legacy secrets.', $command->getDisplay());
        $store = static::getContainer()->get(SecretStore::class);
        static::assertSame($otp->getSecret(), $store->get('administration.totp', $owner));
        static::assertSame($pending->getSecret(), $store->get('administration.totp.pending', $owner));

        $command->execute([]);
        $command->assertCommandIsSuccessful();
        static::assertStringContainsString('Imported 0 legacy secrets.', $command->getDisplay());
        static::assertSame('mfa_required', $this->login([])['error']);
        static::assertArrayHasKey('access_token', $this->login(['totp' => $otp->now()]));
    }

    public function testInvalidPendingCredentialRollsBackTheWholeImportBatch(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $owner = TestUser::createNewTestUser($connection)->getUserId();
        $id = Uuid::fromHexToBytes($owner);
        $active = $this->encryptLegacySecret($owner, 'seed');
        $invalid = random_bytes(64);
        $connection->insert('user_totp', ['user_id' => $id, 'active' => 1, 'legacy_secret' => $active, 'legacy_pending' => $invalid]);

        $command = new CommandTester(static::getContainer()->get(RotateSecretsCommand::class));
        try {
            $command->execute([]);
            static::fail('An unreadable legacy value must stop rotation.');
        } catch (ApiException $exception) {
            static::assertSame(ApiException::LEGACY_TOTP_IMPORT_FAILED, $exception->getErrorCode());
            static::assertStringContainsString($owner, $exception->getMessage());
        }
        static::assertSame([$active, $invalid], $connection->fetchNumeric('SELECT legacy_secret, legacy_pending FROM user_totp WHERE user_id = ?', [$id]));
        static::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM secret_store WHERE owner_id = ?', [$owner]));
    }

    private function encryptLegacySecret(string $owner, string $seed, bool $pending = false): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $seed,
            ($pending ? 'administration.totp.pending:' : 'administration.totp:') . $owner,
            $nonce,
            Hasher::hashSecretBinary('admin-auth:' . static::getContainer()->getParameter('kernel.secret'))
        );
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
