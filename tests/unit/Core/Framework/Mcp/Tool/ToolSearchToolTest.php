<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool;

use Mcp\Capability\Registry;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Tool;
use Mcp\Server\Stateless\RequestMeta;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\McpToolsetRegistry;
use Shopware\Core\Framework\Mcp\Tool\Search\ToolSearch;
use Shopware\Core\Framework\Mcp\Tool\ToolSearchTool;
use Shopware\Core\System\Tax\TaxDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ToolSearchTool::class)]
class ToolSearchToolTest extends TestCase
{
    public function testSearchReturnsMatchingToolDefinitions(): void
    {
        $tool = new ToolSearchTool($this->registry(), new ToolSearch());

        $data = $tool('read entity');

        static::assertFalse($data->isError());
        static::assertIsArray($data->data);
        $match = $data->data[0]['tool'];
        static::assertInstanceOf(Tool::class, $match);
        static::assertSame('shopware-entity-read', $match->name);
        static::assertSame(2, $data->meta['totalCandidates']);
    }

    public function testResultCarriesToolsetEnableUsageHint(): void
    {
        $tool = new ToolSearchTool($this->registry(), new ToolSearch());

        $data = $tool('read entity');

        static::assertArrayHasKey('usage', $data->meta);
        static::assertStringContainsString('shopware-toolset-enable', $data->meta['usage']);
        static::assertStringContainsString('Before you call it', $data->meta['usage'], 'clients that call only advertised tools refuse a call made before the toolset is enabled');
    }

    public function testEmptyResultCarriesNoUsageHint(): void
    {
        $tool = new ToolSearchTool($this->registry(), new ToolSearch());

        $data = $tool('xylophone');

        static::assertSame([], $data->data);
        static::assertArrayNotHasKey('usage', $data->meta, 'a hint to enable a toolset costs the model two useless steps when nothing matched');
    }

    public function testStatelessEmptyResultCarriesNoUsageHint(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(self::statelessRequest('tools/call'));

        $tool = new ToolSearchTool($this->registry(), new ToolSearch(), null, $this->toolsetRegistry(), $requestStack);

        $data = $tool('xylophone', 20);

        static::assertSame([], $data->data);
        static::assertArrayNotHasKey('usage', $data->meta);
    }

    public function testHandshakeResultNamesTheToolsetToEnable(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('/api/_mcp', 'POST'));

        $tool = new ToolSearchTool($this->registry(), new ToolSearch(), null, $this->toolsetRegistry(), $requestStack);

        $data = $tool('read entity', 20);

