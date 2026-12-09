<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\OAuth\Scope\UserVerifiedScope;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Integration\IntegrationCollection;
use Shopware\Core\System\Integration\IntegrationException;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
class IntegrationControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    protected function tearDown(): void
    {
        $this->resetBrowser();
    }

    public function testCreateIntegration(): void
    {
        $client = $this->getBrowser();
        $data = [
            'label' => 'integration',
            'accessKey' => AccessKeyHelper::generateAccessKey('integration'),
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
        ];

        $client->jsonRequest('POST', '/api/integration', $data);

        $response = $client->getResponse();

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    /**
     * @param array<string, list<string>>|null $allowlist
     */
    #[DataProvider('genericAllowlistWriters')]
    public function testGenericIntegrationUpdateRejectsMcpAllowlist(bool $admin, ?array $allowlist): void
    {
        $id = Uuid::randomHex();
        static::getContainer()->get('integration.repository')->create([[
            'id' => $id,
            'label' => 'original',
            'accessKey' => AccessKeyHelper::generateAccessKey('integration'),
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
        ]], Context::createDefaultContext());
        $browser = $this->getBrowser(true, [], $admin ? null : ['integration:update', 'api_action_integration_mcp-allowlist']);

        $browser->jsonRequest('PATCH', '/api/integration/' . $id, ['label' => 'changed', 'mcpAllowlist' => $allowlist]);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString('write-protected', (string) $response->getContent());
        static::assertSame(['label' => 'original', 'mcp_allowlist' => null], static::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT label, mcp_allowlist FROM integration WHERE id = UNHEX(:id)',
            ['id' => $id]
        ));
    }

    /**
     * @return iterable<string, array{bool, array<string, list<string>>|null}>
     */
    public static function genericAllowlistWriters(): iterable
    {
        yield 'administrator setting' => [true, ['tools' => ['shopware-entity-search']]];
        yield 'administrator clearing' => [true, null];
        yield 'non-admin setting with action privilege' => [false, ['tools' => ['shopware-entity-search']]];
        yield 'non-admin clearing with action privilege' => [false, null];
    }

    public function testGenericIntegrationCreationRejectsMcpAllowlist(): void
    {
        $id = Uuid::randomHex();
        $browser = $this->getBrowser();

        $browser->jsonRequest('POST', '/api/integration', [
            'id' => $id,
            'label' => 'integration',
            'accessKey' => AccessKeyHelper::generateAccessKey('integration'),
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
            'mcpAllowlist' => ['tools' => ['shopware-entity-search']],
        ]);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString('write-protected', (string) $response->getContent());
        static::assertFalse(static::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM integration WHERE id = UNHEX(:id)', ['id' => $id]));
    }

    public function testCreateIntegrationWithAdministratorRole(): void
    {
        $client = $this->getBrowser();

        $data = [
            'label' => 'integration',
            'accessKey' => AccessKeyHelper::generateAccessKey('integration'),
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
            'admin' => true,
        ];

        $client->jsonRequest('POST', '/api/integration', $data);

        $response = $client->getResponse();

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    public function testUpdateIntegration(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();

        $integration = [
            'id' => $ids->get('integration'),
            'label' => 'integration',
            'accessKey' => AccessKeyHelper::generateAccessKey('integration'),
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
            'admin' => false,
        ];

        static::getContainer()->get('integration.repository')
            ->create([$integration], $context);

        $client = $this->getBrowser();

        $client->jsonRequest(
            'PATCH',
            '/api/integration/' . $ids->get('integration'),
            ['admin' => true]
        );

        $response = $client->getResponse();

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());

        /** @var EntitySearchResult<IntegrationCollection> $assigned */
        $assigned = static::getContainer()->get('integration.repository')
            ->search(new Criteria([$ids->get('integration')]), $context);

        static::assertCount(1, $assigned->getEntities());
        $integration = $assigned->getEntities()->first();
        static::assertNotNull($integration);
        static::assertTrue($integration->getAdmin());
    }

    public function testPreventCreateIntegrationWithoutPermissions(): void
    {
        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], []);
        $client = $this->getBrowser();

        $data = [
            'label' => 'integration',
            'accessKey' => AccessKeyHelper::generateAccessKey('integration'),
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
        ];

        $client->jsonRequest('POST', '/api/integration', $data);

        $response = $client->getResponse();

        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testCreateIntegrationWithPermissionsAsNonAdmin(): void
    {
        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['integration:create']);
        $client = $this->getBrowser();

        $data = [
            'label' => 'integration',
            'accessKey' => AccessKeyHelper::generateAccessKey('integration'),
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
        ];

        $client->jsonRequest('POST', '/api/integration', $data);

        $response = $client->getResponse();

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    public function testPreventCreateIntegrationWithAdministratorRole(): void
    {
        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['integration:update']);
        $client = $this->getBrowser();

        $data = [
            'label' => 'integration',
            'accessKey' => AccessKeyHelper::generateAccessKey('integration'),
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
            'admin' => true,
        ];

        $client->jsonRequest('POST', '/api/integration', $data);

        $response = $client->getResponse();

        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testPreventUpdateIntegrationRolesAsNonAdmin(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();

        $integration = [
            'id' => $ids->get('integration'),
            'label' => 'integration',
            'accessKey' => AccessKeyHelper::generateAccessKey('integration'),
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
            'admin' => false,
        ];

        static::getContainer()->get('integration.repository')
            ->create([$integration], $context);

        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['integration:update']);
        $client = $this->getBrowser();

        $client->jsonRequest(
            'PATCH',
            '/api/integration/' . $ids->get('integration'),
            [
                'aclRoles' => [
                    ['id' => $ids->get('role-1'), 'name' => 'role-1'],
                    ['id' => $ids->get('role-2'), 'name' => 'role-2'],
                ],
            ]
        );

        $response = $client->getResponse();

        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testPreventUpdateIntegrationWithAdministratorRoleAsNonAdmin(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();

        $integration = [
            'id' => $ids->get('integration'),
            'label' => 'integration',
            'accessKey' => AccessKeyHelper::generateAccessKey('integration'),
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
            'admin' => false,
        ];

        static::getContainer()->get('integration.repository')
            ->create([$integration], $context);

        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['integration:create']);
        $client = $this->getBrowser();

        $client->jsonRequest(
            'PATCH',
            '/api/integration/' . $ids->get('integration'),
            ['admin' => true]
        );

        $response = $client->getResponse();

        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());

        /** @var EntitySearchResult<IntegrationCollection> $assigned */
        $assigned = static::getContainer()->get('integration.repository')
            ->search(new Criteria([$ids->get('integration')]), $context);

        static::assertCount(1, $assigned->getEntities());
        $integration = $assigned->getEntities()->first();
        static::assertNotNull($integration);
        static::assertFalse($integration->getAdmin());
    }

    public function testPreventUpdateAndDeleteOfAdminIntegrationAsNonAdmin(): void
    {
        $integrationId = $this->createIntegration(admin: true);
        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['integration:update', 'integration:delete']);

        $this->getBrowser()->jsonRequest('PATCH', '/api/integration/' . $integrationId, [
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
        ]);
        $this->assertAdminIntegrationChangeNotAllowed();

        $this->getBrowser()->jsonRequest('DELETE', '/api/integration/' . $integrationId);
        $this->assertAdminIntegrationChangeNotAllowed();
    }

    public function testUpdateRegularIntegrationAsNonAdmin(): void
    {
        $integrationId = $this->createIntegration(admin: false);
        $this->authorizeBrowser($this->getBrowser(), [UserVerifiedScope::IDENTIFIER], ['integration:update']);

        $this->getBrowser()->jsonRequest('PATCH', '/api/integration/' . $integrationId, [
            'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
    }

    private function createIntegration(bool $admin): string
    {
        $id = Uuid::randomHex();
        Context::createDefaultContext()->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($id, $admin): void {
            static::getContainer()->get('integration.repository')->create([[
                'id' => $id,
                'label' => 'integration',
                'accessKey' => AccessKeyHelper::generateAccessKey('integration'),
                'secretAccessKey' => AccessKeyHelper::generateSecretAccessKey(),
                'admin' => $admin,
            ]], $context);
        });

        return $id;
    }

    private function assertAdminIntegrationChangeNotAllowed(): void
    {
        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString(IntegrationException::ADMIN_INTEGRATION_CHANGE_NOT_ALLOWED, (string) $response->getContent());
    }
}
