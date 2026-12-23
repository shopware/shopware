<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\AllowList;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistProvider;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpAllowlistProvider::class)]
class McpAllowlistProviderTest extends TestCase
{
    public function testReturnsListedToolsWhenAllowlistIsSet(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('{"tools":["shopware-entity-search","shopware-entity-schema"],"resources":null,"prompts":null}');

        $provider = new McpAllowlistProvider($connection, $this->requestStackWithKey());

        $result = $provider->forCurrentRequest();
        static::assertSame(['shopware-entity-search', 'shopware-entity-schema'], $result->tools);
        static::assertSame([], $result->resources);
        static::assertSame([], $result->prompts);
    }

    public function testToolsForCurrentRequestDelegatesToForCurrentRequest(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('{"tools":["tool-a"],"resources":null,"prompts":null}');

        $provider = new McpAllowlistProvider($connection, $this->requestStackWithKey());

        static::assertSame(['tool-a'], $provider->toolsForCurrentRequest());
        static::assertSame([], $provider->resourcesForCurrentRequest());
        static::assertSame([], $provider->promptsForCurrentRequest());
    }

    public function testResourcesAndPromptsAreFiltered(): void
    {
        $json = json_encode([
            'tools' => null,
            'resources' => ['shopware://entities'],
            'prompts' => ['shopware-context'],
        ], \JSON_THROW_ON_ERROR);

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn($json);

        $provider = new McpAllowlistProvider($connection, $this->requestStackWithKey());

        $result = $provider->forCurrentRequest();
        static::assertSame([], $result->tools);
        static::assertSame(['shopware://entities'], $result->resources);
        static::assertSame(['shopware-context'], $result->prompts);
    }

    public function testExpandsDirectDependenciesIntoToolAllowlist(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('{"tools":["shopware-entity-search"],"resources":null,"prompts":null}');

        $provider = new McpAllowlistProvider($connection, $this->requestStackWithKey(), [
            'shopware-entity-search' => ['shopware-entity-schema'],
        ]);

        $result = $provider->forCurrentRequest();
        static::assertNotNull($result->tools);
        static::assertContains('shopware-entity-search', $result->tools);
        static::assertContains('shopware-entity-schema', $result->tools);
    }

    public function testExpandsTransitiveDependencies(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('{"tools":["shopware-entity-delete"],"resources":null,"prompts":null}');

        $provider = new McpAllowlistProvider($connection, $this->requestStackWithKey(), [
            'shopware-entity-delete' => ['shopware-entity-search'],
            'shopware-entity-search' => ['shopware-entity-schema'],
        ]);

        $result = $provider->forCurrentRequest();
        static::assertNotNull($result->tools);
        static::assertContains('shopware-entity-delete', $result->tools);
        static::assertContains('shopware-entity-search', $result->tools);
        static::assertContains('shopware-entity-schema', $result->tools);
    }

    public function testDoesNotDuplicateToolsAlreadyInAllowlist(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('{"tools":["shopware-entity-search","shopware-entity-schema"],"resources":null,"prompts":null}');

        $provider = new McpAllowlistProvider($connection, $this->requestStackWithKey(), [
            'shopware-entity-search' => ['shopware-entity-schema'],
        ]);

        $result = $provider->forCurrentRequest();
        static::assertNotNull($result->tools);
        static::assertSame(array_unique($result->tools), $result->tools);
        static::assertCount(2, $result->tools);
    }

    public function testReturnsEmptyToolsArrayWhenToolsAllowlistIsEmptyJsonArray(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('{"tools":[],"resources":null,"prompts":null}');

        $provider = new McpAllowlistProvider($connection, $this->requestStackWithKey());

        $result = $provider->forCurrentRequest();
        static::assertSame([], $result->tools);
    }

    public function testForAccessKeyReturnsAllowlistForValidKey(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('{"tools":["shopware-entity-search","shopware-entity-schema"],"resources":null,"prompts":null}');

        $provider = new McpAllowlistProvider($connection, new RequestStack());

        $result = $provider->forAccessKey('SWIA-test');
        static::assertSame(['shopware-entity-search', 'shopware-entity-schema'], $result->tools);
    }

