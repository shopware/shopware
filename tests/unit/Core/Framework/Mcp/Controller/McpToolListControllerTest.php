<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Controller;

use Mcp\Capability\RegistryInterface;
use Mcp\Schema\Page;
use Mcp\Schema\Prompt;
use Mcp\Schema\ResourceDefinition;
use Mcp\Schema\Tool;
use Mcp\Server;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Controller\McpToolListController;
use Shopware\Core\Framework\Mcp\Loader\AppMcpPrivilegeProvider;
use Shopware\Core\Framework\Mcp\McpCapabilityCatalog;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpToolListController::class)]
class McpToolListControllerTest extends TestCase
{
    public function testListReturnsEmptyArrayWhenNoToolsRegistered(): void
    {
        $controller = $this->makeController(new Page([], null));
        $response = $controller->list();

        static::assertSame(200, $response->getStatusCode());
        static::assertSame([], json_decode((string) $response->getContent(), true));
    }

    public function testListReturnsToolNameAndDescription(): void
    {
        $page = new Page([self::makeTool('shopware-entity-search', 'Search entities')], null);
        $controller = $this->makeController($page);

        $data = json_decode((string) $controller->list()->getContent(), true);

        static::assertCount(1, $data);
        static::assertSame('shopware-entity-search', $data[0]['name']);
        static::assertSame('Search entities', $data[0]['description']);
        static::assertSame('shopware', $data[0]['group']);
    }

    public function testListSortsToolsAlphabetically(): void
    {
        $page = new Page([
            self::makeTool('shopware-entity-upsert'),
            self::makeTool('shopware-entity-search'),
            self::makeTool('shopware-entity-delete'),
        ], null);

        $controller = $this->makeController($page);
        $data = json_decode((string) $controller->list()->getContent(), true);

        static::assertSame(
            ['shopware-entity-delete', 'shopware-entity-search', 'shopware-entity-upsert'],
            array_column($data, 'name'),
        );
    }

    public function testListIncludesDependenciesFromConfig(): void
    {
        $page = new Page([self::makeTool('shopware-entity-delete')], null);
        $controller = $this->makeController($page, [
            'shopware-entity-delete' => ['shopware-entity-search', 'shopware-entity-schema'],
        ]);

        $data = json_decode((string) $controller->list()->getContent(), true);

        static::assertSame(
            ['shopware-entity-search', 'shopware-entity-schema'],
            $data[0]['dependencies'],
        );
    }

    public function testListDefaultsToEmptyDependenciesWhenToolNotConfigured(): void
    {
        $page = new Page([self::makeTool('shopware-entity-schema')], null);
        $controller = $this->makeController($page);

        $data = json_decode((string) $controller->list()->getContent(), true);

        static::assertSame([], $data[0]['dependencies']);
    }

    public function testListIncludesPrivilegesFromCompileTimeConfig(): void
    {
        $page = new Page([self::makeTool('shopware-entity-delete')], null);
        $entityRequirements = [
            ['entityParam' => 'entity', 'operations' => ['read'], 'dependsOnArguments' => false],
            ['entityParam' => 'entity', 'operations' => ['update'], 'dependsOnArguments' => false],
        ];
        $privileges = ['static' => ['product:read'], 'entityParam' => 'entity', 'operations' => ['read', 'update'], 'entityRequirements' => $entityRequirements];
        $controller = $this->makeController($page, [], ['shopware-entity-delete' => $privileges]);

        $data = json_decode((string) $controller->list()->getContent(), true);

        static::assertSame(['product:read'], $data[0]['requiredPrivileges']['static']);
        static::assertSame('entity', $data[0]['requiredPrivileges']['entityParam']);
        static::assertSame(['read', 'update'], $data[0]['requiredPrivileges']['operations']);
        static::assertSame($entityRequirements, $data[0]['requiredPrivileges']['entityRequirements']);
    }

    public function testListMergesAppToolPrivilegesFromDb(): void
    {
        $page = new Page([self::makeTool('MyApp-my-tool')], null);

        $provider = static::createStub(AppMcpPrivilegeProvider::class);
        $provider->method('getAppToolPrivileges')->willReturn([
            'MyApp-my-tool' => ['product:read', 'order:read'],
        ]);

        $controller = $this->makeController($page, [], [], $provider);
        $data = json_decode((string) $controller->list()->getContent(), true);

        static::assertSame(['product:read', 'order:read'], $data[0]['requiredPrivileges']['static']);
        static::assertNull($data[0]['requiredPrivileges']['entityParam']);
        static::assertSame([], $data[0]['requiredPrivileges']['operations']);
        static::assertSame([], $data[0]['requiredPrivileges']['entityRequirements']);
    }

