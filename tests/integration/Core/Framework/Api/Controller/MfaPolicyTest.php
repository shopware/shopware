<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use OTPHP\TOTP;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Mfa\LocalMfa;
use Shopware\Core\Framework\Api\Mfa\MfaPolicy;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestUser;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class MfaPolicyTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    public function testRoleRequiresAuthorizedEnrollmentAndRejectsPriorRefresh(): void
    {
        $database = static::getContainer()->get(Connection::class);
        $user = TestUser::createNewTestUser($database, ['product:read']);
        $role = $user->getAclRoleId();
        $previous = $this->login($user, []);
        $client = $this->getBrowser(false);
        $admin = TestUser::createNewAdminTestUser($database);
        $url = '/api/_action/user/mfa-policy';
        $body = ['rules' => [['scope' => $role, 'minutes' => 1440]]];
        $client->jsonRequest('POST', $url, $body, ['HTTP_AUTHORIZATION' => 'Bearer ' . $previous['access_token']]);
        static::assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());

        $token = $this->login($admin, ['scope' => 'user-verified'])['access_token'];
        $client->jsonRequest('POST', $url, $body, ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        static::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        static::assertSame('mfa_enrollment_required', $this->login($user, ['mfa_action' => 'setup'])['error']);
        static::assertArrayNotHasKey('access_token', $this->login($user, ['grant_type' => 'refresh_token', 'refresh_token' => $previous['refresh_token']]));

        $ticket = static::getContainer()->get(LocalMfa::class)->reset($user->getUserId(), $admin->getUserId());
        $setup = $this->login($user, ['mfa_ticket' => $ticket]);
        static::assertSame('mfa_setup', $setup['error']);
        $this->confirm($user, $setup);
    }

    public function testBrowserProofIsBoundToUserAndDoesNotSlideOnLoginOrRefresh(): void
    {
        $database = static::getContainer()->get(Connection::class);
        $user = TestUser::createNewTestUser($database, ['product:read']);
        $policy = static::getContainer()->get(MfaPolicy::class);
        $policy->save([['scope' => $user->getAclRoleId(), 'minutes' => 60]], TestUser::createNewAdminTestUser($database)->getUserId());
        $ticket = static::getContainer()->get(LocalMfa::class)->reset($user->getUserId(), null);
        $setup = $this->login($user, ['mfa_ticket' => $ticket]);
        $this->confirm($user, $setup);
        $client = $this->getBrowser(false);
        $cookies = array_filter($client->getResponse()->headers->getCookies(), static fn (Cookie $cookie): bool => $cookie->getName() === '__Host-sw-admin-mfa');
        static::assertCount(1, $cookies);
        $cookie = array_values($cookies)[0];
        static::assertTrue($cookie->isHttpOnly());
        static::assertTrue($cookie->isSecure());
        $remembered = $this->login($user, []);
        static::assertArrayHasKey('access_token', $remembered);
        static::assertSame('mfa_required', $this->login($user, ['scope' => 'user-verified'])['error']);
        static::assertSame('mfa_required', $this->login($user, ['mfa_action' => 'setup'])['error']);
        $refreshed = $this->login($user, ['grant_type' => 'refresh_token', 'refresh_token' => $remembered['refresh_token']]);
        static::assertArrayHasKey('access_token', $refreshed);
        $id = Uuid::fromHexToBytes($user->getUserId());
        static::assertSame(1, (int) $database->fetchOne('SELECT COUNT(DISTINCT verified_at) FROM mfa_proof WHERE user_id = ?', [$id]));
        $database->update('user', ['last_updated_password_at' => null], ['id' => $id]);
        $database->executeStatement('UPDATE mfa_proof SET verified_at = verified_at - 3600 WHERE user_id = ?', [$id]);
        static::assertSame('mfa_required', $this->login($user, [])['error']);
        static::assertArrayNotHasKey('access_token', $this->login($user, ['grant_type' => 'refresh_token', 'refresh_token' => $refreshed['refresh_token']]));
    }

    public function testShortestRuleWinsIncludingZero(): void
    {
        $database = static::getContainer()->get(Connection::class);
        $user = TestUser::createNewTestUser($database, ['product:read']);
        $id = $user->getUserId();
        $admin = TestUser::createNewAdminTestUser($database);
        $this->confirm($admin, $this->login($admin, ['mfa_action' => 'setup']));
        $policy = static::getContainer()->get(MfaPolicy::class);
        static::assertNull($policy->maxAge($id));
        $policy->save([
            ['scope' => 'all', 'minutes' => 10080],
            ['scope' => 'admin', 'minutes' => 0],
            ['scope' => $user->getAclRoleId(), 'minutes' => 60],
        ], $admin->getUserId());
        static::assertSame(60, $policy->maxAge($id));
        static::assertSame(0, $policy->maxAge($admin->getUserId()));
        static::assertSame('mfa_required', $this->login($admin, [])['error']);
        $policy->save([['scope' => $user->getAclRoleId(), 'minutes' => null]], $admin->getUserId());
        static::assertSame(10080, $policy->maxAge($id));
    }

    public function testUnenrolledAdministratorCannotLockThemselvesOut(): void
    {
        $database = static::getContainer()->get(Connection::class);
        $admin = TestUser::createNewAdminTestUser($database);
        $policy = static::getContainer()->get(MfaPolicy::class);
        $this->expectException(ApiException::class);
        $policy->save([['scope' => 'admin', 'minutes' => 0]], $admin->getUserId());
    }

    /**
     * @param array<string, string> $setup
     */
    private function confirm(TestUser $user, array $setup): void
    {
        static::assertNotSame('', $setup['secret']);
        $response = $this->login($user, [
            'mfa_action' => 'confirm',
            'mfa_ticket' => $setup['ticket'],
            'totp' => TOTP::createFromSecret($setup['secret'])->now(),
        ]);
        static::assertArrayHasKey('access_token', $response);
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array<string, string>
     */
    private function login(TestUser $user, array $fields): array
    {
        $client = $this->getBrowser(false);
        $client->jsonRequest('POST', 'https://localhost/api/oauth/token', $fields + [
            'client_id' => 'administration',
            'grant_type' => 'password',
            'username' => $user->getName(),
            'password' => $user->getPassword(),
            'scope' => 'write',
        ]);
        $content = $client->getResponse()->getContent();
        static::assertNotFalse($content);

        return json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
    }
}
