<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Feedback;

use Mcp\Capability\Registry;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Tool;
use Mcp\Server\RequestContext;
use Mcp\Server\Session\SessionInterface;
use Mcp\Server\Stateless\RequestMeta;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlist;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistProvider;
use Shopware\Core\Framework\Mcp\Feedback\McpFeedbackEnvironment;
use Shopware\Core\Framework\Mcp\Loader\AppMcpPrivilegeProvider;
use Shopware\Core\Framework\Mcp\McpAllowedHostsProvider;
use Shopware\Core\Framework\Mcp\McpRequestedToolsetResolver;
use Shopware\Core\Framework\Mcp\McpToolsetRegistry;
use Shopware\Core\Framework\Mcp\McpToolsetSessionStorage;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\KernelPluginCollection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpFeedbackEnvironment::class)]
class McpFeedbackEnvironmentTest extends TestCase
{
    private Registry $registry;

    private RequestStack $requestStack;

    /**
     * @var array<string, string>
     */
    private array $appToolGroups = [];

    private McpAllowlist $allowlist;

    /**
     * @var list<string>
     */
    private array $enabledInSession = [];

    /**
     * @var list<string>
     */
    private array $allowedHosts = [];

    /**
     * @var list<array{name: string, title: string, description: string, tools: list<string>}>
     */
    private array $toolsets = [];

    protected function setUp(): void
    {
        $this->registry = new Registry();
        $this->registry->registerTool(self::tool('shopware-entity-search'), 'Shopware\\Core\\Framework\\Mcp\\Tool\\EntitySearchTool');
        $this->registry->registerTool(self::tool('shopware-entity-read'), ['Shopware\\Core\\Framework\\Mcp\\Tool\\EntityReadTool', '__invoke']);
        $this->registry->registerTool(self::tool('acme-report-revenue'), AcmeRevenueTool::class);
        $this->registry->registerTool(self::tool('other-bundle-tool'), 'Vendor\\OtherBundle\\Tool');
        $this->registry->registerTool(self::tool('fooapp-lookup'), static fn (): string => '');
        $this->registry->registerTool(self::tool('swag-test-tool'), 'Swag\\McpTest\\Tool');
        $this->registry->registerTool(self::tool(McpToolsetRegistry::TOOL_SEARCH_TOOL), 'Shopware\\Core\\Framework\\Mcp\\Tool\\ToolSearchTool');

        $this->requestStack = new RequestStack();
        $this->allowlist = McpAllowlist::unrestricted();
        $this->appToolGroups = ['fooapp-lookup' => 'FooApp', 'swagapp-check' => 'SwagApp'];
        $this->enabledInSession = [];
        $this->allowedHosts = [];
        $this->toolsets = [
            ['name' => 'entity', 'title' => 'Entity', 'description' => '', 'tools' => ['shopware-entity-search']],
            ['name' => 'order', 'title' => 'Order', 'description' => '', 'tools' => []],
            ['name' => 'FooApp', 'title' => 'Foo App', 'description' => '', 'tools' => ['fooapp-lookup']],
            ['name' => 'SwagApp', 'title' => 'Swag App', 'description' => '', 'tools' => ['swagapp-check']],
        ];
    }

    public function testNamesOnlyToolsOfTheCatalogueAsKnown(): void
    {
        static::assertSame(
            ['shopware-made-up'],
            $this->environment()->unknownTools(['shopware-entity-search', 'shopware-made-up', 'shopware-made-up', 'fooapp-lookup']),
        );
    }

    public function testKnownToolsFollowTheAllowlistOfTheCaller(): void
    {
        $this->allowlist = new McpAllowlist(['shopware-entity-search'], null, null);

        static::assertSame(
            ['shopware-entity-read', 'acme-report-revenue'],
            $this->environment()->unknownTools(['shopware-entity-search', 'shopware-entity-read', 'acme-report-revenue']),
        );
    }

    public function testDiscoveryToolsAreKnownEvenWhenTheAllowlistOmitsThem(): void
    {
        $this->allowlist = McpAllowlist::blocked();

        static::assertSame([], $this->environment()->unknownTools([McpToolsetRegistry::TOOL_SEARCH_TOOL, McpToolsetRegistry::LIST_TOOLSETS_TOOL]));
    }

