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
        $body = ['rules' => [['scope' => $role, 'enabled' => true]]];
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

    public function testEachPasswordLoginRequiresTotpAndAnAuthenticatedSessionCanRefresh(): void
    {
        $database = static::getContainer()->get(Connection::class);
        $user = TestUser::createNewTestUser($database, ['product:read']);
        $admin = TestUser::createNewAdminTestUser($database);
        $policy = static::getContainer()->get(MfaPolicy::class);
        $policy->save([['scope' => $user->getAclRoleId(), 'enabled' => true]], $admin->getUserId());
        $ticket = static::getContainer()->get(LocalMfa::class)->reset($user->getUserId(), null);
        $setup = $this->login($user, ['mfa_ticket' => $ticket]);
        $session = $this->confirm($user, $setup);
        static::assertSame([], $this->getBrowser(false)->getResponse()->headers->getCookies());
        static::assertSame('mfa_required', $this->login($user, [])['error']);
        static::assertSame('mfa_required', $this->login($user, ['scope' => 'user-verified'])['error']);
        static::assertSame('mfa_required', $this->login($user, ['mfa_action' => 'setup'])['error']);
        for ($i = 0; $i < 2; ++$i) {
            $session = $this->login($user, ['grant_type' => 'refresh_token', 'refresh_token' => $session['refresh_token']]);
            static::assertArrayHasKey('access_token', $session);
        }
        static::assertSame('mfa_required', $this->login($user, [])['error']);
    }

    public function testAnyMatchingRuleRequiresAnAuthenticator(): void
    {
        $database = static::getContainer()->get(Connection::class);
        $user = TestUser::createNewTestUser($database, ['product:read']);
        $id = $user->getUserId();
        $admin = TestUser::createNewAdminTestUser($database);
        $this->confirm($admin, $this->login($admin, ['mfa_action' => 'setup']));
        $policy = static::getContainer()->get(MfaPolicy::class);
        static::assertFalse($policy->isRequired($id));
        $policy->save([
            ['scope' => 'admin', 'enabled' => true],
            ['scope' => $user->getAclRoleId(), 'enabled' => true],
        ], $admin->getUserId());
        static::assertTrue($policy->isRequired($id));
        static::assertTrue($policy->isRequired($admin->getUserId()));
        $policy->save([['scope' => 'all', 'enabled' => true]], $admin->getUserId());
        $policy->save([['scope' => $user->getAclRoleId(), 'enabled' => false]], $admin->getUserId());
        static::assertTrue($policy->isRequired($id));
        $policy->save([['scope' => 'all', 'enabled' => false]], $admin->getUserId());
        static::assertFalse($policy->isRequired($id));
        static::assertTrue($policy->isRequired($admin->getUserId()));
    }

    public function testUnenrolledAdministratorCannotLockThemselvesOut(): void
    {
        $database = static::getContainer()->get(Connection::class);
        $admin = TestUser::createNewAdminTestUser($database);
        $policy = static::getContainer()->get(MfaPolicy::class);
        $this->expectException(ApiException::class);
        $policy->save([['scope' => 'admin', 'enabled' => true]], $admin->getUserId());
    }

    /**
     * @param array<string, string> $setup
     *
     * @return array<string, string>
     */
    private function confirm(TestUser $user, array $setup): array
    {
        static::assertNotSame('', $setup['secret']);
        $response = $this->login($user, [
            'mfa_action' => 'confirm',
            'mfa_ticket' => $setup['ticket'],
            'totp' => TOTP::createFromSecret($setup['secret'])->now(),
        ]);
        static::assertArrayHasKey('access_token', $response);

        return $response;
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