    public function testForAccessKeyExpandsDependencies(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('{"tools":["shopware-entity-delete"],"resources":null,"prompts":null}');

        $provider = new McpAllowlistProvider($connection, new RequestStack(), [
            'shopware-entity-delete' => ['shopware-entity-search'],
        ]);

        $result = $provider->forAccessKey('SWIA-test');
        static::assertNotNull($result->tools);
        static::assertContains('shopware-entity-delete', $result->tools);
        static::assertContains('shopware-entity-search', $result->tools);
    }

    public function testPerTypeValueOfTheWrongShapeIsBlockedRatherThanUnrestricted(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('{"tools":"not-an-array","resources":null,"prompts":null}');

        $provider = new McpAllowlistProvider($connection, $this->requestStackWithKey());

        $result = $provider->forCurrentRequest();
        static::assertSame([], $result->tools);
        static::assertSame([], $result->resources);
        static::assertSame([], $result->prompts);
    }

    // --- Bearer JWT, client_credentials ---

    public function testBearerJwtClientCredentialsUsesIntegrationAllowlist(): void
    {
        // For client_credentials grants, SymfonyBearerTokenValidator sets ATTRIBUTE_OAUTH_CLIENT_ID
        // to the integration's access key (SWIA...) from the JWT aud claim. No ATTRIBUTE_OAUTH_USER_ID
        // is set. The result is identical to a direct integration access key request.
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')
            ->willReturn('{"tools":["cc-tool"],"resources":null,"prompts":null}');
        $connection->expects($this->never())->method('fetchAssociative');

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, 'SWIAtestintegrationkey00');
        // No ATTRIBUTE_OAUTH_USER_ID — distinguishes this from a password-grant JWT.

        $stack = new RequestStack();
        $stack->push($request);

        $result = (new McpAllowlistProvider($connection, $stack))->forCurrentRequest();

