<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp;

use Mcp\Capability\Registry;
use Mcp\Schema\Prompt;
use Mcp\Schema\ResourceDefinition;
use Mcp\Schema\ResourceTemplate;
use Mcp\Schema\Tool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Loader\AppMcpPrivilegeProvider;
use Shopware\Core\Framework\Mcp\McpCapabilityCatalog;
use Shopware\Core\Framework\Mcp\McpToolsetRegistry;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpCapabilityCatalog::class)]
class McpCapabilityCatalogTest extends TestCase
{
    public function testEnrichedToolsReturnsEmptyListWhenNoToolsRegistered(): void
    {
        $catalog = new McpCapabilityCatalog(new Registry(), $this->stubPrivilegeProvider());

        static::assertSame([], $catalog->enrichedTools());
        static::assertSame(0, $catalog->totalToolCount());
    }

    public function testEnrichedToolsReturnsEntriesSortedByName(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'zeta-tool', 'Zeta');
        $this->registerTool($registry, 'alpha-tool', 'Alpha');
        $this->registerTool($registry, 'middle-tool', 'Middle');

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        $names = array_column($catalog->enrichedTools(), 'name');
        static::assertSame(['alpha-tool', 'middle-tool', 'zeta-tool'], $names);
    }

    public function testEnrichedToolsSortsNumericLookingNamesByteWise(): void
    {
        // `<=>` would compare these as numbers: '9' before '10', and '10' equal to '1e1'
        $registry = new Registry();
        $this->registerTool($registry, '9', 'Nine');
        $this->registerTool($registry, '1e1', 'Exponent');
        $this->registerTool($registry, '10', 'Ten');

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        static::assertSame(['10', '1e1', '9'], array_column($catalog->enrichedTools(), 'name'));
    }

    public function testEnrichedToolsAttachesDependenciesAndCorePrivileges(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'shopware-entity-delete', 'Delete');

        $catalog = new McpCapabilityCatalog(
            $registry,
            $this->stubPrivilegeProvider(),
            ['shopware-entity-delete' => ['shopware-entity-search', 'shopware-entity-schema']],
            ['shopware-entity-delete' => ['static' => [], 'entityParam' => 'entity', 'operations' => ['delete'], 'entityRequirements' => [['entityParam' => 'entity', 'operations' => ['delete'], 'dependsOnArguments' => false]]]],
        );

        $tools = $catalog->enrichedTools();

        static::assertCount(1, $tools);
        static::assertSame(
            ['shopware-entity-search', 'shopware-entity-schema'],
            $tools[0]['dependencies'],
        );
        static::assertSame(
            ['static' => [], 'entityParam' => 'entity', 'operations' => ['delete'], 'entityRequirements' => [['entityParam' => 'entity', 'operations' => ['delete'], 'dependsOnArguments' => false]]],
            $tools[0]['requiredPrivileges'],
        );
    }

    public function testEnrichedToolsIncludesConfiguredGroup(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'shopware-entity-search', 'Search');

        $catalog = new McpCapabilityCatalog(
            $registry,
            $this->stubPrivilegeProvider(),
            [],
            [],
            ['shopware-entity-search' => 'catalogue'],
        );

        static::assertSame('catalogue', $catalog->enrichedTools()[0]['group']);
    }

    public function testEnrichedToolsDerivesGroupFromLongestCommonNamePrefix(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'swag-my-plugin-orders', 'List orders');
        $this->registerTool($registry, 'swag-my-plugin-products', 'List products');
        $this->registerTool($registry, 'swag-other-plugin-customers', 'List customers');
        $this->registerTool($registry, 'swag-other-plugin-products', 'List products');

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        static::assertSame([
            'swag-my-plugin',
            'swag-my-plugin',
            'swag-other-plugin',
            'swag-other-plugin',
        ], array_column($catalog->enrichedTools(), 'group'));
    }

    public function testEnrichedToolsUsesFirstNameSegmentForSingleUnconfiguredTool(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'swag-order-export', 'Export orders');

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        static::assertSame('swag', $catalog->enrichedTools()[0]['group']);
    }

    public function testFindToolUsesGroupDerivedFromAllRegisteredTools(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'swag-my-plugin-orders', 'List orders');
        $this->registerTool($registry, 'swag-my-plugin-products', 'List products');

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        static::assertSame('swag-my-plugin', $catalog->findTool('swag-my-plugin-orders')['group'] ?? null);
    }

    public function testEnrichedToolsUsesRuntimeAppGroupWhenNoCompileTimeGroupExists(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'my-erp-sync-orders', 'Sync orders');

        $catalog = new McpCapabilityCatalog(
            $registry,
            $this->stubPrivilegeProvider([], ['my-erp-sync-orders' => 'my-erp']),
        );

        static::assertSame('my-erp', $catalog->enrichedTools()[0]['group']);
    }

    public function testCompileTimeGroupTakesPrecedenceOverRuntimeAppGroup(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'my-erp-sync-orders', 'Sync orders');

        $catalog = new McpCapabilityCatalog(
            $registry,
            $this->stubPrivilegeProvider([], ['my-erp-sync-orders' => 'my-erp']),
            [],
            [],
            ['my-erp-sync-orders' => 'catalogue'],
        );

        static::assertSame('catalogue', $catalog->enrichedTools()[0]['group']);
    }

    public function testAGroupNamedLikeTheAllSelectorResolvesToTheFallbackGroup(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'swag-report', 'Report');
        $this->registerTool($registry, 'my-erp-sync-orders', 'Sync orders');
        $this->registerTool($registry, 'all-stock', 'Stock');

        $catalog = new McpCapabilityCatalog(
            $registry,
            $this->stubPrivilegeProvider([], ['my-erp-sync-orders' => McpToolsetRegistry::ALL_TOOLSETS]),
            [],
            [],
            ['swag-report' => McpToolsetRegistry::ALL_TOOLSETS],
        );

        static::assertSame(
            [
                'all-stock' => McpToolsetRegistry::FALLBACK_GROUP,
                'my-erp-sync-orders' => McpToolsetRegistry::FALLBACK_GROUP,
                'swag-report' => McpToolsetRegistry::FALLBACK_GROUP,
            ],
            array_column($catalog->enrichedTools(), 'group', 'name'),
        );
    }

    public function testEnrichedToolsFallsBackToAppPrivilegesWhenNoCorePrivilegesDeclared(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'my-erp-sync-orders', 'Sync orders');

        $catalog = new McpCapabilityCatalog(
            $registry,
            $this->stubPrivilegeProvider(['my-erp-sync-orders' => ['order:read', 'order:update']]),
        );

        $tools = $catalog->enrichedTools();

        static::assertSame(
            ['static' => ['order:read', 'order:update'], 'entityParam' => null, 'operations' => [], 'entityRequirements' => []],
            $tools[0]['requiredPrivileges'],
        );
    }

    /**
     * @param array<string, mixed>|null $meta
     */
    #[DataProvider('deprecationMetaProvider')]
    public function testEnrichedToolsReadsDeprecationFromToolMeta(?array $meta, bool $expectedDeprecated, ?string $expectedReplacedBy): void
    {
        $registry = new Registry();
        $registry->registerTool(
            new Tool('swag-order-state', 'Order State', ['type' => 'object', 'properties' => [], 'required' => []], null, null, null, $meta),
            'Acme\\SwagOrderState',
        );

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        $tool = $catalog->enrichedTools()[0];
        static::assertSame($expectedDeprecated, $tool['deprecated']);
        static::assertSame($expectedReplacedBy, $tool['replacedBy']);
        static::assertSame($tool, $catalog->findTool('swag-order-state'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null, bool, string|null}>
     */
    public static function deprecationMetaProvider(): iterable
    {
        yield 'no meta' => [null, false, null];
        yield 'unrelated meta' => [['ranking' => 3], false, null];
        yield 'deprecated without replacement' => [[McpCapabilityCatalog::META_DEPRECATED => true], true, null];
        yield 'deprecated with replacement' => [
            [McpCapabilityCatalog::META_DEPRECATED => true, McpCapabilityCatalog::META_REPLACED_BY => 'swag-state-transition'],
            true,
            'swag-state-transition',
        ];
        yield 'only boolean true marks a tool as deprecated' => [[McpCapabilityCatalog::META_DEPRECATED => 'yes'], false, null];
        yield 'replacement is ignored on a tool that is not deprecated' => [
            [McpCapabilityCatalog::META_DEPRECATED => false, McpCapabilityCatalog::META_REPLACED_BY => 'swag-state-transition'],
            false,
            null,
        ];
        yield 'non-string replacement is dropped' => [
            [McpCapabilityCatalog::META_DEPRECATED => true, McpCapabilityCatalog::META_REPLACED_BY => ['swag-state-transition']],
            true,
            null,
        ];
        yield 'empty replacement is dropped' => [
            [McpCapabilityCatalog::META_DEPRECATED => true, McpCapabilityCatalog::META_REPLACED_BY => ''],
            true,
            null,
        ];
    }

    public function testEnrichedToolsReturnsNullPrivilegesWhenNoneDeclared(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'no-privs-tool', null);

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        $tools = $catalog->enrichedTools();

        static::assertNull($tools[0]['requiredPrivileges']);
        static::assertSame([], $tools[0]['dependencies']);
    }

    public function testEnrichedToolsAppliesAllowlistFilter(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'tool-a', 'A');
        $this->registerTool($registry, 'tool-b', 'B');
        $this->registerTool($registry, 'tool-c', 'C');

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        $names = array_column($catalog->enrichedTools(['tool-a', 'tool-c']), 'name');
        static::assertSame(['tool-a', 'tool-c'], $names);
    }

    public function testEnrichedToolsWithEmptyAllowlistReturnsNothing(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'tool-a', 'A');

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        static::assertSame([], $catalog->enrichedTools([]));
    }

    public function testFindToolReturnsNullForUnknownName(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'tool-a', 'A');

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        static::assertNull($catalog->findTool('does-not-exist'));
    }

    public function testFindToolReturnsEnrichedEntry(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'tool-a', 'A description');

        $catalog = new McpCapabilityCatalog(
            $registry,
            $this->stubPrivilegeProvider(),
            ['tool-a' => ['dep-1']],
        );

        $entry = $catalog->findTool('tool-a');

        static::assertNotNull($entry);
        static::assertSame('tool-a', $entry['name']);
        static::assertSame('A description', $entry['description']);
        static::assertSame(['dep-1'], $entry['dependencies']);
    }

    public function testEnrichedResourcesReturnsSortedList(): void
    {
        $registry = new Registry();
        $registry->registerResource(
            new ResourceDefinition('shopware://zzz', 'zzz-resource', null, 'Z Resource', null, null, null),
            'Acme\\ZzzResource',
        );
        $registry->registerResource(
            new ResourceDefinition('shopware://aaa', 'aaa-resource', null, 'A Resource', null, null, null),
            'Acme\\AaaResource',
        );

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        $resources = $catalog->enrichedResources();

        static::assertCount(2, $resources);
        static::assertSame('shopware://aaa', $resources[0]['uri']);
        static::assertSame('shopware://zzz', $resources[1]['uri']);
    }

    public function testEnrichedResourcesAppliesAllowlistFilter(): void
    {
        $registry = new Registry();
        $registry->registerResource(
            new ResourceDefinition('shopware://aaa', 'aaa-resource', null, 'A', null, null, null),
            'Acme\\AaaResource',
        );
        $registry->registerResource(
            new ResourceDefinition('shopware://bbb', 'bbb-resource', null, 'B', null, null, null),
            'Acme\\BbbResource',
        );

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        $resources = $catalog->enrichedResources(['shopware://aaa']);

        static::assertCount(1, $resources);
        static::assertSame('shopware://aaa', $resources[0]['uri']);
    }

    public function testEnrichedResourcesWithEmptyAllowlistReturnsNothing(): void
    {
        $registry = new Registry();
        $registry->registerResource(
            new ResourceDefinition('shopware://aaa', 'aaa-resource', null, 'A', null, null, null),
            'Acme\\AaaResource',
        );

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        static::assertSame([], $catalog->enrichedResources([]));
    }

    public function testEnrichedResourcesListsTemplatesAndFiltersThemByTheTemplateEntry(): void
    {
        $registry = new Registry();
        $registry->registerResource(
            new ResourceDefinition('shopware://aaa', 'aaa-resource', null, 'A', null, null, null),
            'Acme\\AaaResource',
        );
        $registry->registerResourceTemplate(
            new ResourceTemplate('shopware://openapi/admin/entity/{entity}', 'openapi-admin-entity', null, 'Schema', 'application/json'),
            'Acme\\OpenApiResource',
        );
        $registry->registerResourceTemplate(
            new ResourceTemplate('shopware://tool-result/{id}', 'tool-result'),
            'Acme\\ToolResultResource',
        );

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        static::assertSame(
            ['shopware://aaa', 'shopware://openapi/admin/entity/{entity}'],
            array_column($catalog->enrichedResources(), 'uri'),
            'The template is offered, the always allowed tool-result template is not.',
        );
        static::assertSame(
            ['shopware://openapi/admin/entity/{entity}'],
            array_column($catalog->enrichedResources(['shopware://openapi/admin/entity/{entity}']), 'uri'),
        );
        static::assertSame(
            ['shopware://openapi/admin/entity/{entity}'],
            array_column($catalog->enrichedResources(['shopware://openapi/admin/entity/product']), 'uri'),
            'A concrete URI of the template keeps the template listed, like resources/templates/list.',
        );
        static::assertSame(
            ['shopware://aaa'],
            array_column($catalog->enrichedResources(['shopware://aaa']), 'uri'),
        );
    }

    public function testEnrichedPromptsReturnsSortedList(): void
    {
        $registry = new Registry();
        $registry->registerPrompt(
            new Prompt('zzz-prompt', null, 'Z prompt', []),
            'Acme\\ZzzPrompt',
            [],
        );
        $registry->registerPrompt(
            new Prompt('aaa-prompt', null, 'A prompt', []),
            'Acme\\AaaPrompt',
            [],
        );

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        $prompts = $catalog->enrichedPrompts();

        static::assertCount(2, $prompts);
        static::assertSame('aaa-prompt', $prompts[0]['name']);
        static::assertSame('zzz-prompt', $prompts[1]['name']);
    }

    public function testEnrichedPromptsAppliesAllowlistFilter(): void
    {
        $registry = new Registry();
        $registry->registerPrompt(
            new Prompt('prompt-a', null, 'A', []),
            'Acme\\PromptA',
            [],
        );
        $registry->registerPrompt(
            new Prompt('prompt-b', null, 'B', []),
            'Acme\\PromptB',
            [],
        );

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        $prompts = $catalog->enrichedPrompts(['prompt-a']);

        static::assertCount(1, $prompts);
        static::assertSame('prompt-a', $prompts[0]['name']);
    }

    public function testEnrichedPromptsWithEmptyAllowlistReturnsNothing(): void
    {
        $registry = new Registry();
        $registry->registerPrompt(
            new Prompt('prompt-a', null, 'A', []),
            'Acme\\PromptA',
            [],
        );

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        static::assertSame([], $catalog->enrichedPrompts([]));
    }

    public function testEnrichedToolsIncludesTitle(): void
    {
        $registry = new Registry();
        $registry->registerTool(
            new Tool('my-tool', 'My Human-Readable Tool', ['type' => 'object', 'properties' => [], 'required' => []], 'desc', null),
            'Acme\\MyTool',
        );

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());
        $tools = $catalog->enrichedTools();

        static::assertSame('My Human-Readable Tool', $tools[0]['title']);
    }

    public function testEnrichedToolsIncludesNullTitleWhenNotSet(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'tool-a', 'desc');

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        static::assertNull($catalog->enrichedTools()[0]['title']);
    }

    public function testEnrichedPromptsIncludesTitle(): void
    {
        $registry = new Registry();
        $registry->registerPrompt(
            new Prompt('my-prompt', 'My Human-Readable Prompt', 'desc', []),
            'Acme\\MyPrompt',
            [],
        );

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());
        $prompts = $catalog->enrichedPrompts();

        static::assertSame('My Human-Readable Prompt', $prompts[0]['title']);
    }

    public function testEnrichedPromptsIncludesNullTitleWhenNotSet(): void
    {
        $registry = new Registry();
        $registry->registerPrompt(
            new Prompt('prompt-a', null, 'A', []),
            'Acme\\PromptA',
            [],
        );

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        static::assertNull($catalog->enrichedPrompts()[0]['title']);
    }

    public function testTotalToolCountReportsRegistrySize(): void
    {
        $registry = new Registry();
        $this->registerTool($registry, 'tool-a', null);
        $this->registerTool($registry, 'tool-b', null);

        $catalog = new McpCapabilityCatalog($registry, $this->stubPrivilegeProvider());

        static::assertSame(2, $catalog->totalToolCount());
    }

    public function testAllMethodsReturnEmptyOrNullWhenRegistryIsNull(): void
    {
        $catalog = new McpCapabilityCatalog(null, $this->stubPrivilegeProvider());

        static::assertSame([], $catalog->enrichedTools());
        static::assertSame([], $catalog->enrichedResources());
        static::assertSame([], $catalog->enrichedPrompts());
        static::assertNull($catalog->findTool('any-tool'));
        static::assertSame(0, $catalog->totalToolCount());
    }

    /**
     * @param array<string, list<string>> $appPrivileges
     * @param array<string, string> $appGroups
     */
    private function stubPrivilegeProvider(array $appPrivileges = [], array $appGroups = []): AppMcpPrivilegeProvider
    {
        $stub = static::createStub(AppMcpPrivilegeProvider::class);
        $stub->method('getAppToolPrivileges')->willReturn($appPrivileges);
        $stub->method('getAppToolGroups')->willReturn($appGroups);

        return $stub;
    }

    private function registerTool(Registry $registry, string $name, ?string $description): void
    {
        $registry->registerTool(
            new Tool($name, null, ['type' => 'object', 'properties' => [], 'required' => []], $description, null),
            'Acme\\' . str_replace('-', '', ucwords($name, '-')),
        );
    }
}
