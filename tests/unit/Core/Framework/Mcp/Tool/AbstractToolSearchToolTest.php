<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool;

use Mcp\Capability\Registry;
use Mcp\Schema\Tool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlist;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Tool\AbstractToolSearchTool;
use Shopware\Core\Framework\Mcp\Tool\OrderStateTool;
use Shopware\Core\Framework\Mcp\Tool\Search\ToolSearch;
use Shopware\Core\Framework\Mcp\Tool\ToolSearchTool;
use Shopware\Core\Framework\Util\Json;

/**
 * @internal
 *
 * Exercises the shared search flow through ToolSearchTool, the lightest concrete subclass.
 */
#[Package('framework')]
#[CoversClass(AbstractToolSearchTool::class)]
class AbstractToolSearchToolTest extends TestCase
{
    public function testEmbeddedToolDefinitionKeepsEmptyPropertiesAsAnObject(): void
    {
        // The tool definition is embedded as JSON in the tool-call result; a parameterless tool's
        // empty properties must serialize as {} there too, or strict clients (OpenAI) reject the
        // whole payload with `[] is not of type 'object'`. The SDK `Tool` is embedded as it is and keeps
        // the empty properties as an object.
        $tool = new ToolSearchTool($this->registry(), new ToolSearch());

        // The renderer encodes the data like this for the text block and `structuredContent`.
        $json = Json::encode($tool('read entity')->data);

        static::assertStringContainsString('"properties":{}', $json);
        static::assertStringNotContainsString('"properties":[]', $json);
    }

    public function testSearchIsScopedToAllowlist(): void
    {
        $allowlistProvider = static::createStub(McpAllowlistProvider::class);
        $allowlistProvider->method('forCurrentRequest')->willReturn(new McpAllowlist(
            tools: ['shopware-entity-search'],
            resources: null,
            prompts: null,
        ));

        $tool = new ToolSearchTool($this->registry(), new ToolSearch(), $allowlistProvider);

        $data = $tool('entity');
        $names = array_column(array_column($data->data, 'tool'), 'name');

        static::assertSame(['shopware-entity-search'], $names);
        static::assertSame(1, $data->meta['totalCandidates']);
    }

    public function testSearchToolDoesNotReturnItself(): void
    {
        $registry = $this->registry();
        $registry->registerTool(self::tool('shopware-tool-search', 'Search tools'), 'Acme\\ToolSearch');

        $tool = new ToolSearchTool($registry, new ToolSearch());

        $data = $tool('tool search');
        $names = array_column(array_column($data->data, 'tool'), 'name');

        static::assertNotContains('shopware-tool-search', $names);
    }

    public function testSearchLeavesOutDeprecatedTools(): void
    {
        $registry = new Registry();
        $registry->registerTool(self::tool(OrderStateTool::NAME, 'Deprecated, use shopware-state-transition instead. Change the state of an order.'), 'Acme\\OrderState');
        $registry->registerTool(self::tool('shopware-state-transition', 'Move records through their state machine, for example set an order to paid.'), 'Acme\\StateTransition');

        $tool = new ToolSearchTool($registry, new ToolSearch());

        $data = $tool('order state');
        $names = array_column(array_column($data->data, 'tool'), 'name');

        static::assertSame(['shopware-state-transition'], $names);
        static::assertSame(1, $data->meta['totalCandidates']);
    }

    public function testSearchFindsDeprecatedToolWhenTheAllowlistLeavesOutItsReplacement(): void
    {
        $registry = new Registry();
        $registry->registerTool(self::tool(OrderStateTool::NAME, 'Deprecated, use shopware-state-transition instead. Change the state of an order.'), 'Acme\\OrderState');
        $registry->registerTool(self::tool('shopware-state-transition', 'Move records through their state machine, for example set an order to paid.'), 'Acme\\StateTransition');

        $allowlistProvider = static::createStub(McpAllowlistProvider::class);
        $allowlistProvider->method('forCurrentRequest')->willReturn(new McpAllowlist(
            tools: [OrderStateTool::NAME],
            resources: null,
            prompts: null,
        ));

        $tool = new ToolSearchTool($registry, new ToolSearch(), $allowlistProvider);

        $data = $tool('order state');
        $names = array_column(array_column($data->data, 'tool'), 'name');

        static::assertSame([OrderStateTool::NAME], $names);
        static::assertSame(1, $data->meta['totalCandidates']);
    }

    public function testReturnsErrorWhenRegistryIsUnavailable(): void
    {
        $tool = new ToolSearchTool(null, new ToolSearch());

        $data = $tool('entity');

        static::assertTrue($data->isError());
        static::assertSame('MCP registry is not available.', $data->error->message);
    }

    /**
     * The search takes time in proportion to the length of the query, so a longer one is refused before it runs.
     * Characters are counted, not bytes, so a query in another script gets the same room.
     */
    public function testAQueryLongerThanTheLimitIsRefusedAndOneAtTheLimitIsSearched(): void
    {
        $tool = new ToolSearchTool($this->registry(), new ToolSearch());

        $atLimit = $tool('search entities ' . str_repeat('ü', AbstractToolSearchTool::MAX_QUERY_LENGTH - 16));
        static::assertFalse($atLimit->isError());

        $tooLong = $tool(str_repeat('product ', 125) . 'x');
        static::assertTrue($tooLong->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $tooLong->error->code);
        static::assertSame('The query has 1001 characters, the limit is 1000. Use a few keywords, such as "update product price".', $tooLong->error->message);
    }

    public function testSearchResultCountIsCappedAtTwenty(): void
    {
        $registry = new Registry();
        for ($i = 1; $i <= 25; ++$i) {
            $registry->registerTool(self::tool('shopware-entity-' . $i, 'Entity helper'), 'Acme\\Tool' . $i);
        }

        $tool = new ToolSearchTool($registry, new ToolSearch());

        $data = $tool('entity', 25);

        static::assertCount(20, $data->data);
        static::assertSame(25, $data->meta['totalCandidates']);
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
}
