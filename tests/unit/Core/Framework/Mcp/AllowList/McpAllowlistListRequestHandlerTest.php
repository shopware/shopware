<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\AllowList;

use Mcp\Capability\Registry;
use Mcp\Capability\RegistryInterface;
use Mcp\Exception\InvalidCursorException;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Implementation;
use Mcp\Schema\Page;
use Mcp\Schema\Prompt;
use Mcp\Schema\Request\InitializeRequest;
use Mcp\Schema\Request\ListPromptsRequest;
use Mcp\Schema\Request\ListResourcesRequest;
use Mcp\Schema\Request\ListResourceTemplatesRequest;
use Mcp\Schema\Request\ListToolsRequest;
use Mcp\Schema\ResourceDefinition;
use Mcp\Schema\ResourceTemplate;
use Mcp\Schema\Result\ListPromptsResult;
use Mcp\Schema\Result\ListResourcesResult;
use Mcp\Schema\Result\ListResourceTemplatesResult;
use Mcp\Schema\Result\ListToolsResult;
use Mcp\Schema\Tool;
use Mcp\Server\Session\SessionInterface;
use Mcp\Server\Stateless\RequestMeta;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlist;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistListRequestHandler;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistProvider;
use Shopware\Core\Framework\Mcp\Loader\AppMcpPrivilegeProvider;
use Shopware\Core\Framework\Mcp\McpCapabilityCatalog;
use Shopware\Core\Framework\Mcp\McpRequestedToolsetResolver;
use Shopware\Core\Framework\Mcp\McpToolsetRegistry;
use Shopware\Core\Framework\Mcp\McpToolsetSessionStorage;
use Symfony\Component\HttpFoundation\Request as HttpFoundationRequest;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpAllowlistListRequestHandler::class)]
class McpAllowlistListRequestHandlerTest extends TestCase
{
    public function testSupportsOnlyListRequests(): void
    {
        $handler = $this->createHandler(new Registry(), new McpAllowlist(tools: null, resources: null, prompts: null));

        static::assertTrue($handler->supports(new ListToolsRequest()));
        static::assertTrue($handler->supports(new ListResourcesRequest()));
        static::assertTrue($handler->supports(new ListResourceTemplatesRequest()));
        static::assertTrue($handler->supports(new ListPromptsRequest()));
        static::assertFalse($handler->supports(new InitializeRequest('2025-03-26', new ClientCapabilities(), new Implementation('test', '1.0'))));
    }

    public function testToolsListFiltersAllowlistBeforePaginationAndReturnsCursorRemainder(): void
    {
        $registry = new Registry();
        foreach (['tool-a', 'tool-b', 'tool-c', 'tool-d', 'tool-e'] as $toolName) {
            $registry->registerTool($this->tool($toolName), static fn (): string => '');
        }

        $handler = $this->createHandler($registry, new McpAllowlist(
            tools: ['tool-b', 'tool-d', 'tool-e'],
            resources: null,
            prompts: null,
        ));

        $firstResult = $this->handleToolsList($handler, null);

        static::assertSame(['tool-b', 'tool-d'], array_map(static fn (Tool $tool): string => $tool->name, $firstResult->tools));
        static::assertSame(base64_encode('2'), $firstResult->nextCursor);

        $secondResult = $this->handleToolsList($handler, $firstResult->nextCursor);

        static::assertSame(['tool-e'], array_map(static fn (Tool $tool): string => $tool->name, $secondResult->tools));
        static::assertNull($secondResult->nextCursor);
    }

    public function testToolsListUsesAdvertisedToolsWhenToolAllowlistAllowsAllTools(): void
    {
        $registry = new Registry();
        foreach (['shopware-tool-search', 'tool-a', 'tool-b', 'tool-c'] as $toolName) {
            $registry->registerTool($this->tool($toolName), static fn (): string => '');
        }

        $handler = $this->createHandler(
            $registry,
            new McpAllowlist(tools: null, resources: [], prompts: []),
            advertisedTools: ['shopware-tool-search', 'tool-a', 'tool-c'],
        );

        $firstResult = $this->handleToolsList($handler, null);

        static::assertSame(['shopware-tool-search', 'tool-a'], array_map(static fn (Tool $tool): string => $tool->name, $firstResult->tools));
        static::assertSame(base64_encode('2'), $firstResult->nextCursor);

        $secondResult = $this->handleToolsList($handler, $firstResult->nextCursor);

        static::assertSame(['tool-c'], array_map(static fn (Tool $tool): string => $tool->name, $secondResult->tools));
        static::assertNull($secondResult->nextCursor);
    }