    public function testDescribesVersionClientProtocolToolsetsAndOwningExtensions(): void
    {
        $this->requestStack->push($this->request('toolsets=entity,FooApp,unknown-toolset', 'session-1'));
        $this->enabledInSession = ['order', 'SwagApp', 'not-a-toolset'];

        $description = $this->environment()->describe(
            $this->handshakeContext('claude-code', '2.1.0'),
            ['shopware-entity-search', 'shopware-entity-read', 'acme-report-revenue', 'fooapp-lookup', 'other-bundle-tool', 'swag-test-tool', 'swagapp-check'],
        );

        // Only extensions of shopware AG keep their names; a custom one may carry the name of the shop.
        static::assertSame([
            'shopwareVersion' => '6.7.11.1',
            'protocolVersion' => '2025-06-18',
            'client' => ['name' => 'claude-code', 'version' => '2.1.0'],
            'toolsets' => ['entity', McpFeedbackEnvironment::CUSTOM_TOOLSET, 'order', 'SwagApp'],
            'extensions' => [
                ['type' => 'app', 'name' => 'SwagApp'],
                ['type' => 'app', 'name' => McpFeedbackEnvironment::CUSTOM_APP],
                ['type' => 'plugin', 'name' => 'SwagMcpTestPlugin'],
                ['type' => 'plugin', 'name' => McpFeedbackEnvironment::CUSTOM_PLUGIN],
            ],
        ], $description);
    }

    public function testReplacesTheNamesOfToolsOfCustomExtensions(): void
    {
        $environment = $this->environment();

        static::assertSame(McpFeedbackEnvironment::CUSTOM_PLUGIN_TOOL, $environment->reportedToolName('acme-report-revenue'));
        static::assertSame(McpFeedbackEnvironment::CUSTOM_APP_TOOL, $environment->reportedToolName('fooapp-lookup'));
        static::assertSame('swag-test-tool', $environment->reportedToolName('swag-test-tool'));
        static::assertSame('swagapp-check', $environment->reportedToolName('swagapp-check'));
        static::assertSame('shopware-entity-search', $environment->reportedToolName('shopware-entity-search'));
        static::assertSame('other-bundle-tool', $environment->reportedToolName('other-bundle-tool'));
    }

    public function testShopLiteralsHaveTheNamesOfCustomExtensionsWithTheirToolsAndToolsets(): void
    {
        $this->toolsets[] = ['name' => 'acme', 'title' => 'Acme', 'description' => '', 'tools' => ['acme-report-revenue']];
        // A custom tool in a toolset of Core does not make the name of that toolset custom.
        $this->toolsets[] = ['name' => 'product', 'title' => 'Product', 'description' => '', 'tools' => ['acme-report-revenue', 'shopware-entity-search']];

        static::assertSame(
            ['AcmeMcpPlugin', 'FooApp', 'acme-report-revenue', 'fooapp-lookup', 'acme'],
            $this->environment()->shopLiterals(),
        );
    }

