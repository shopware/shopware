<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Both MCP endpoints serve the OpenAPI schema of one entity as a resource template: the Admin endpoint the
 * Admin API view, behind the ACL of the caller, the Store endpoint the Store API view.
 *
 * @internal
 */
#[Package('framework')]
class McpOpenApiEntityResourceTest extends TestCase
{
    use AdminApiTestBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use SalesChannelApiTestBehaviour;
    use StoreApiMcpTestBehaviour;

    private const ADMIN_TEMPLATE = 'shopware://openapi/admin/entity/{entity}';

    private const STORE_TEMPLATE = 'shopware://openapi/store/entity/{entity}';

    public function testTheAdminEndpointListsOnlyTheAdminTemplate(): void
    {
        $browser = $this->getBrowser();

        $result = $this->rpc($browser, '/api/_mcp', $this->initialize($browser, '/api/_mcp'), 'resources/templates/list', []);

        $templates = array_column($result['resourceTemplates'], 'uriTemplate');
        static::assertContains(self::ADMIN_TEMPLATE, $templates);
        static::assertNotContains(self::STORE_TEMPLATE, $templates);
    }

    public function testTheAdminResourceReturnsTheCategoryTypesAsEnumValues(): void
    {
        $browser = $this->getBrowser();

        $result = $this->rpc($browser, '/api/_mcp', $this->initialize($browser, '/api/_mcp'), 'resources/read', ['uri' => 'shopware://openapi/admin/entity/category']);

        static::assertSame('shopware://openapi/admin/entity/category', $result['contents'][0]['uri']);
        $document = json_decode($result['contents'][0]['text'], true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($document);
        static::assertSame('category', $document['entity']);
        static::assertEqualsCanonicalizing(['page', 'link', 'folder'], array_values($document['schemas']['Category']['properties']['type']['enum']));
    }

    public function testTheAdminResourceHoldsNothingForAnEntityTheCallerCannotRead(): void
    {
        // The allowlist names both concrete URIs, so the ACL is the only thing that tells them apart.
        $browser = $this->getBrowser(true, [], ['category:read']);
        $this->allowResources($browser, ['shopware://openapi/admin/entity/category', 'shopware://openapi/admin/entity/product']);
        $sessionId = $this->initialize($browser, '/api/_mcp');

        $allowed = $this->rpc($browser, '/api/_mcp', $sessionId, 'resources/read', ['uri' => 'shopware://openapi/admin/entity/category']);
        static::assertStringContainsString('"Category"', $allowed['contents'][0]['text']);

        $denied = $this->rpcResponse($browser, '/api/_mcp', $sessionId, 'resources/read', ['uri' => 'shopware://openapi/admin/entity/product']);
        static::assertArrayHasKey('error', $denied);
        static::assertStringContainsString('No OpenAPI schema for entity "product"', $denied['error']['message']);

        $completion = $this->completeEntity($browser, '/api/_mcp', $sessionId, 'shopware://openapi/admin/entity/{entity}', '');
        static::assertContains('category', $completion['completion']['values']);
        static::assertNotContains('product', $completion['completion']['values']);
    }

    public function testAnAllowlistEntryForTheTemplateCoversItsUrisAndTheAclStillDecidesPerEntity(): void
    {
        $browser = $this->getBrowser(true, [], ['category:read']);
        $this->allowResources($browser, [self::ADMIN_TEMPLATE]);
        $sessionId = $this->initialize($browser, '/api/_mcp');

        $allowed = $this->rpc($browser, '/api/_mcp', $sessionId, 'resources/read', ['uri' => 'shopware://openapi/admin/entity/category']);
        static::assertStringContainsString('"Category"', $allowed['contents'][0]['text']);

        $denied = $this->rpcResponse($browser, '/api/_mcp', $sessionId, 'resources/read', ['uri' => 'shopware://openapi/admin/entity/product']);
        static::assertArrayHasKey('error', $denied);
        static::assertStringContainsString('No OpenAPI schema for entity "product"', $denied['error']['message']);

        $otherTemplate = $this->rpcResponse($browser, '/api/_mcp', $sessionId, 'resources/read', ['uri' => 'shopware://openapi/store/entity/category']);
        static::assertArrayHasKey('error', $otherTemplate);
        static::assertStringContainsString('is not enabled in your MCP allowlist', $otherTemplate['error']['message']);
    }

    public function testTheAdminResourceAnswersAnUnknownEntityLikeAnUnreadableOne(): void
    {
        $browser = $this->getBrowser();

        $response = $this->rpcResponse($browser, '/api/_mcp', $this->initialize($browser, '/api/_mcp'), 'resources/read', ['uri' => 'shopware://openapi/admin/entity/not_an_entity']);

        static::assertArrayHasKey('error', $response);
        static::assertStringContainsString('No OpenAPI schema for entity "not_an_entity"', $response['error']['message']);
    }

    public function testTheStoreEndpointListsOnlyTheStoreTemplate(): void
    {
        $browser = $this->createStoreApiMcpBrowser();

        $result = $this->rpc($browser, '/store-api/_mcp', $this->initialize($browser, '/store-api/_mcp'), 'resources/templates/list', []);

        $templates = array_column($result['resourceTemplates'], 'uriTemplate');
        static::assertContains(self::STORE_TEMPLATE, $templates);
        static::assertNotContains(self::ADMIN_TEMPLATE, $templates);
        // The Store API tool result resource carries the same Store-only tag, so oversized Store tool results stay readable.
        static::assertContains('shopware://tool-result/{id}', $templates);
    }

    public function testTheStoreResourceReturnsTheStoreApiViewOfAProduct(): void
    {
        $browser = $this->createStoreApiMcpBrowser();

        $result = $this->rpc($browser, '/store-api/_mcp', $this->initialize($browser, '/store-api/_mcp'), 'resources/read', ['uri' => 'shopware://openapi/store/entity/product']);

        $document = json_decode($result['contents'][0]['text'], true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($document);
        $properties = $document['schemas']['Product']['properties'];

        static::assertArrayHasKey('calculatedPrice', $properties, 'the Store API adds the calculated prices');
        static::assertArrayHasKey('productNumber', $properties);
        // The Admin API exposes these, the Store API does not.
        static::assertArrayNotHasKey('purchasePrices', $properties);
        static::assertArrayNotHasKey('customFieldSetSelectionActive', $properties);
        static::assertArrayNotHasKey('visibilities', $properties);
    }

    public function testTheStoreResourceHoldsNothingForAnEntityTheStoreApiDoesNotExpose(): void
    {
        $browser = $this->createStoreApiMcpBrowser();
        $sessionId = $this->initialize($browser, '/store-api/_mcp');

        $response = $this->rpcResponse($browser, '/store-api/_mcp', $sessionId, 'resources/read', ['uri' => 'shopware://openapi/store/entity/acl_user_role']);
        static::assertArrayHasKey('error', $response);

        $completion = $this->completeEntity($browser, '/store-api/_mcp', $sessionId, 'shopware://openapi/store/entity/{entity}', 'product');
        static::assertContains('product', $completion['completion']['values']);
        static::assertNotContains('product_category', $completion['completion']['values']);
        static::assertNotContains('product_translation', $completion['completion']['values']);
    }

    public function testTheStoreResourceHoldsNothingForAnEntityTheStoreApiDocumentLacks(): void
    {
        $browser = $this->createSalesChannelBrowser();
        $sessionId = $this->initialize($browser, '/store-api/_mcp');

        // Every entity exposes `id`, `createdAt` and `updatedAt` to the Store API, but its document holds neither of these.
        foreach (['integration', 'user'] as $entity) {
            $response = $this->rpcResponse($browser, '/store-api/_mcp', $sessionId, 'resources/read', ['uri' => 'shopware://openapi/store/entity/' . $entity]);
            static::assertArrayHasKey('error', $response, $entity);

            $completion = $this->completeEntity($browser, '/store-api/_mcp', $sessionId, 'shopware://openapi/store/entity/{entity}', $entity);
            static::assertNotContains($entity, $completion['completion']['values']);
        }
    }

    public function testTheStoreInstructionsNameTheResource(): void
    {
        $browser = $this->createStoreApiMcpBrowser();
        $browser->request('POST', '/store-api/_mcp', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'jsonrpc' => '2.0',
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-03-26', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'openapi-resource-test', 'version' => '1.0']],
            'id' => 1,
        ], \JSON_THROW_ON_ERROR));

        $response = json_decode($browser->getInternalResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($response);
        static::assertStringContainsString(self::STORE_TEMPLATE, $response['result']['instructions']);
    }

    /**
     * @param list<string> $uris
     */
    private function allowResources(KernelBrowser $browser, array $uris): void
    {
        $context = $browser->getServerParameter(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT);
        static::assertInstanceOf(Context::class, $context);
        $source = $context->getSource();
        static::assertInstanceOf(AdminApiSource::class, $source);
        $userId = $source->getUserId();
        static::assertIsString($userId);

        static::getContainer()->get(Connection::class)->update(
            'user',
            ['mcp_allowlist' => json_encode(['tools' => [], 'resources' => $uris, 'prompts' => []], \JSON_THROW_ON_ERROR)],
            // AdminApiTestBehaviour seeds the source with the raw binary id, not the hex form.
            ['id' => \strlen($userId) === 16 ? $userId : Uuid::fromHexToBytes($userId)],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function completeEntity(KernelBrowser $browser, string $path, string $sessionId, string $uriTemplate, string $value): array
    {
        return $this->rpc($browser, $path, $sessionId, 'completion/complete', [
            'ref' => ['type' => 'ref/resource', 'uri' => $uriTemplate],
            'argument' => ['name' => 'entity', 'value' => $value],
        ]);
    }

    private function initialize(KernelBrowser $browser, string $path): string
    {
        $browser->request('POST', $path, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'jsonrpc' => '2.0',
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'openapi-resource-test', 'version' => '1.0'],
            ],
            'id' => 1,
        ], \JSON_THROW_ON_ERROR));

        $sessionId = $browser->getResponse()->headers->get('mcp-session-id');
        static::assertIsString($sessionId, 'initialize did not return an MCP session id: ' . $browser->getResponse()->getContent());

        return $sessionId;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function rpc(KernelBrowser $browser, string $path, string $sessionId, string $method, array $params): array
    {
        $response = $this->rpcResponse($browser, $path, $sessionId, $method, $params);
        static::assertIsArray($response['result'] ?? null, (string) json_encode($response));

        return $response['result'];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function rpcResponse(KernelBrowser $browser, string $path, string $sessionId, string $method, array $params): array
    {
        $browser->request('POST', $path, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_MCP_SESSION_ID' => $sessionId], json_encode([
            'jsonrpc' => '2.0',
            'method' => $method,
            'params' => $params === [] ? new \stdClass() : $params,
            'id' => 2,
        ], \JSON_THROW_ON_ERROR));

        $content = $browser->getResponse()->getContent();
        static::assertIsString($content);
        $response = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($response, $content);

        return $response;
    }
}