    public function testResourcesListKeepsAConcreteResourceWhoseTemplateIsAllowlisted(): void
    {
        $registry = new Registry();
        $registry->registerResource(new ResourceDefinition('shopware://openapi/admin/entity/category', 'category', null, null, null, null, null), static fn (): string => '');
        $registry->registerResource(new ResourceDefinition('shopware://openapi/store/entity/category', 'store-category', null, null, null, null, null), static fn (): string => '');
        $registry->registerResource(new ResourceDefinition('shopware://currencies', 'currencies', null, null, null, null, null), static fn (): string => '');

        $handler = $this->createHandler(
            $registry,
            new McpAllowlist(tools: null, resources: ['shopware://openapi/admin/entity/{entity}'], prompts: null),
        );

        $result = $this->handleResourcesList($handler, null);

        static::assertSame(['shopware://openapi/admin/entity/category'], array_map(static fn (ResourceDefinition $resource): string => $resource->uri, $result->resources));
    }

    /**
     * @param list<string> $allowlist
     * @param list<string> $expected
     */
    #[DataProvider('resourceTemplateAllowlists')]
    public function testResourceTemplatesListIsFilteredByTheResourceAllowlist(array $allowlist, array $expected): void
    {
        $registry = new Registry();
        foreach (['shopware://openapi/admin/entity/{entity}', 'shopware://openapi/store/entity/{entity}', 'shopware://tool-result/{id}'] as $uriTemplate) {
            $registry->registerResourceTemplate(new ResourceTemplate($uriTemplate, $uriTemplate), static fn (): string => '', []);
        }

        $handler = $this->createHandler($registry, new McpAllowlist(tools: null, resources: $allowlist, prompts: null));

        $response = $handler->handle((new ListResourceTemplatesRequest())->withId(1), static::createStub(SessionInterface::class));
        static::assertInstanceOf(ListResourceTemplatesResult::class, $response->result);
        static::assertSame($expected, array_map(static fn (ResourceTemplate $template): string => $template->uriTemplate, $response->result->resourceTemplates));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function resourceTemplateAllowlists(): iterable
    {
        $toolResult = 'shopware://tool-result/{id}';

        yield 'template entry' => [['shopware://openapi/admin/entity/{entity}'], ['shopware://openapi/admin/entity/{entity}', $toolResult]];
        yield 'template entry with another placeholder name' => [['shopware://openapi/admin/entity/{name}'], ['shopware://openapi/admin/entity/{entity}', $toolResult]];
        yield 'concrete entry of the template' => [['shopware://openapi/admin/entity/product'], ['shopware://openapi/admin/entity/{entity}', $toolResult]];
        yield 'unrelated entry' => [['shopware://currencies'], [$toolResult]];
        yield 'nested path is no match' => [['shopware://openapi/admin/entity/product/extra'], [$toolResult]];
        yield 'empty allowlist' => [[], [$toolResult]];
    }

    public function testResourceTemplatesListUsesRegistryPaginationWhenResourceAllowlistAllowsAllResources(): void
    {
        $registry = new Registry();
        $registry->registerResourceTemplate(new ResourceTemplate('shopware://openapi/admin/entity/{entity}', 'admin'), static fn (): string => '', []);

        $handler = $this->createHandler($registry, new McpAllowlist(tools: null, resources: null, prompts: null));

        $response = $handler->handle((new ListResourceTemplatesRequest())->withId(1), static::createStub(SessionInterface::class));
        static::assertInstanceOf(ListResourceTemplatesResult::class, $response->result);
        static::assertCount(1, $response->result->resourceTemplates);
    }

    public function testToolsListAlwaysAdvertisesToolSearch(): void
    {
        $registry = new Registry();
        foreach (['shopware-tool-search', 'tool-a'] as $toolName) {
            $registry->registerTool($this->tool($toolName), static fn (): string => '');
        }

        $handler = $this->createHandler(
            $registry,
            new McpAllowlist(tools: null, resources: [], prompts: []),
            advertisedTools: ['tool-a'],
        );

        $result = $this->handleToolsList($handler, null);

        static::assertSame(['shopware-tool-search', 'tool-a'], array_map(static fn (Tool $tool): string => $tool->name, $result->tools));
    }

    public function testToolsListWithEmptyToolAllowlistOnlyAdvertisesToolSearch(): void
    {
        $registry = new Registry();
        foreach (['shopware-tool-search', 'tool-a'] as $toolName) {
            $registry->registerTool($this->tool($toolName), static fn (): string => '');
        }

        $handler = $this->createHandler(
            $registry,
            new McpAllowlist(tools: [], resources: [], prompts: []),
            advertisedTools: ['shopware-tool-search', 'tool-a'],
        );

        $result = $this->handleToolsList($handler, null);

        static::assertSame(['shopware-tool-search'], array_map(static fn (Tool $tool): string => $tool->name, $result->tools));
    }

    public function testToolsListWithEmptyToolAllowlistStillAdvertisesDiscoveryMetaTools(): void
    {
        $registry = new Registry();
        foreach (['shopware-tool-search', McpToolsetRegistry::LIST_TOOLSETS_TOOL, McpToolsetRegistry::ENABLE_TOOLSET_TOOL] as $toolName) {
            $registry->registerTool($this->tool($toolName), static fn (): string => '');
        }

        // A deny-all (empty) allowlist must never strip the server-owned discovery meta-tools:
        // the client still needs toolsets-list/toolset-enable to reach any allowed domain tool.
        $handler = $this->createHandler(
            $registry,
            new McpAllowlist(tools: [], resources: [], prompts: []),
            advertisedTools: ['shopware-tool-search', McpToolsetRegistry::LIST_TOOLSETS_TOOL, McpToolsetRegistry::ENABLE_TOOLSET_TOOL],
        );

        $firstResult = $this->handleToolsList($handler, null);

        static::assertSame(
            ['shopware-tool-search', McpToolsetRegistry::ENABLE_TOOLSET_TOOL],
            array_map(static fn (Tool $tool): string => $tool->name, $firstResult->tools),
        );
        static::assertSame(base64_encode('2'), $firstResult->nextCursor);

        $secondResult = $this->handleToolsList($handler, $firstResult->nextCursor);

        static::assertSame(
            [McpToolsetRegistry::LIST_TOOLSETS_TOOL],
            array_map(static fn (Tool $tool): string => $tool->name, $secondResult->tools),
        );
        static::assertNull($secondResult->nextCursor);
    }

    public function testToolsListAdvertisesDiscoveryMetaToolsEvenWhenRestrictedAllowlistOmitsThem(): void
    {
        $registry = new Registry();
        foreach (['shopware-tool-search', McpToolsetRegistry::LIST_TOOLSETS_TOOL, McpToolsetRegistry::ENABLE_TOOLSET_TOOL] as $toolName) {
            $registry->registerTool($this->tool($toolName), static fn (): string => '');
        }

        // A restricted integration allowlist that only lists domain tools (and none of the
        // discovery meta-tools) must still receive the full discovery interface.
        $handler = $this->createHandler(
            $registry,
            new McpAllowlist(tools: ['shopware-entity-search'], resources: [], prompts: []),
            advertisedTools: ['shopware-tool-search', McpToolsetRegistry::LIST_TOOLSETS_TOOL, McpToolsetRegistry::ENABLE_TOOLSET_TOOL],
        );

        $firstResult = $this->handleToolsList($handler, null);
        $secondResult = $this->handleToolsList($handler, $firstResult->nextCursor);

        $names = array_merge(
            array_map(static fn (Tool $tool): string => $tool->name, $firstResult->tools),
            array_map(static fn (Tool $tool): string => $tool->name, $secondResult->tools),
        );

        static::assertSame(
            ['shopware-tool-search', McpToolsetRegistry::ENABLE_TOOLSET_TOOL, McpToolsetRegistry::LIST_TOOLSETS_TOOL],
            $names,
        );
    }

    public function testToolsListIncludesEnabledSessionToolsetToolsBeforePagination(): void
    {
        $registry = new Registry();
        foreach (['shopware-tool-search', McpToolsetRegistry::LIST_TOOLSETS_TOOL, McpToolsetRegistry::ENABLE_TOOLSET_TOOL, 'shopware-entity-search', 'shopware-system-config-read'] as $toolName) {
            $registry->registerTool($this->tool($toolName), static fn (): string => '');
        }

        $toolsetRegistry = $this->createMock(McpToolsetRegistry::class);
        $toolsetRegistry->expects($this->exactly(2))
            ->method('advertisedToolsForNames')
            ->with(['entity'])
            ->willReturn([
                'shopware-entity-search',
            ]);

        $toolsetSessionStorage = $this->createMock(McpToolsetSessionStorage::class);
        $toolsetSessionStorage->expects($this->exactly(2))
            ->method('enabledToolsets')
            ->with('session-id')
            ->willReturn(['entity']);

        $requestStack = new RequestStack();
        $requestStack->push(new HttpFoundationRequest(server: ['HTTP_MCP_SESSION_ID' => 'session-id']));

        $handler = $this->createHandler(
            $registry,
            new McpAllowlist(
                tools: ['shopware-tool-search', McpToolsetRegistry::LIST_TOOLSETS_TOOL, McpToolsetRegistry::ENABLE_TOOLSET_TOOL, 'shopware-entity-search', 'shopware-system-config-read'],
                resources: [],
                prompts: [],
            ),
            advertisedTools: ['shopware-tool-search', McpToolsetRegistry::LIST_TOOLSETS_TOOL, McpToolsetRegistry::ENABLE_TOOLSET_TOOL],
            toolsetRegistry: $toolsetRegistry,
            toolsetSessionStorage: $toolsetSessionStorage,
            requestStack: $requestStack,
        );

        $firstResult = $this->handleToolsList($handler, null);

        static::assertSame(['shopware-entity-search', 'shopware-tool-search'], array_map(static fn (Tool $tool): string => $tool->name, $firstResult->tools));
        static::assertSame(base64_encode('2'), $firstResult->nextCursor);

        $secondResult = $this->handleToolsList($handler, $firstResult->nextCursor);

        static::assertSame([McpToolsetRegistry::ENABLE_TOOLSET_TOOL, McpToolsetRegistry::LIST_TOOLSETS_TOOL], array_map(static fn (Tool $tool): string => $tool->name, $secondResult->tools));
        static::assertNull($secondResult->nextCursor);
    }

    public function testStatelessToolsListHidesTheToolsetSessionToolsBeforePagination(): void
    {
        $handler = $this->connectUrlHandler('/api/_mcp?toolsets=entity,order', stateless: true);

        $firstPage = $this->handleToolsList($handler, null);
        static::assertSame(['shopware-entity-search', 'shopware-order-state'], array_map(static fn (Tool $tool): string => $tool->name, $firstPage->tools));
        static::assertSame(base64_encode('2'), $firstPage->nextCursor);

        $secondPage = $this->handleToolsList($handler, $firstPage->nextCursor);
        static::assertSame(['shopware-tool-search'], array_map(static fn (Tool $tool): string => $tool->name, $secondPage->tools));
        static::assertNull($secondPage->nextCursor);
    }

    public function testStatelessToolsListDoesNotBringBackTheToolsetSessionToolsForARestrictedAllowlist(): void
    {
        $handler = $this->connectUrlHandler('/api/_mcp?toolsets=entity', allowlistTools: ['shopware-entity-search'], stateless: true);

        static::assertSame(['shopware-entity-search', 'shopware-tool-search'], $this->allToolNames($handler));
    }

    public function testStatelessToolsListIgnoresTheToolsetsOfASessionItNames(): void
    {
        $toolsetSessionStorage = $this->createMock(McpToolsetSessionStorage::class);
        $toolsetSessionStorage->expects($this->never())->method('enabledToolsets');

        $handler = $this->connectUrlHandler('/api/_mcp', sessionId: 'someone-elses-session', stateless: true, toolsetSessionStorage: $toolsetSessionStorage);

        static::assertSame(['shopware-tool-search'], $this->allToolNames($handler));
    }

    public function testHandshakeToolsListWithoutSessionKeepsTheToolsetSessionTools(): void
    {
        $names = $this->allToolNames($this->connectUrlHandler('/api/_mcp'));

        static::assertSame(['shopware-tool-search', McpToolsetRegistry::ENABLE_TOOLSET_TOOL, McpToolsetRegistry::LIST_TOOLSETS_TOOL], $names);
    }

    public function testToolsListIncludesToolsetToolsRequestedInTheConnectUrl(): void
    {
        $names = $this->allToolNames($this->connectUrlHandler('/api/_mcp?toolsets=entity'));

        static::assertContains('shopware-entity-search', $names);
        static::assertNotContains('shopware-order-state', $names);
    }

    public function testConnectUrlToolsetsAllAdvertisesEveryToolset(): void
    {
        $names = $this->allToolNames($this->connectUrlHandler('/api/_mcp?toolsets=all'));

        static::assertContains('shopware-entity-search', $names);
        static::assertContains('shopware-order-state', $names);
    }

    public function testConnectUrlToolsetsStayBoundedByTheAllowlist(): void
    {
        $handler = $this->connectUrlHandler('/api/_mcp?toolsets=all', allowlistTools: $this->metaTools());

        static::assertNotContains('shopware-entity-search', $this->allToolNames($handler));
    }

    public function testConnectUrlToolsetsAreUnionedWithSessionEnabledOnes(): void
    {
        $toolsetSessionStorage = static::createStub(McpToolsetSessionStorage::class);
        $toolsetSessionStorage->method('enabledToolsets')->willReturn(['order']);

        $handler = $this->connectUrlHandler(
            '/api/_mcp?toolsets=entity',
            sessionId: 'session-id',
            toolsetSessionStorage: $toolsetSessionStorage,
        );

        $names = $this->allToolNames($handler);

        static::assertContains('shopware-entity-search', $names);
        static::assertContains('shopware-order-state', $names);
    }

    public function testToolsListKeepsAllowlistAsBoundaryForEnabledToolsetTools(): void
    {
        $registry = new Registry();
        foreach (['shopware-tool-search', McpToolsetRegistry::LIST_TOOLSETS_TOOL, McpToolsetRegistry::ENABLE_TOOLSET_TOOL, 'shopware-order-state'] as $toolName) {
            $registry->registerTool($this->tool($toolName), static fn (): string => '');
        }

        $toolsetRegistry = $this->createMock(McpToolsetRegistry::class);
        $toolsetRegistry->expects($this->once())
            ->method('advertisedToolsForNames')
            ->with(['order'])
            ->willReturn(['shopware-order-state']);

        $toolsetSessionStorage = $this->createMock(McpToolsetSessionStorage::class);
        $toolsetSessionStorage->expects($this->once())
            ->method('enabledToolsets')
            ->with('session-id')
            ->willReturn(['order']);

        $requestStack = new RequestStack();
        $requestStack->push(new HttpFoundationRequest(server: ['HTTP_MCP_SESSION_ID' => 'session-id']));

        $handler = $this->createHandler(
            $registry,
            new McpAllowlist(
                tools: ['shopware-tool-search', McpToolsetRegistry::LIST_TOOLSETS_TOOL, McpToolsetRegistry::ENABLE_TOOLSET_TOOL],
                resources: [],
                prompts: [],
            ),
            advertisedTools: ['shopware-tool-search', McpToolsetRegistry::LIST_TOOLSETS_TOOL, McpToolsetRegistry::ENABLE_TOOLSET_TOOL],
            toolsetRegistry: $toolsetRegistry,
            toolsetSessionStorage: $toolsetSessionStorage,
            requestStack: $requestStack,
        );

        $result = $this->handleToolsList($handler, null);

        static::assertSame(['shopware-tool-search', McpToolsetRegistry::ENABLE_TOOLSET_TOOL], array_map(static fn (Tool $tool): string => $tool->name, $result->tools));
        static::assertSame(base64_encode('2'), $result->nextCursor);
    }

    public function testToolsListUsesOnlyAdvertisedToolsWhenRequestHasNoSessionHeader(): void
    {
        $registry = new Registry();
        foreach (['shopware-tool-search', McpToolsetRegistry::LIST_TOOLSETS_TOOL, McpToolsetRegistry::ENABLE_TOOLSET_TOOL, 'shopware-entity-search'] as $toolName) {
            $registry->registerTool($this->tool($toolName), static fn (): string => '');
        }

        $toolsetRegistry = $this->createMock(McpToolsetRegistry::class);
        $toolsetRegistry->expects($this->exactly(2))
            ->method('advertisedToolsForNames')
            ->with([])
            ->willReturn([]);

        $toolsetSessionStorage = $this->createMock(McpToolsetSessionStorage::class);
        $toolsetSessionStorage->expects($this->never())->method('enabledToolsets');

        $handler = $this->createHandler(
            $registry,
            new McpAllowlist(tools: null, resources: [], prompts: []),
            advertisedTools: ['shopware-tool-search', McpToolsetRegistry::LIST_TOOLSETS_TOOL, McpToolsetRegistry::ENABLE_TOOLSET_TOOL],
            toolsetRegistry: $toolsetRegistry,
            toolsetSessionStorage: $toolsetSessionStorage,
            requestStack: new RequestStack(),
        );

        $firstResult = $this->handleToolsList($handler, null);

        static::assertSame(['shopware-tool-search', McpToolsetRegistry::ENABLE_TOOLSET_TOOL], array_map(static fn (Tool $tool): string => $tool->name, $firstResult->tools));
        static::assertSame(base64_encode('2'), $firstResult->nextCursor);

        $secondResult = $this->handleToolsList($handler, $firstResult->nextCursor);

        static::assertSame([McpToolsetRegistry::LIST_TOOLSETS_TOOL], array_map(static fn (Tool $tool): string => $tool->name, $secondResult->tools));
        static::assertNull($secondResult->nextCursor);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function protocolEraProvider(): iterable
    {
        yield 'handshake era' => [false];
        yield 'stateless era' => [true];
    }

    #[DataProvider('protocolEraProvider')]
    public function testToolsListIsSortedByNameIndependentOfTheRegistrationOrderAcrossSources(bool $stateless): void
    {
        // core tools, a plugin tool and app tools ("<app>-<tool>"), as the registry sees them
        $core = ['shopware-tool-search', 'shopware-entity-search', 'shopware-order-state'];
        $plugin = ['swagexample-do-something'];
        $app = ['zebraapp-sync', 'Appone-first', 'appone-second'];

        $expected = [
            'Appone-first',
            'appone-second',
            'shopware-entity-search',
            'shopware-order-state',
            'shopware-tool-search',
            'swagexample-do-something',
            'zebraapp-sync',
        ];

        $registrationOrders = [
            'core, plugin, app' => [...$core, ...$plugin, ...$app],
            'app, plugin, core' => [...$app, ...$plugin, ...$core],
            'plugin, reversed app, core' => [...$plugin, ...array_reverse($app), ...$core],
        ];

        foreach ($registrationOrders as $label => $order) {
            $handler = $this->sourcesHandler($order, $expected, $stateless);

            $first = $this->allToolNames($handler);
            $second = $this->allToolNames($handler);

            static::assertSame($expected, $first, 'registration order: ' . $label);
            static::assertSame($first, $second, 'repeated calls, registration order: ' . $label);
        }
    }

    #[DataProvider('protocolEraProvider')]
    public function testToolsListCursorStaysValidAcrossPagesOfTheSortedList(bool $stateless): void
    {
        $handler = $this->sourcesHandler(['b-tool', 'c-tool', 'a-tool'], ['a-tool', 'b-tool', 'c-tool'], $stateless);

        $firstPage = $this->handleToolsList($handler, null);
        static::assertSame(['a-tool', 'b-tool'], array_map(static fn (Tool $tool): string => $tool->name, $firstPage->tools));

        $secondPage = $this->handleToolsList($handler, $firstPage->nextCursor);
        static::assertSame(['c-tool'], array_map(static fn (Tool $tool): string => $tool->name, $secondPage->tools));
        static::assertNull($secondPage->nextCursor);
    }

    public function testToolsListSortsNumericLookingNamesByteWise(): void
    {
        // `<=>` would compare these as numbers: '9' before '10', and '10' equal to '1e1'
        $handler = $this->sourcesHandler(['9', '1e1', '10'], ['10', '1e1', '9'], false);

        static::assertSame(['10', '1e1', '9'], $this->allToolNames($handler));
    }

    public function testToolsListIgnoresNonToolReferences(): void
    {
        $registry = static::createStub(RegistryInterface::class);
        $registry->method('getTools')->willReturn(new Page([
            $this->tool('tool-a'),
            $this->resource('resource-a'),
        ], null));

        $handler = $this->createHandler(
            $registry,
            new McpAllowlist(tools: null, resources: [], prompts: []),
            advertisedTools: ['tool-a'],
        );

        $result = $this->handleToolsList($handler, null);

        static::assertSame(['tool-a'], array_map(static fn (Tool $tool): string => $tool->name, $result->tools));
    }

    public function testResourcesListFiltersAllowlistBeforePaginationAndReturnsCursorRemainder(): void
    {
        $registry = new Registry();
        foreach (['resource-a', 'resource-b', 'resource-c', 'resource-d', 'resource-e'] as $resourceName) {
            $registry->registerResource($this->resource($resourceName), static fn (): string => '');
        }

        $handler = $this->createHandler($registry, new McpAllowlist(
            tools: null,
            resources: ['shopware://resource-b', 'shopware://resource-d', 'shopware://resource-e'],
            prompts: null,
        ));

        $firstResult = $this->handleResourcesList($handler, null);

        static::assertSame(
            ['shopware://resource-b', 'shopware://resource-d'],
            array_map(static fn (ResourceDefinition $resource): string => $resource->uri, $firstResult->resources),
        );
        static::assertSame(base64_encode('2'), $firstResult->nextCursor);

        $secondResult = $this->handleResourcesList($handler, $firstResult->nextCursor);

        static::assertSame(
            ['shopware://resource-e'],
            array_map(static fn (ResourceDefinition $resource): string => $resource->uri, $secondResult->resources),
        );
        static::assertNull($secondResult->nextCursor);
    }

    public function testResourcesListUsesRegistryPaginationWhenResourceAllowlistAllowsAllResources(): void
    {
        $registry = new Registry();
        foreach (['resource-a', 'resource-b', 'resource-c'] as $resourceName) {
            $registry->registerResource($this->resource($resourceName), static fn (): string => '');
        }

        $handler = $this->createHandler($registry, new McpAllowlist(tools: [], resources: null, prompts: []));

        $firstResult = $this->handleResourcesList($handler, null);

        static::assertSame(
            ['shopware://resource-a', 'shopware://resource-b'],
            array_map(static fn (ResourceDefinition $resource): string => $resource->uri, $firstResult->resources),
        );
        static::assertSame(base64_encode('2'), $firstResult->nextCursor);

        $secondResult = $this->handleResourcesList($handler, $firstResult->nextCursor);

        static::assertSame(
            ['shopware://resource-c'],
            array_map(static fn (ResourceDefinition $resource): string => $resource->uri, $secondResult->resources),
        );
        static::assertNull($secondResult->nextCursor);
    }

    public function testResourcesListIgnoresNonResourceReferences(): void
    {
        $registry = static::createStub(RegistryInterface::class);
        $registry->method('getResources')->willReturn(new Page([
            $this->resource('resource-a'),
            $this->tool('tool-a'),
        ], null));

        $handler = $this->createHandler($registry, new McpAllowlist(tools: [], resources: null, prompts: []));

        $result = $this->handleResourcesList($handler, null);

        static::assertSame(['shopware://resource-a'], array_map(static fn (ResourceDefinition $resource): string => $resource->uri, $result->resources));
    }

    public function testResourceTemplatesListIgnoresNonTemplateReferences(): void
    {
        $registry = static::createStub(RegistryInterface::class);
        $registry->method('getResourceTemplates')->willReturn(new Page([
            new ResourceTemplate('shopware://openapi/admin/entity/{entity}', 'admin'),
            $this->tool('tool-a'),
        ], null));

        $handler = $this->createHandler($registry, new McpAllowlist(tools: [], resources: null, prompts: []));

        $response = $handler->handle((new ListResourceTemplatesRequest())->withId(1), static::createStub(SessionInterface::class));

        static::assertInstanceOf(ListResourceTemplatesResult::class, $response->result);
        static::assertSame(
            ['shopware://openapi/admin/entity/{entity}'],
            array_map(static fn (ResourceTemplate $template): string => $template->uriTemplate, $response->result->resourceTemplates),
        );
    }

    public function testPromptsListFiltersAllowlistBeforePaginationAndReturnsCursorRemainder(): void
    {
        $registry = new Registry();
        foreach (['prompt-a', 'prompt-b', 'prompt-c', 'prompt-d', 'prompt-e'] as $promptName) {
            $registry->registerPrompt(new Prompt($promptName), static fn (): array => []);
        }

        $handler = $this->createHandler($registry, new McpAllowlist(
            tools: null,
            resources: null,
            prompts: ['prompt-b', 'prompt-d', 'prompt-e'],
        ));

        $firstResult = $this->handlePromptsList($handler, null);

        static::assertSame(['prompt-b', 'prompt-d'], array_map(static fn (Prompt $prompt): string => $prompt->name, $firstResult->prompts));
        static::assertSame(base64_encode('2'), $firstResult->nextCursor);

        $secondResult = $this->handlePromptsList($handler, $firstResult->nextCursor);

        static::assertSame(['prompt-e'], array_map(static fn (Prompt $prompt): string => $prompt->name, $secondResult->prompts));
        static::assertNull($secondResult->nextCursor);
    }

    public function testPromptsListUsesRegistryPaginationWhenPromptAllowlistAllowsAllPrompts(): void
    {
        $registry = new Registry();
        foreach (['prompt-a', 'prompt-b', 'prompt-c'] as $promptName) {
            $registry->registerPrompt(new Prompt($promptName), static fn (): array => []);
        }

        $handler = $this->createHandler($registry, new McpAllowlist(tools: [], resources: [], prompts: null));

        $firstResult = $this->handlePromptsList($handler, null);

        static::assertSame(['prompt-a', 'prompt-b'], array_map(static fn (Prompt $prompt): string => $prompt->name, $firstResult->prompts));
        static::assertSame(base64_encode('2'), $firstResult->nextCursor);

        $secondResult = $this->handlePromptsList($handler, $firstResult->nextCursor);

        static::assertSame(['prompt-c'], array_map(static fn (Prompt $prompt): string => $prompt->name, $secondResult->prompts));
        static::assertNull($secondResult->nextCursor);
    }

    public function testPromptsListIgnoresNonPromptReferences(): void
    {
        $registry = static::createStub(RegistryInterface::class);
        $registry->method('getPrompts')->willReturn(new Page([
            new Prompt('prompt-a'),
            $this->tool('tool-a'),
        ], null));

        $handler = $this->createHandler($registry, new McpAllowlist(tools: [], resources: [], prompts: null));

        $result = $this->handlePromptsList($handler, null);

        static::assertSame(['prompt-a'], array_map(static fn (Prompt $prompt): string => $prompt->name, $result->prompts));
    }

    public function testListWithMalformedCursorThrowsInvalidCursorException(): void
    {
        $registry = new Registry();
        $registry->registerTool($this->tool('tool-a'), static fn (): string => '');

        $handler = $this->createHandler($registry, new McpAllowlist(tools: ['tool-a'], resources: null, prompts: null));

        $this->expectException(InvalidCursorException::class);

        $this->handleToolsList($handler, 'not-base64');
    }

    public function testListWithOutOfRangeCursorThrowsInvalidCursorException(): void
    {
        $registry = new Registry();
        $registry->registerTool($this->tool('tool-a'), static fn (): string => '');

        $handler = $this->createHandler($registry, new McpAllowlist(tools: ['tool-a'], resources: null, prompts: null));

        $this->expectException(InvalidCursorException::class);

        $this->handleToolsList($handler, base64_encode('2'));
    }

    /**
     * @return list<string>
     */
    private function allToolNames(McpAllowlistListRequestHandler $handler): array
    {
        $names = [];
        $cursor = null;

        do {
            $page = $this->handleToolsList($handler, $cursor);
            foreach ($page->tools as $tool) {
                $names[] = $tool->name;
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $names;
    }

    /**
     * A handler over a registry filled in the given order, that advertises every given tool.
     *
     * @param list<string> $registrationOrder
     * @param list<string> $advertisedTools
     */
    private function sourcesHandler(array $registrationOrder, array $advertisedTools, bool $stateless): McpAllowlistListRequestHandler
    {
        $registry = new Registry();
        foreach ($registrationOrder as $toolName) {
            $registry->registerTool($this->tool($toolName), static fn (): string => '');
        }

        $requestStack = new RequestStack();
        $requestStack->push(HttpFoundationRequest::create(
            '/api/_mcp',
            'POST',
            content: $stateless ? json_encode([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/list',
                'params' => ['_meta' => [RequestMeta::PROTOCOL_VERSION => ProtocolVersion::V2026_07_28->value]],
            ], \JSON_THROW_ON_ERROR) : null,
        ));

        return new McpAllowlistListRequestHandler(
            $registry,
            null,
            2,
            $advertisedTools,
            requestStack: $requestStack,
        );
    }

    /**
     * @return list<string>
     */
    private function metaTools(): array
    {
        return ['shopware-tool-search', McpToolsetRegistry::LIST_TOOLSETS_TOOL, McpToolsetRegistry::ENABLE_TOOLSET_TOOL];
    }

    /**
     * @param list<string>|null $allowlistTools null = unrestricted
     */
    private function connectUrlHandler(
        string $uri,
        ?array $allowlistTools = null,
        ?string $sessionId = null,
        ?McpToolsetSessionStorage $toolsetSessionStorage = null,
        bool $stateless = false,
    ): McpAllowlistListRequestHandler {
        $registry = new Registry();
        foreach ([...$this->metaTools(), 'shopware-entity-search', 'shopware-order-state'] as $toolName) {
            $registry->registerTool($this->tool($toolName), static fn (): string => '');
        }

        $privilegeProvider = static::createStub(AppMcpPrivilegeProvider::class);
        $privilegeProvider->method('getAppToolPrivileges')->willReturn([]);
        $privilegeProvider->method('getAppToolGroups')->willReturn([]);

        $toolsetRegistry = new McpToolsetRegistry(new McpCapabilityCatalog(
            $registry,
            $privilegeProvider,
            toolGroups: [
                'shopware-tool-search' => McpToolsetRegistry::DISCOVERY_GROUP,
                McpToolsetRegistry::LIST_TOOLSETS_TOOL => McpToolsetRegistry::DISCOVERY_GROUP,
                McpToolsetRegistry::ENABLE_TOOLSET_TOOL => McpToolsetRegistry::DISCOVERY_GROUP,
                'shopware-entity-search' => 'entity',
                'shopware-order-state' => 'order',
            ],
        ));

        $requestStack = new RequestStack();
        $requestStack->push(HttpFoundationRequest::create(
            $uri,
            'POST',
            server: $sessionId !== null ? ['HTTP_MCP_SESSION_ID' => $sessionId] : [],
            content: $stateless ? json_encode([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/list',
                'params' => ['_meta' => [RequestMeta::PROTOCOL_VERSION => ProtocolVersion::V2026_07_28->value]],
            ], \JSON_THROW_ON_ERROR) : null,
        ));

        return $this->createHandler(
            $registry,
            new McpAllowlist(tools: $allowlistTools, resources: [], prompts: []),
            advertisedTools: $this->metaTools(),
            toolsetRegistry: $toolsetRegistry,
            toolsetSessionStorage: $toolsetSessionStorage ?? static::createStub(McpToolsetSessionStorage::class),
            requestStack: $requestStack,
        );
    }

    /**
     * @param list<string> $advertisedTools
     */
    private function createHandler(
        RegistryInterface $registry,
        McpAllowlist $allowlist,
        array $advertisedTools = ['shopware-tool-search', 'tool-a', 'tool-b', 'tool-c', 'tool-d', 'tool-e'],
        ?McpToolsetRegistry $toolsetRegistry = null,
        ?McpToolsetSessionStorage $toolsetSessionStorage = null,
        ?RequestStack $requestStack = null,
    ): McpAllowlistListRequestHandler {
        $allowlistProvider = static::createStub(McpAllowlistProvider::class);
        $allowlistProvider->method('forCurrentRequest')->willReturn($allowlist);

        return new McpAllowlistListRequestHandler(
            $registry,
            $allowlistProvider,
            2,
            $advertisedTools,
            $toolsetRegistry,
            $toolsetSessionStorage,
            $requestStack,
            $requestStack !== null ? new McpRequestedToolsetResolver($requestStack) : null,
        );
    }

    private function handleToolsList(McpAllowlistListRequestHandler $handler, ?string $cursor): ListToolsResult
    {
        $response = $handler->handle((new ListToolsRequest($cursor))->withId(1), static::createStub(SessionInterface::class));
        static::assertInstanceOf(ListToolsResult::class, $response->result);

        return $response->result;
    }

    private function handleResourcesList(McpAllowlistListRequestHandler $handler, ?string $cursor): ListResourcesResult
    {
        $response = $handler->handle((new ListResourcesRequest($cursor))->withId(1), static::createStub(SessionInterface::class));
        static::assertInstanceOf(ListResourcesResult::class, $response->result);

        return $response->result;
    }

    private function handlePromptsList(McpAllowlistListRequestHandler $handler, ?string $cursor): ListPromptsResult
    {
        $response = $handler->handle((new ListPromptsRequest($cursor))->withId(1), static::createStub(SessionInterface::class));
        static::assertInstanceOf(ListPromptsResult::class, $response->result);

        return $response->result;
    }

    private function tool(string $name): Tool
    {
        return new Tool(
            name: $name,
            title: null,
            inputSchema: ['type' => 'object', 'properties' => [], 'required' => null],
            description: null,
            annotations: null,
        );
    }

    private function resource(string $name): ResourceDefinition
    {
        return new ResourceDefinition(
            uri: 'shopware://' . $name,
            name: $name,
        );
    }
}