    public function testCapabilitiesReturnsAllCapabilityTypes(): void
    {
        $toolsPage = new Page([self::makeTool('shopware-entity-search', 'Search')], null);
        $resourcesPage = new Page([
            new ResourceDefinition('shopware://entities', 'entities', null, 'All entities', null, null, null),
        ], null);
        $promptsPage = new Page([
            new Prompt('shopware-context', null, 'Context prompt', []),
        ], null);

        $controller = $this->makeController($toolsPage, [], [], null, $resourcesPage, $promptsPage);
        $response = $controller->capabilities();

        static::assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true);

        static::assertArrayHasKey('tools', $data);
        static::assertArrayHasKey('resources', $data);
        static::assertArrayHasKey('prompts', $data);
        static::assertSame('shopware-entity-search', $data['tools'][0]['name']);
        static::assertSame('shopware://entities', $data['resources'][0]['uri']);
        static::assertSame('shopware-context', $data['prompts'][0]['name']);
    }

    public function testListIncludesTitleWhenSet(): void
    {
        $page = new Page([
            new Tool(
                name: 'shopware-entity-search',
                title: 'Entity Search',
                inputSchema: ['type' => 'object', 'properties' => [], 'required' => null],
                description: 'Search entities',
                annotations: null,
            ),
        ], null);
        $controller = $this->makeController($page);

        $data = json_decode((string) $controller->list()->getContent(), true);

        static::assertSame('Entity Search', $data[0]['title']);
    }

    public function testCapabilitiesMarksToolsDeprecatedViaMeta(): void
    {
        $page = new Page([
            new Tool(
                name: 'shopware-order-state',
                title: 'Order State',
                inputSchema: ['type' => 'object', 'properties' => [], 'required' => null],
                description: null,
                annotations: null,
                meta: [McpCapabilityCatalog::META_DEPRECATED => true, McpCapabilityCatalog::META_REPLACED_BY => 'shopware-state-transition'],
            ),
            self::makeTool('shopware-state-transition'),
        ], null);
        $controller = $this->makeController($page);

        $data = json_decode((string) $controller->capabilities()->getContent(), true);

        $tools = array_column($data['tools'], null, 'name');
        static::assertTrue($tools['shopware-order-state']['deprecated']);
        static::assertSame('shopware-state-transition', $tools['shopware-order-state']['replacedBy']);
        static::assertFalse($tools['shopware-state-transition']['deprecated']);
        static::assertNull($tools['shopware-state-transition']['replacedBy']);
    }

    public function testListHandlesNullDescription(): void
    {
        $page = new Page([self::makeTool('shopware-entity-schema', null)], null);
        $controller = $this->makeController($page);

        $data = json_decode((string) $controller->list()->getContent(), true);

        static::assertNull($data[0]['description']);
    }

    private static function makeTool(string $name, ?string $description = null): Tool
    {
        return new Tool(
            name: $name,
            title: null,
            inputSchema: ['type' => 'object', 'properties' => [], 'required' => null],
            description: $description,
            annotations: null,
        );
    }

    /**
     * @param Page<Tool> $page
     * @param array<string, list<string>> $toolDependencies
     * @param array<string, array{static: list<string>, entityParam: ?string, operations: list<string>, entityRequirements: list<array{entityParam: string, operations: list<string>, dependsOnArguments: bool}>}> $toolPrivileges
     * @param Page<ResourceDefinition>|null $resourcesPage
     * @param Page<Prompt>|null $promptsPage
     */
    private function makeController(
        Page $page,
        array $toolDependencies = [],
        array $toolPrivileges = [],
        ?AppMcpPrivilegeProvider $privilegeProvider = null,
        ?Page $resourcesPage = null,
        ?Page $promptsPage = null,
    ): McpToolListController {
        $registry = static::createStub(RegistryInterface::class);
        $registry->method('getTools')->willReturn($page);
        $registry->method('getResources')->willReturn($resourcesPage ?? new Page([], null));
        $registry->method('getResourceTemplates')->willReturn(new Page([], null));
        $registry->method('getPrompts')->willReturn($promptsPage ?? new Page([], null));

        if ($privilegeProvider === null) {
            $privilegeProvider = static::createStub(AppMcpPrivilegeProvider::class);
            $privilegeProvider->method('getAppToolPrivileges')->willReturn([]);
        }

        $catalog = new McpCapabilityCatalog($registry, $privilegeProvider, $toolDependencies, $toolPrivileges);

        return new McpToolListController(Server::builder(), $catalog);
    }
}