        static::assertIsArray($data->data);
        $match = $data->data[0]['tool'];
        static::assertInstanceOf(Tool::class, $match);
        static::assertSame('shopware-entity-read', $match->name);
        static::assertSame('entity', $data->data[0]['toolset']);
        static::assertStringContainsString('shopware-toolset-enable', $data->meta['usage']);
        static::assertStringNotContainsString('shopware-toolsets-list', $data->meta['usage'], 'the match names its toolset, so listing the toolsets first is a wasted step');
    }

    public function testStatelessResultNamesTheToolsetAndPointsToToolsetsInTheUrl(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(self::statelessRequest('tools/call'));

        $tool = new ToolSearchTool($this->registry(), new ToolSearch(), null, $this->toolsetRegistry(), $requestStack);

        $data = $tool('read entity', 20);

        static::assertIsArray($data->data);
        $match = $data->data[0]['tool'];
        static::assertInstanceOf(Tool::class, $match);
        static::assertSame('shopware-entity-read', $match->name);
        static::assertSame('entity', $data->data[0]['toolset']);
        static::assertSame(2, $data->meta['totalCandidates']);
        static::assertStringContainsString('?toolsets=', $data->meta['usage']);
        static::assertStringNotContainsString('shopware-toolset-enable', $data->meta['usage']);
        static::assertStringNotContainsString('shopware-toolsets-list', $data->meta['usage']);
    }

    public function testStatelessSearchDoesNotFindTheToolsetSessionTools(): void
    {
        $registry = $this->registry();
        $registry->registerTool(self::tool(McpToolsetRegistry::ENABLE_TOOLSET_TOOL, 'Enable one MCP toolset'), 'Acme\\EnableTool');
        $registry->registerTool(self::tool(McpToolsetRegistry::LIST_TOOLSETS_TOOL, 'List the MCP toolsets'), 'Acme\\ListTool');

        $requestStack = new RequestStack();
        $requestStack->push(self::statelessRequest('tools/call'));

        $tool = new ToolSearchTool($registry, new ToolSearch(), null, $this->toolsetRegistry(), $requestStack);

        $data = $tool('toolset', 20);

        static::assertSame([], $data->data);
        static::assertSame(2, $data->meta['totalCandidates']);
    }

    public function testResultNamesTheEntityOfTheQueryForAnEntityTool(): void
    {
        $data = $this->entityAwareTool(['tax:read'])('count taxes', 20);

        static::assertIsArray($data->data);
        $entities = [];
        foreach ($data->data as $entry) {
            static::assertInstanceOf(Tool::class, $entry['tool']);
            $entities[$entry['tool']->name] = $entry['entity'] ?? null;
        }

        static::assertSame(['acme-tax-report' => null, 'shopware-entity-aggregate' => 'tax'], $entities);
    }

    public function testMatchesAFieldOfTheEntityOfTheQuery(): void
    {
        $data = $this->entityAwareTool(['tax:read'])('average position of taxes', 20);

        static::assertIsArray($data->data);
        $first = $data->data[0];
        static::assertInstanceOf(Tool::class, $first['tool']);
        static::assertSame('shopware-entity-aggregate', $first['tool']->name);
        static::assertSame(['description:token', 'field', 'entity'], $first['matchedIn']);
    }

    public function testResultNamesNoEntityTheCallerMayNotRead(): void
    {
        $data = $this->entityAwareTool([])('count taxes', 20);

        static::assertIsArray($data->data);
        static::assertNotSame([], $data->data);
        foreach ($data->data as $entry) {
            static::assertArrayNotHasKey('entity', $entry);
        }
    }

    public function testEntitySchemaToolMatchesTheEntityWithoutPrivilege(): void
    {
        $data = $this->entityAwareTool([])('tax schema', 20);

        static::assertIsArray($data->data);
        static::assertCount(1, $data->data);
        $first = $data->data[0];
        static::assertInstanceOf(Tool::class, $first['tool']);
        static::assertSame('shopware-entity-schema', $first['tool']->name);
        static::assertSame('tax', $first['entity'] ?? null);
    }

    public function testToolWithoutPrivilegeMatchesNoEntityWithoutAnEntityParameter(): void
    {
        $data = $this->entityAwareTool([], [])('tax schema', 20);

        static::assertIsArray($data->data);
        // Without the entity parameter from #[McpToolRequiresNoPrivilege], no tool matches the entity of the query.
        static::assertSame([], array_filter(array_map(static fn (array $entry): ?string => $entry['entity'] ?? null, $data->data)));
    }

    /**
     * @param list<string> $permissions
     * @param array<string, string> $entityParamsWithoutPrivilege
     */
    private function entityAwareTool(array $permissions, array $entityParamsWithoutPrivilege = ['shopware-entity-schema' => 'entity']): ToolSearchTool
    {
        $registry = new Registry();
        $registry->registerTool(self::tool('shopware-entity-aggregate', 'The correct tool for count, sum and average questions.'), 'Acme\\AggregateTool');
        $registry->registerTool(self::tool('acme-tax-report', 'Reports the count of taxes applied.'), 'Acme\\ReportTool');
        $registry->registerTool(self::tool('shopware-entity-schema', 'Get the field schema of an entity definition.'), 'Acme\\SchemaTool');

        $definitions = new StaticDefinitionInstanceRegistry(
            [TaxDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );

        $source = new AdminApiSource(null);
        $source->setPermissions($permissions);
        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn(new Context($source));

        return new ToolSearchTool($registry, new ToolSearch(), null, null, null, $definitions, $contextProvider, [
            'shopware-entity-aggregate' => ['static' => [], 'entityParam' => 'entity', 'operations' => ['read']],
            'acme-tax-report' => ['static' => ['order:read'], 'entityParam' => null, 'operations' => []],
        ], $entityParamsWithoutPrivilege);
    }

    private function toolsetRegistry(): McpToolsetRegistry
    {
        $registry = static::createStub(McpToolsetRegistry::class);
        $registry->method('toolsets')->willReturn([
            ['name' => 'entity', 'title' => 'Entity tools', 'description' => 'Entity', 'tools' => ['shopware-entity-read', 'shopware-entity-search']],
        ]);

        return $registry;
    }

    private function registry(): Registry
    {
        $registry = new Registry();
        $registry->registerTool(self::tool('shopware-entity-search', 'Search entities'), 'Acme\\SearchTool');
        $registry->registerTool(self::tool('shopware-entity-read', 'Read one entity by ID'), 'Acme\\ReadTool');

        return $registry;
    }

    private static function tool(string $name, string $description): Tool
    {
        return new Tool(
            name: $name,
            title: null,
            inputSchema: ['type' => 'object', 'properties' => [], 'required' => []],
            description: $description,
            annotations: null,
        );
    }

    private static function statelessRequest(string $method): Request
    {
        return Request::create('/api/_mcp', 'POST', content: json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => ['_meta' => [RequestMeta::PROTOCOL_VERSION => ProtocolVersion::V2026_07_28->value]],
        ], \JSON_THROW_ON_ERROR));
    }
}