        static::assertSame(['cc-tool'], $result->tools);
        static::assertSame([], $result->resources);
        static::assertSame([], $result->prompts);
    }

    // --- forUserId / bearer JWT ---

    public function testBearerJwtPasswordGrantUsesUserAllowlist(): void
    {
        $userId = Uuid::randomHex();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn([
            'mcp_allowlist' => '{"tools":["bearer-tool"],"resources":null,"prompts":null}',
            'admin' => false,
        ]);

        // 'administration' is the OAuth client_id for password-grant JWTs — not a valid SWIA/SWUA key.
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, 'administration');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_USER_ID, $userId);

        $stack = new RequestStack();
        $stack->push($request);

        $result = (new McpAllowlistProvider($connection, $stack))->forCurrentRequest();

        static::assertSame(['bearer-tool'], $result->tools);
        static::assertSame([], $result->resources);
        static::assertSame([], $result->prompts);
    }

    public function testAdminUserAlwaysUnrestrictedRegardlessOfAllowlist(): void
    {
        $userId = Uuid::randomHex();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn([
            'mcp_allowlist' => '{"tools":["restricted-tool"],"resources":null,"prompts":null}',
            'admin' => true,
        ]);

        $result = (new McpAllowlistProvider($connection, new RequestStack()))->forUserId($userId);

        static::assertNull($result->tools);
        static::assertNull($result->resources);
        static::assertNull($result->prompts);
    }

    public function testUserAccessKeyPathLooksUpUserAndAppliesAllowlist(): void
    {
        $userId = Uuid::randomHex();
        $userIdBytes = Uuid::fromHexToBytes($userId);

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn($userIdBytes);
        $connection->method('fetchAssociative')->willReturn([
            'mcp_allowlist' => '{"tools":["user-key-tool"],"resources":null,"prompts":null}',
            'admin' => false,
        ]);

        $result = (new McpAllowlistProvider($connection, $this->requestStackWithKey('SWUAtestuseraccesskey00')))->forCurrentRequest();

        static::assertSame(['user-key-tool'], $result->tools);
    }

    // --- Copilot intersection ---

    public function testCopilotIntersectsIntegrationAndUserAllowlists(): void
    {
        $appUserId = Uuid::randomHex();

        $connection = static::createStub(Connection::class);
        // Integration allowlist: tools A + B
        $connection->method('fetchOne')
            ->willReturn('{"tools":["tool-a","tool-b"],"resources":null,"prompts":null}');
        // User allowlist: tools B + C
        $connection->method('fetchAssociative')
            ->willReturn([
                'mcp_allowlist' => '{"tools":["tool-b","tool-c"],"resources":null,"prompts":null}',
                'admin' => false,
            ]);

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, 'SWIAtestintegrationkey00');
        $request->headers->set(PlatformRequest::HEADER_APP_USER_ID, $appUserId);

        $stack = new RequestStack();
        $stack->push($request);

        $result = (new McpAllowlistProvider($connection, $stack))->forCurrentRequest();

        // Intersection: only tool-b is in both allowlists.
        static::assertSame(['tool-b'], $result->tools);
    }

    /**
     * @param list<string>|null $integration
     * @param list<string>|null $user
     * @param list<string>|null $expected
     */
    #[DataProvider('resourceIntersections')]
    public function testCopilotIntersectsTheResourceAllowlistsByTemplate(?array $integration, ?array $user, ?array $expected): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')
            ->willReturn((string) json_encode(['tools' => null, 'resources' => $integration, 'prompts' => null]));
        $connection->method('fetchAssociative')
            ->willReturn([
                'mcp_allowlist' => (string) json_encode(['tools' => null, 'resources' => $user, 'prompts' => null]),
                'admin' => false,
            ]);

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, 'SWIAtestintegrationkey00');
        $request->headers->set(PlatformRequest::HEADER_APP_USER_ID, Uuid::randomHex());

        $stack = new RequestStack();
        $stack->push($request);

        $result = (new McpAllowlistProvider($connection, $stack))->forCurrentRequest();

        static::assertSame($expected, $result->resources);
    }

    /**
     * @return iterable<string, array{list<string>|null, list<string>|null, list<string>|null}>
     */
    public static function resourceIntersections(): iterable
    {
        $template = 'shopware://openapi/admin/entity/{entity}';
        $product = 'shopware://openapi/admin/entity/product';
        $category = 'shopware://openapi/admin/entity/category';

        yield 'template of the integration covers a concrete URI of the user' => [[$template], [$product], [$product]];
        yield 'template of the user covers a concrete URI of the integration' => [[$product], [$template], [$product]];
        yield 'the same template on both sides stays the template' => [[$template], [$template], [$template]];
        yield 'a template with another placeholder name is kept from both sides' => [[$template], ['shopware://openapi/admin/entity/{name}'], [$template, 'shopware://openapi/admin/entity/{name}']];
        yield 'only the concrete URIs the template covers remain' => [[$template, 'shopware://currencies'], [$product, 'shopware://shops'], [$product]];
        yield 'a template covers several concrete URIs' => [[$template], [$product, $category, 'shopware://currencies'], [$product, $category]];
        yield 'the same concrete URI on both sides is listed once' => [[$product], [$product], [$product]];
        yield 'different concrete URIs leave nothing' => [[$product], [$category], []];
        yield 'a template does not cover a URI of another template' => [[$template], ['shopware://openapi/store/entity/product'], []];
        yield 'a template does not cover a deeper path' => [[$template], [$product . '/extra'], []];
        yield 'a missing list of the integration allows nothing' => [null, [$template, $product], []];
        yield 'a missing list of the user allows nothing' => [[$product], null, []];
        yield 'an empty list leaves nothing' => [[], [$template], []];
        yield 'a broader template keeps the narrower template it covers' => [['shopware://openapi/{api}/entity/{entity}'], [$template], [$template]];
        yield 'a template whose placeholder spans a slash is no URI of a two-segment template' => [['shopware://x/{p/q}'], ['shopware://x/{a}/{b}'], []];
        yield 'a template is not covered by a narrower template' => [[$template], ['shopware://openapi/admin/entity/p{entity}'], ['shopware://openapi/admin/entity/p{entity}']];
    }

    public function testAppUserIdHeaderUuidIsPassedToUserLookup(): void
    {
        // The UUID from sw-app-user-id must be converted to bytes and passed to the user table
        // query exactly. A wrong UUID would resolve a different user's allowlist.
        $appUserId = Uuid::randomHex();
        $capturedParams = null;

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')
            ->willReturn('{"tools":["tool-a","tool-b"],"resources":null,"prompts":null}');
        $connection->method('fetchAssociative')
            ->willReturnCallback(function (string $sql, array $params) use (&$capturedParams): array {
                $capturedParams = $params;

                return ['mcp_allowlist' => '{"tools":["tool-b"],"resources":null,"prompts":null}', 'admin' => false];
            });

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, 'SWIAtestintegrationkey00');
        $request->headers->set(PlatformRequest::HEADER_APP_USER_ID, $appUserId);

        $stack = new RequestStack();
        $stack->push($request);

        (new McpAllowlistProvider($connection, $stack))->forCurrentRequest();

        static::assertNotNull($capturedParams);
        static::assertSame(Uuid::fromHexToBytes($appUserId), $capturedParams['id']);
    }

    public function testInvalidAppUserIdHeaderIsIgnoredAndIntegrationAllowlistApplies(): void
    {
        // sw-app-user-id must be a valid UUID hex string. An arbitrary string must be silently
        // ignored so the request falls back to the integration-only allowlist.
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')
            ->willReturn('{"tools":["integration-tool"],"resources":null,"prompts":null}');
        $connection->expects($this->never())->method('fetchAssociative');

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, 'SWIAtestintegrationkey00');
        $request->headers->set(PlatformRequest::HEADER_APP_USER_ID, 'not-a-valid-uuid');

        $stack = new RequestStack();
        $stack->push($request);

        $result = (new McpAllowlistProvider($connection, $stack))->forCurrentRequest();

        static::assertSame(['integration-tool'], $result->tools);
    }

    public function testCopilotIntersectionWithBothEmptyArrayIsEmpty(): void
    {
        $appUserId = Uuid::randomHex();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')
            ->willReturn('{"tools":[],"resources":null,"prompts":null}');
        $connection->method('fetchAssociative')->willReturn([
            'mcp_allowlist' => '{"tools":[],"resources":null,"prompts":null}',
            'admin' => false,
        ]);

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, 'SWIAtestintegrationkey00');
        $request->headers->set(PlatformRequest::HEADER_APP_USER_ID, $appUserId);

        $stack = new RequestStack();
        $stack->push($request);

        $result = (new McpAllowlistProvider($connection, $stack))->forCurrentRequest();

        static::assertSame([], $result->tools);
    }

    public function testCopilotAdminUserBypassesIntersection(): void
    {
        $appUserId = Uuid::randomHex();

        $connection = static::createStub(Connection::class);
        // Integration restricts to tool-b only.
        $connection->method('fetchOne')
            ->willReturn('{"tools":["tool-b"],"resources":null,"prompts":null}');
        // User is admin — should bypass, giving null (unrestricted) for user side.
        $connection->method('fetchAssociative')->willReturn([
            'mcp_allowlist' => '{"tools":["tool-a"]}',
            'admin' => true,
        ]);

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, 'SWIAtestintegrationkey00');
        $request->headers->set(PlatformRequest::HEADER_APP_USER_ID, $appUserId);

        $stack = new RequestStack();
        $stack->push($request);

        $result = (new McpAllowlistProvider($connection, $stack))->forCurrentRequest();

        // [tool-b] ∩ null (admin bypass) = [tool-b]
        static::assertSame(['tool-b'], $result->tools);
    }

    // --- Null allowlist must not bypass for non-admin principals (issue #20374) ---

    public function testIntegrationWithoutAllowlistGetsNoCapabilities(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(null);

        $result = (new McpAllowlistProvider($connection, new RequestStack()))->forAccessKey('SWIAtestintegrationkey00');

        static::assertSame([], $result->tools);
        static::assertSame([], $result->resources);
        static::assertSame([], $result->prompts);
    }

    public function testUnknownIntegrationAccessKeyGetsNoCapabilities(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(false);

        $result = (new McpAllowlistProvider($connection, new RequestStack()))->forAccessKey('SWIAunknownkey0000000000');

        static::assertSame([], $result->tools);
        static::assertSame([], $result->resources);
        static::assertSame([], $result->prompts);
    }

    /**
     * @return iterable<string, array{string|false|null}>
     */
    public static function blockedDatabaseValueProvider(): iterable
    {
        yield 'DB column is null' => [null];
        yield 'DB column not selected' => [false];
        yield 'DB column is empty string' => [''];
        yield 'invalid JSON' => ['{not-valid-json}'];
        yield 'JSON is not an array/object' => ['"just-a-string"'];
    }

    #[DataProvider('blockedDatabaseValueProvider')]
    public function testIntegrationWithUnusableAllowlistGetsNoCapabilities(string|false|null $dbValue): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn($dbValue);

        $result = (new McpAllowlistProvider($connection, $this->requestStackWithKey()))->forCurrentRequest();

        static::assertSame([], $result->tools);
        static::assertSame([], $result->resources);
        static::assertSame([], $result->prompts);
    }

    #[DataProvider('blockedDatabaseValueProvider')]
    public function testNonAdminUserWithUnusableAllowlistGetsNoCapabilities(string|false|null $dbValue): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn([
            'mcp_allowlist' => $dbValue === false ? null : $dbValue,
            'admin' => false,
        ]);

        $result = (new McpAllowlistProvider($connection, new RequestStack()))->forUserId(Uuid::randomHex());

        static::assertSame([], $result->tools);
        static::assertSame([], $result->resources);
        static::assertSame([], $result->prompts);
    }

    public function testMissingPerTypeKeysDoNotReintroduceUnrestrictedAccessForIntegrations(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('{"tools":["tool-a"]}');

        $result = (new McpAllowlistProvider($connection, $this->requestStackWithKey()))->forCurrentRequest();

        static::assertSame(['tool-a'], $result->tools);
        static::assertSame([], $result->resources);
        static::assertSame([], $result->prompts);
    }

    public function testNullPerTypeKeysDoNotReintroduceUnrestrictedAccessForNonAdminUsers(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn([
            'mcp_allowlist' => '{"tools":["tool-a"],"resources":null,"prompts":null}',
            'admin' => false,
        ]);

        $result = (new McpAllowlistProvider($connection, new RequestStack()))->forUserId(Uuid::randomHex());

        static::assertSame(['tool-a'], $result->tools);
        static::assertSame([], $result->resources);
        static::assertSame([], $result->prompts);
    }

    public function testUnknownUserGetsNoCapabilities(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn(false);

        $result = (new McpAllowlistProvider($connection, new RequestStack()))->forUserId(Uuid::randomHex());

        static::assertSame([], $result->tools);
        static::assertSame([], $result->resources);
        static::assertSame([], $result->prompts);
    }

    public function testAdministratorUserKeepsTheUnrestrictedBypass(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn([
            'mcp_allowlist' => null,
            'admin' => true,
        ]);

        $result = (new McpAllowlistProvider($connection, new RequestStack()))->forUserId(Uuid::randomHex());

        static::assertNull($result->tools);
        static::assertNull($result->resources);
        static::assertNull($result->prompts);
    }

    public function testUnknownUserAccessKeyGetsNoCapabilities(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(false);
        $connection->expects($this->never())->method('fetchAssociative');

        $result = (new McpAllowlistProvider($connection, $this->requestStackWithKey('SWUAtestuseraccesskey00')))->forCurrentRequest();

        static::assertSame([], $result->tools);
    }

    public function testBearerJwtWithoutPrincipalGetsNoCapabilities(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchAssociative');

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, 'administration');

        $stack = new RequestStack();
        $stack->push($request);

        $result = (new McpAllowlistProvider($connection, $stack))->forCurrentRequest();

        static::assertSame([], $result->tools);
        static::assertSame([], $result->resources);
        static::assertSame([], $result->prompts);
    }

    public function testRequestWithoutCredentialsGetsNoCapabilities(): void
    {
        $stack = new RequestStack();
        $stack->push(new Request());

        $result = (new McpAllowlistProvider(static::createStub(Connection::class), $stack))->forCurrentRequest();

        static::assertSame([], $result->tools);
        static::assertSame([], $result->resources);
        static::assertSame([], $result->prompts);
    }

    public function testNoRequestStaysUnrestrictedSoNonHttpCallersKeepWorking(): void
    {
        // McpToolsetRegistry and the debug command resolve capabilities outside the request cycle.
        // There is no principal to protect there, so this must not be the fail-closed case.
        $result = (new McpAllowlistProvider(static::createStub(Connection::class), new RequestStack()))->forCurrentRequest();

        static::assertNull($result->tools);
        static::assertNull($result->resources);
        static::assertNull($result->prompts);
    }

    public function testDelegatedRequestWithoutIntegrationAllowlistGetsNoCapabilities(): void
    {
        $appUserId = Uuid::randomHex();

        $connection = static::createStub(Connection::class);
        // Integration has no allowlist at all.
        $connection->method('fetchOne')->willReturn(null);
        // User is explicitly allowed to use tool-a.
        $connection->method('fetchAssociative')->willReturn([
            'mcp_allowlist' => '{"tools":["tool-a"],"resources":[],"prompts":[]}',
            'admin' => false,
        ]);

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, 'SWIAtestintegrationkey00');
        $request->headers->set(PlatformRequest::HEADER_APP_USER_ID, $appUserId);

        $stack = new RequestStack();
        $stack->push($request);

        $result = (new McpAllowlistProvider($connection, $stack))->forCurrentRequest();

        static::assertSame([], $result->tools);
    }

    public function testDelegatedRequestWithoutUserAllowlistGetsNoCapabilities(): void
    {
        $appUserId = Uuid::randomHex();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('{"tools":["tool-b"],"resources":[],"prompts":[]}');
        $connection->method('fetchAssociative')->willReturn([
            'mcp_allowlist' => null,
            'admin' => false,
        ]);

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, 'SWIAtestintegrationkey00');
        $request->headers->set(PlatformRequest::HEADER_APP_USER_ID, $appUserId);

        $stack = new RequestStack();
        $stack->push($request);

        $result = (new McpAllowlistProvider($connection, $stack))->forCurrentRequest();

        static::assertSame([], $result->tools);
    }

    public function testDelegatedRequestWithAdministratorUserKeepsIntegrationRestrictions(): void
    {
        $appUserId = Uuid::randomHex();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('{"tools":["tool-b"],"resources":[],"prompts":[]}');
        $connection->method('fetchAssociative')->willReturn([
            'mcp_allowlist' => null,
            'admin' => true,
        ]);

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, 'SWIAtestintegrationkey00');
        $request->headers->set(PlatformRequest::HEADER_APP_USER_ID, $appUserId);

        $stack = new RequestStack();
        $stack->push($request);

        $result = (new McpAllowlistProvider($connection, $stack))->forCurrentRequest();

        static::assertSame(['tool-b'], $result->tools);
    }

    private function requestStackWithKey(string $accessKey = 'SWIAtestintegrationkey00'): RequestStack
    {
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, $accessKey);

        $stack = new RequestStack();
        $stack->push($request);

        return $stack;
    }
}