    public function testIgnoresTheSessionIdOfAStatelessRequest(): void
    {
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'shopware-mcp-feedback', 'arguments' => [], '_meta' => [RequestMeta::PROTOCOL_VERSION => ProtocolVersion::V2026_07_28->value]],
        ], \JSON_THROW_ON_ERROR);
        $request = Request::create('/api/_mcp?toolsets=entity', 'POST', content: $body);
        $request->headers->set('Mcp-Session-Id', 'session-of-someone-else');
        $request->headers->set('MCP-Protocol-Version', ProtocolVersion::V2026_07_28->value);
        $this->requestStack->push($request);
        $this->enabledInSession = ['order'];

        $description = $this->environment()->describe(null, []);

        static::assertSame(['entity'], $description['toolsets']);
    }

    public function testCoreToolsAndInactivePluginsAreNotReportedAsExtensions(): void
    {
        $description = $this->environment(pluginActive: false)->describe(null, ['shopware-entity-search', 'acme-report-revenue']);

        static::assertSame([], $description['extensions']);
    }

    public function testToolsWithoutAHandlerClassOrRegistryEntryAreNotReportedAsExtensions(): void
    {
        $this->registry->registerTool(self::tool('closure-tool'), static fn (): string => '');

        $description = $this->environment()->describe(null, ['closure-tool', McpToolsetRegistry::LIST_TOOLSETS_TOOL]);

        static::assertSame([], $description['extensions']);
    }

    public function testWithoutARegistryOnlyTheDiscoveryToolsAreKnownAndNoExtensionIsReported(): void
    {
        $environment = $this->environment(withRegistry: false);

        static::assertSame(
            ['shopware-entity-search'],
            $environment->unknownTools(['shopware-entity-search', McpToolsetRegistry::TOOL_SEARCH_TOOL]),
        );
        static::assertSame([], $environment->describe(null, ['acme-report-revenue'])['extensions']);
    }

    public function testTakesTheClientFromTheMetaOfAStatelessRequest(): void
    {
        $request = CallToolRequest::fromArray([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'shopware-entity-search',
                'arguments' => [],
                '_meta' => [
                    RequestMeta::PROTOCOL_VERSION => ProtocolVersion::V2026_07_28->value,
                    RequestMeta::CLIENT_INFO => ['name' => 'cursor', 'version' => '3.0'],
                ],
            ],
        ]);

        $context = new RequestContext($this->session(null), $request);
        $description = $this->environment()->describe($context, []);

        static::assertSame('2026-07-28', $description['protocolVersion']);
        static::assertSame(['name' => 'cursor', 'version' => '3.0'], $description['client']);
    }

    public function testReportsNothingAboutAnUnknownClientOrProtocol(): void
    {
        $description = $this->environment()->describe(null, []);

        static::assertNull($description['protocolVersion']);
        static::assertSame(['name' => null, 'version' => null], $description['client']);
        static::assertSame([], $description['toolsets']);
    }

    public function testShopLiteralsAreTheHostOfTheCurrentRequest(): void
    {
        $this->appToolGroups = [];
        $this->requestStack->push(Request::create('https://customer-shop.example:8443/api/_mcp'));

        static::assertSame(
            ['customer-shop.example', 'customer-shop.example:8443', 'https://customer-shop.example:8443'],
            $this->environment(pluginActive: false)->shopLiterals(),
        );
    }

    public function testHasNoShopLiteralsWithoutARequestOrDomains(): void
    {
        $this->appToolGroups = [];
        static::assertSame([], $this->environment(pluginActive: false)->shopLiterals());
    }

    public function testShopLiteralsAreTheHostsOfAppUrlAndTheSalesChannelDomainsExceptLocalOnes(): void
    {
        $this->appToolGroups = [];
        $this->allowedHosts = ['localhost', '127.0.0.1', '[::1]', 'admin.customer-shop.example', 'meinshop.at'];
        $this->requestStack->push(Request::create('https://admin.customer-shop.example/api/_mcp'));

        static::assertSame(
            ['admin.customer-shop.example', 'https://admin.customer-shop.example', 'meinshop.at'],
            $this->environment(pluginActive: false)->shopLiterals(),
        );
    }

    public function testShopLiteralsHaveTheDomainsWithoutARequest(): void
    {
        $this->appToolGroups = [];
        $this->allowedHosts = ['localhost', 'meinshop.at'];

        static::assertSame(['meinshop.at'], $this->environment(pluginActive: false)->shopLiterals());
    }

    private function environment(bool $pluginActive = true, bool $withRegistry = true): McpFeedbackEnvironment
    {
        $allowlistProvider = static::createStub(McpAllowlistProvider::class);
        $allowlistProvider->method('forCurrentRequest')->willReturn($this->allowlist);

        $appProvider = static::createStub(AppMcpPrivilegeProvider::class);
        $appProvider->method('getAppToolGroups')->willReturn($this->appToolGroups);

        $toolsetRegistry = static::createStub(McpToolsetRegistry::class);
        $toolsetRegistry->method('toolsets')->willReturn($this->toolsets);

        $storage = static::createStub(McpToolsetSessionStorage::class);
        $storage->method('enabledToolsets')->willReturn($this->enabledInSession);

        $allowedHostsProvider = static::createStub(McpAllowedHostsProvider::class);
        $allowedHostsProvider->method('getAllowedHosts')->willReturn($this->allowedHosts);

        return new McpFeedbackEnvironment(
            '6.7.11.1',
            $withRegistry ? $this->registry : null,
            $allowlistProvider,
            new KernelPluginCollection([
                AcmeMcpPlugin::class => new AcmeMcpPlugin($pluginActive, __DIR__),
                SwagMcpTestPlugin::class => new SwagMcpTestPlugin(true, __DIR__),
            ]),
            $appProvider,
            $toolsetRegistry,
            new McpRequestedToolsetResolver($this->requestStack),
            $storage,
            $this->requestStack,
            $allowedHostsProvider,
        );
    }

    private function request(string $query, string $sessionId): Request
    {
        $request = Request::create('/api/_mcp?' . $query, 'POST');
        $request->headers->set('Mcp-Session-Id', $sessionId);

        return $request;
    }

    private function handshakeContext(string $clientName, string $clientVersion): RequestContext
    {
        $session = $this->session(['name' => $clientName, 'version' => $clientVersion]);

        return new RequestContext($session, new CallToolRequest('shopware-entity-search', []));
    }

    /**
     * @param array<string, string>|null $clientInfo
     */
    private function session(?array $clientInfo): SessionInterface
    {
        $session = static::createStub(SessionInterface::class);
        $session->method('get')->willReturnCallback(static fn (string $key): mixed => match ($key) {
            'client_info' => $clientInfo,
            'protocol_version' => '2025-06-18',
            default => null,
        });

        return $session;
    }

    private static function tool(string $name): Tool
    {
        return new Tool(
            name: $name,
            title: null,
            inputSchema: ['type' => 'object', 'properties' => [], 'required' => []],
            description: $name,
            annotations: null,
        );
    }
}

/**
 * @internal
 */
class AcmeMcpPlugin extends Plugin
{
}

/**
 * @internal
 */
class AcmeRevenueTool
{
}

/**
 * @internal
 */
class SwagMcpTestPlugin extends Plugin
{
    public function getNamespace(): string
    {
        return 'Swag\\McpTest';
    }
}
