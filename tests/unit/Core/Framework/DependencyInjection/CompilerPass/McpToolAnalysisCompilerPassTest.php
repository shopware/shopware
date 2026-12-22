<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DependencyInjection\CompilerPass;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\McpToolAnalysisCompilerPass;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\McpToolAttributeReader;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\McpToolDiscoveryCompilerPass;
use Shopware\Core\Framework\DependencyInjection\DependencyInjectionException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolDependsOn;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequiresNoPrivilege;
use Shopware\Core\Framework\Mcp\McpToolsetRegistry;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Shopware\Core\Framework\Mcp\Tool\MediaUploadTool;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpToolAnalysisCompilerPass::class)]
class McpToolAnalysisCompilerPassTest extends TestCase
{
    public function testToolDependenciesParameterIsEmptyWhenNoToolsHaveDependencies(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestCoreTool::class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.core', $def);

        $pass = new McpToolAnalysisCompilerPass();
        $pass->process($container);

        static::assertSame([], $container->getParameter('shopware.mcp.tool_dependencies'));
    }

    public function testToolDependencyIsResolvedAndStoredInParameter(): void
    {
        $container = $this->createContainer();

        $dep = new Definition(McpAnalysisTestCoreTool::class);
        $dep->addTag('mcp.tool');
        $container->setDefinition('tool.dep', $dep);

        $primary = new Definition(McpAnalysisTestDependentTool::class);
        $primary->addTag('mcp.tool');
        $container->setDefinition('tool.primary', $primary);

        $pass = new McpToolAnalysisCompilerPass();
        $pass->process($container);

        /** @var array<string, list<string>> $deps */
        $deps = $container->getParameter('shopware.mcp.tool_dependencies');

        static::assertArrayHasKey('my-analysis-dep-tool', $deps);
        static::assertSame(['shopware-analysis-core-tool'], $deps['my-analysis-dep-tool']);
    }

    public function testUnknownToolDependencyThrows(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestDependentTool::class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.primary', $def);

        $this->expectException(DependencyInjectionException::class);
        $this->expectExceptionMessageMatches('/shopware-analysis-core-tool/');

        $pass = new McpToolAnalysisCompilerPass();
        $pass->process($container);
    }

    public function testToolPrivilegesParameterIsEmptyWhenNoToolsHavePrivileges(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestCoreTool::class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.core', $def);

        $pass = new McpToolAnalysisCompilerPass();
        $pass->process($container);

        static::assertSame([], $container->getParameter('shopware.mcp.tool_privileges'));
    }

    public function testStaticToolPrivilegeIsResolvedAndStored(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestStaticPrivilegeTool::class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.static', $def);

        $pass = new McpToolAnalysisCompilerPass();
        $pass->process($container);

        /** @var array<string, array{static: list<string>, entityParam: ?string, operations: list<string>, entityRequirements: list<array{entityParam: string, operations: list<string>, dependsOnArguments: bool}>}> $privileges */
        $privileges = $container->getParameter('shopware.mcp.tool_privileges');

        static::assertArrayHasKey('my-analysis-static-priv-tool', $privileges);
        static::assertSame(['system_config:read'], $privileges['my-analysis-static-priv-tool']['static']);
        static::assertNull($privileges['my-analysis-static-priv-tool']['entityParam']);
        static::assertSame([], $privileges['my-analysis-static-priv-tool']['operations']);
        static::assertSame([], $privileges['my-analysis-static-priv-tool']['entityRequirements']);
    }

    public function testDynamicToolPrivilegeIsResolvedAndStored(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestDynamicPrivilegeTool::class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.dynamic', $def);

        $pass = new McpToolAnalysisCompilerPass();
        $pass->process($container);

        /** @var array<string, array{static: list<string>, entityParam: ?string, operations: list<string>, entityRequirements: list<array{entityParam: string, operations: list<string>, dependsOnArguments: bool}>}> $privileges */
        $privileges = $container->getParameter('shopware.mcp.tool_privileges');

        static::assertArrayHasKey('my-analysis-dynamic-priv-tool', $privileges);
        static::assertSame([], $privileges['my-analysis-dynamic-priv-tool']['static']);
        static::assertSame('entity', $privileges['my-analysis-dynamic-priv-tool']['entityParam']);
        static::assertSame(['read', 'update'], $privileges['my-analysis-dynamic-priv-tool']['operations']);
        static::assertSame(
            [
                ['entityParam' => 'entity', 'operations' => ['read'], 'dependsOnArguments' => false],
                ['entityParam' => 'entity', 'operations' => ['update'], 'dependsOnArguments' => false],
            ],
            $privileges['my-analysis-dynamic-priv-tool']['entityRequirements'],
        );
    }

    public function testDeclarationWithSeveralOperationsAndNoArgumentsDoesNotDependOnArguments(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestSeveralOperationsTool::class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.several-operations', $def);

        $pass = new McpToolAnalysisCompilerPass();
        $pass->process($container);

        /** @var array<string, array{static: list<string>, entityParam: ?string, operations: list<string>, entityRequirements: list<array{entityParam: string, operations: list<string>, dependsOnArguments: bool}>}> $privileges */
        $privileges = $container->getParameter('shopware.mcp.tool_privileges');

        static::assertSame(['create', 'update'], $privileges['my-analysis-several-operations-tool']['operations']);
        static::assertSame(
            [['entityParam' => 'entity', 'operations' => ['create', 'update'], 'dependsOnArguments' => false]],
            $privileges['my-analysis-several-operations-tool']['entityRequirements'],
        );
    }

    public function testEntityParameterOfAToolWithoutPrivilegeIsStoredOutsideThePrivilegeMap(): void
    {
        $container = $this->createContainer();

        $schema = new Definition(McpAnalysisTestNoPrivilegeEntityTool::class);
        $schema->addTag('mcp.tool');
        $container->setDefinition('tool.no-priv-entity', $schema);

        $meta = new Definition(McpAnalysisTestNoPrivilegeTool::class);
        $meta->addTag('mcp.tool');
        $container->setDefinition('tool.no-priv', $meta);

        $pass = new McpToolAnalysisCompilerPass();
        $pass->process($container);

        static::assertSame(
            ['my-analysis-no-priv-entity-tool' => 'entity'],
            $container->getParameter('shopware.mcp.tool_entity_params_without_privilege'),
        );
        static::assertSame([], $container->getParameter('shopware.mcp.tool_privileges'));
    }

    public function testEntityParameterOfAToolThatAlwaysNeedsThePrivilegeIsNotStoredAsWithoutPrivilege(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestDynamicPrivilegeTool::class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.dynamic', $def);

        $pass = new McpToolAnalysisCompilerPass();
        $pass->process($container);

        static::assertSame([], $container->getParameter('shopware.mcp.tool_entity_params_without_privilege'));
    }

    public function testEntityParameterOfAToolWhoseEntityPrivilegeIsConditionalIsStoredOutsideThePrivilegeMapToo(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestConditionalEntityPrivilegeTool::class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.conditional', $def);

        $pass = new McpToolAnalysisCompilerPass();
        $pass->process($container);

        static::assertSame(
            ['my-analysis-conditional-entity-tool' => 'entity'],
            $container->getParameter('shopware.mcp.tool_entity_params_without_privilege'),
        );
    }

    public function testEntityParameterOfAToolWithAConditionalAndAnUnconditionalEntityPrivilegeIsNotStoredAsWithoutPrivilege(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestMixedEntityPrivilegeTool::class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.mixed', $def);

        $pass = new McpToolAnalysisCompilerPass();
        $pass->process($container);

        static::assertSame([], $container->getParameter('shopware.mcp.tool_entity_params_without_privilege'));
    }

    public function testConditionalPrivilegesAreListedAndKeptAsRules(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestConditionalPrivilegeTool::class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.conditional', $def);

        (new McpToolAnalysisCompilerPass())->process($container);

        // The map shown to operators lists every privilege the tool can need, whatever mode or records a call passes.
        static::assertSame(
            ['my-analysis-conditional-priv-tool' => ['static' => ['order:read', 'product:update'], 'entityParam' => 'entity', 'operations' => ['create', 'update'], 'entityRequirements' => [['entityParam' => 'entity', 'operations' => ['create', 'update'], 'dependsOnArguments' => true]]]],
            $container->getParameter('shopware.mcp.tool_privileges'),
        );

        // The rules keep the conditions that McpToolPrivilegeEnforcer enforces.
        static::assertSame(
            [
                'my-analysis-conditional-priv-tool' => [
                    ['privilege' => 'order:read', 'entityParam' => null, 'operations' => [], 'whenArgument' => null, 'whenArgumentEquals' => null, 'exceptDryRun' => false, 'recordsArgument' => null, 'operationsArgument' => null, 'entityKey' => null, 'modeArgument' => null],
                    ['privilege' => 'product:update', 'entityParam' => null, 'operations' => [], 'whenArgument' => 'action', 'whenArgumentEquals' => 'update', 'exceptDryRun' => true, 'recordsArgument' => null, 'operationsArgument' => null, 'entityKey' => null, 'modeArgument' => null],
                    ['privilege' => null, 'entityParam' => 'entity', 'operations' => ['create', 'update'], 'whenArgument' => null, 'whenArgumentEquals' => null, 'exceptDryRun' => false, 'recordsArgument' => 'payload', 'operationsArgument' => null, 'entityKey' => null, 'modeArgument' => 'mode'],
                ],
            ],
            $container->getParameter('shopware.mcp.tool_privilege_rules'),
        );
    }

    public function testEntityKeyIsListedAsTheEntityOfTheOperationsAndKeptAsRule(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestEntityKeyPrivilegeTool::class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.entity_key', $def);

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame(
            ['my-analysis-entity-key-priv-tool' => [
                'static' => [],
                'entityParam' => 'entity',
                'operations' => ['read', 'update'],
                'entityRequirements' => [
                    ['entityParam' => 'entity', 'operations' => ['read'], 'dependsOnArguments' => false],
                    ['entityParam' => 'entity', 'operations' => ['update'], 'dependsOnArguments' => false],
                ],
            ]],
            $container->getParameter('shopware.mcp.tool_privileges'),
        );

        static::assertSame(
            [
                'my-analysis-entity-key-priv-tool' => [
                    ['privilege' => null, 'entityParam' => null, 'operations' => ['read'], 'whenArgument' => null, 'whenArgumentEquals' => null, 'exceptDryRun' => false, 'recordsArgument' => 'transitions', 'operationsArgument' => null, 'entityKey' => 'entity', 'modeArgument' => null],
                    ['privilege' => null, 'entityParam' => null, 'operations' => ['update'], 'whenArgument' => null, 'whenArgumentEquals' => null, 'exceptDryRun' => true, 'recordsArgument' => 'transitions', 'operationsArgument' => null, 'entityKey' => 'entity', 'modeArgument' => null],
                ],
            ],
            $container->getParameter('shopware.mcp.tool_privilege_rules'),
        );
    }

    public function testTheDefaultsOfTheArgumentsTheRulesReadAreKept(): void
    {
        $container = $this->createContainer();

        foreach ([McpAnalysisTestDefaultedPrivilegeTool::class, McpAnalysisTestConditionalPrivilegeTool::class] as $class) {
            $def = new Definition($class);
            $def->addTag('mcp.tool');
            $container->setDefinition($class, $def);
        }

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame(
            [
                'my-analysis-defaulted-priv-tool' => [
                    'productId' => 'abc',
                    'action' => 'update',
                    'dryRun' => false,
                    'entity' => 'product',
                    'payload' => '{}',
                    'operations' => '[]',
                    'mode' => 'create',
                    'backed' => 'backed-value',
                    'unit' => 'Case',
                    'object' => ['object' => \ArrayObject::class],
                    'list' => ['backed-value', 'x'],
                ],
            ],
            $container->getParameter('shopware.mcp.tool_argument_defaults'),
            'the SDK calls __invoke() with these defaults, so the enforcer decides on them; a parameter no rule reads, one without a default and a null default are left out, enums and objects become values the container can dump',
        );
    }

    public function testEveryClassBasedToolIsListedByNameEvenWithoutPrivileges(): void
    {
        $container = $this->createContainer();

        foreach ([McpAnalysisTestCoreTool::class, McpAnalysisTestStaticPrivilegeTool::class, McpAnalysisTestNoAttributeTool::class] as $class) {
            $def = new Definition($class);
            $def->addTag('mcp.tool');
            $container->setDefinition($class, $def);
        }

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame(
            ['shopware-analysis-core-tool', 'my-analysis-static-priv-tool'],
            $container->getParameter('shopware.mcp.tool_names'),
            'a class without #[McpTool] is no tool',
        );
    }

    public function testAToolWithoutANameGetsTheNameTheSdkGivesIt(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestNameLessTool::class);
        $def->addTag('mcp.tool', ['method' => '__invoke']);
        $container->setDefinition('tool.name-less', $def);

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame(['McpAnalysisTestNameLessTool'], $container->getParameter('shopware.mcp.tool_names'));
        static::assertSame(
            ['McpAnalysisTestNameLessTool' => [['privilege' => 'system_config:read', 'entityParam' => null, 'operations' => [], 'whenArgument' => null, 'whenArgumentEquals' => null, 'exceptDryRun' => false, 'recordsArgument' => null, 'operationsArgument' => null, 'entityKey' => null, 'modeArgument' => null]]],
            $container->getParameter('shopware.mcp.tool_privilege_rules'),
            'the SDK names an invokable tool without a name after its class, so its privileges are enforced under that name',
        );
    }

    public function testEveryToolOnAMethodGetsThePrivilegesItsClassDeclares(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestMethodLevelTools::class);
        $def->addTag('mcp.tool', ['method' => 'listOrders']);
        $def->addTag('mcp.tool', ['method' => 'exportOrders']);
        $container->setDefinition('tool.method-level', $def);

        (new McpToolAnalysisCompilerPass())->process($container);

        $rules = [
            ['privilege' => 'order:read', 'entityParam' => null, 'operations' => [], 'whenArgument' => null, 'whenArgumentEquals' => null, 'exceptDryRun' => false, 'recordsArgument' => null, 'operationsArgument' => null, 'entityKey' => null, 'modeArgument' => null],
            ['privilege' => 'order:update', 'entityParam' => null, 'operations' => [], 'whenArgument' => 'orderId', 'whenArgumentEquals' => null, 'exceptDryRun' => false, 'recordsArgument' => null, 'operationsArgument' => null, 'entityKey' => null, 'modeArgument' => null],
        ];

        static::assertSame(['my-analysis-method-tool', 'exportOrders'], $container->getParameter('shopware.mcp.tool_names'));
        static::assertSame(
            ['my-analysis-method-tool' => $rules, 'exportOrders' => $rules],
            $container->getParameter('shopware.mcp.tool_privilege_rules'),
            'a tool without a name on a method is named after the method, like the SDK names it',
        );
        static::assertSame(
            ['my-analysis-method-tool' => ['orderId' => 'abc']],
            $container->getParameter('shopware.mcp.tool_argument_defaults'),
            'the defaults are read from the method the tool runs',
        );
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('toolsNamingAnUnknownArgument')]
    public function testAConditionNamingAnArgumentTheToolDoesNotHaveFailsTheBuild(string $class, string $toolName, string $argument): void
    {
        $container = $this->createContainer();

        $def = new Definition($class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.typo', $def);

        $this->expectExceptionObject(DependencyInjectionException::unknownMcpToolPrivilegeArgument($toolName, '__invoke', $argument));

        (new McpToolAnalysisCompilerPass())->process($container);
    }

    /**
     * @return iterable<string, array{class-string, string, string}>
     */
    public static function toolsNamingAnUnknownArgument(): iterable
    {
        yield 'entityParam' => [McpAnalysisTestEntityParamTypoTool::class, 'my-analysis-entity-param-typo-tool', 'entiy'];
        yield 'whenArgument' => [McpAnalysisTestWhenArgumentTypoTool::class, 'my-analysis-when-argument-typo-tool', 'prodcutId'];
        yield 'recordsArgument' => [McpAnalysisTestRecordsArgumentTypoTool::class, 'my-analysis-records-argument-typo-tool', 'paylaod'];
        yield 'operationsArgument' => [McpAnalysisTestOperationsArgumentTypoTool::class, 'my-analysis-operations-argument-typo-tool', 'operatoins'];
        yield 'modeArgument' => [McpAnalysisTestModeArgumentTypoTool::class, 'my-analysis-mode-argument-typo-tool', 'mdoe'];
        yield 'exceptDryRun without a dryRun argument' => [McpAnalysisTestExceptDryRunWithoutDryRunTool::class, 'my-analysis-except-dry-run-tool', 'dryRun'];
    }

    public function testAConditionNamingAnArgumentOnlyAnotherMethodHasFailsTheBuild(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestMethodLevelTools::class);
        $def->addTag('mcp.tool', ['method' => 'withoutOrderId']);
        $container->setDefinition('tool.method-level', $def);

        $this->expectExceptionObject(DependencyInjectionException::unknownMcpToolPrivilegeArgument('my-analysis-method-tool-without-order-id', 'withoutOrderId', 'orderId'));

        (new McpToolAnalysisCompilerPass())->process($container);
    }

    public function testTheEntityParamOfAnOperationsArgumentNeedsNoToolParameter(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestOperationsEntityKeyTool::class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.operations', $def);

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame(
            ['my-analysis-operations-entity-key-tool' => ['static' => [], 'entityParam' => 'entity', 'operations' => ['create', 'update', 'delete'], 'entityRequirements' => [['entityParam' => 'entity', 'operations' => ['create', 'update', 'delete'], 'dependsOnArguments' => true]]]],
            $container->getParameter('shopware.mcp.tool_privileges'),
            'with operationsArgument, entityParam names the key of the entity inside each operation, not a parameter',
        );
    }

    public function testToolPrivilegeRulesAreEmptyWithoutPrivileges(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestCoreTool::class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.core', $def);

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame([], $container->getParameter('shopware.mcp.tool_privilege_rules'));
    }

    public function testToolWithNoMcpToolAttributeIsSkippedInPrivilegeMap(): void
    {
        $container = $this->createContainer();

        $def = new Definition(McpAnalysisTestNoAttributeTool::class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.no-attr', $def);

        $pass = new McpToolAnalysisCompilerPass();
        $pass->process($container);

        static::assertSame([], $container->getParameter('shopware.mcp.tool_privileges'));
    }

    public function testToolGroupsAreResolvedAndStored(): void
    {
        $container = $this->createContainer();

        $explicit = new Definition(McpAnalysisTestExplicitGroupTool::class);
        $explicit->addTag('mcp.tool');
        $container->setDefinition('tool.explicit', $explicit);

        $derived = new Definition(McpAnalysisTestCoreTool::class);
        $derived->addTag('mcp.tool');
        $container->setDefinition('tool.derived', $derived);

        $methodLevel = new Definition(McpAnalysisTestMethodLevelGroupTool::class);
        $methodLevel->addTag('mcp.tool');
        $container->setDefinition('tool.method-level', $methodLevel);

        $pass = new McpToolAnalysisCompilerPass();
        $pass->process($container);

        static::assertSame([
            'shopware-analysis-explicit-group-tool' => 'catalogue',
            'shopware-analysis-method-level-group-tool' => 'orders',
        ], $container->getParameter('shopware.mcp.tool_groups'));
    }

    public function testToolClaimingTheReservedDiscoveryGroupFallsBackToTheCatchAllToolset(): void
    {
        $container = $this->createContainer();

        $claiming = new Definition(McpAnalysisTestClaimingDiscoveryTool::class);
        $claiming->addTag('mcp.tool');
        $container->setDefinition('tool.claiming', $claiming);

        $meta = new Definition(McpAnalysisTestDiscoveryMetaTool::class);
        $meta->addTag('mcp.tool');
        $container->setDefinition('tool.meta', $meta);

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame([
            'swag-analysis-claims-discovery' => McpToolsetRegistry::FALLBACK_GROUP,
            McpToolsetRegistry::ENABLE_TOOLSET_TOOL => McpToolsetRegistry::DISCOVERY_GROUP,
        ], $container->getParameter('shopware.mcp.tool_groups'));

        // The claimed description described the discovery group, so it must not describe the fallback toolset.
        static::assertSame([], $container->getParameter('shopware.mcp.tool_group_descriptions'));
    }

    public function testToolGroupDescriptionsAreResolvedPerGroup(): void
    {
        $container = $this->createContainer();

        foreach ([
            'tool.explicit' => McpAnalysisTestExplicitGroupTool::class,
            'tool.describing' => McpAnalysisTestDescribingGroupTool::class,
            'tool.method-level' => McpAnalysisTestMethodLevelGroupTool::class,
            'tool.blank' => McpAnalysisTestBlankDescriptionTool::class,
        ] as $serviceId => $class) {
            $container->setDefinition($serviceId, (new Definition($class))->addTag('mcp.tool'));
        }

        (new McpToolAnalysisCompilerPass())->process($container);

        // One describing tool is enough for the whole group; a blank description is no description.
        static::assertSame([
            'catalogue' => 'Browse and edit the catalogue.',
            'orders' => 'Manage orders.',
        ], $container->getParameter('shopware.mcp.tool_group_descriptions'));
        static::assertSame([], $this->groupDescriptionConflicts($container));
    }

    public function testToolsetTrimmedByAllowedToolsLosesItsAuthoredDescription(): void
    {
        $container = $this->createContainer();
        $container->setParameter(McpToolDiscoveryCompilerPass::TRIMMED_TOOL_GROUPS_PARAMETER, ['catalogue']);

        foreach ([
            'tool.describing' => McpAnalysisTestDescribingGroupTool::class,
            'tool.method-level' => McpAnalysisTestMethodLevelGroupTool::class,
        ] as $serviceId => $class) {
            $container->setDefinition($serviceId, (new Definition($class))->addTag('mcp.tool'));
        }

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame(['orders' => 'Manage orders.'], $container->getParameter('shopware.mcp.tool_group_descriptions'));
    }

    public function testStoreApiToolsStayOutOfTheAdminToolMaps(): void
    {
        $container = $this->createContainer();

        // McpToolDiscoveryCompilerPass gives every Store API tool the SDK tag "mcp.tool" as well.
        $container->setDefinition(
            'tool.store-api',
            (new Definition(McpAnalysisTestDescribingGroupTool::class))
                ->addTag('shopware.store_api_mcp.tool')
                ->addTag('mcp.tool'),
        );

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame([], $container->getParameter('shopware.mcp.tool_groups'));
        static::assertSame([], $container->getParameter('shopware.mcp.tool_group_descriptions'));
        static::assertSame(
            ['catalogue' => 'Browse and edit the catalogue.'],
            $container->getParameter('shopware.store_api_mcp.tool_group_descriptions'),
        );
    }

    public function testConflictingExtensionDescriptionsUseTheFirstToolByNameAndWarn(): void
    {
        $container = $this->createContainer();

        // Registered in reverse name order: the result must not depend on registration order.
        $container->setDefinition('tool.conflicting', (new Definition(McpAnalysisTestConflictingDescriptionTool::class))->addTag('mcp.tool'));
        $container->setDefinition('tool.describing', (new Definition(McpAnalysisTestDescribingGroupTool::class))->addTag('mcp.tool'));

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame(
            ['catalogue' => 'Browse and edit the catalogue.'],
            $container->getParameter('shopware.mcp.tool_group_descriptions'),
        );

        $conflicts = $this->groupDescriptionConflicts($container);
        static::assertCount(1, $conflicts);
        static::assertStringContainsString('"swag-analysis-z-conflicting-tool" describes the "catalogue" toolset differently than "swag-analysis-describing-tool"', $conflicts[0]);
    }

    public function testToolWithMissingClassIsSkippedAndWarns(): void
    {
        $container = $this->createContainer();

        $def = new Definition('App\\Does\\Not\\Exist\\Tool');
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.missing', $def);

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame([], $container->getParameter('shopware.mcp.tool_groups'));

        $warnings = array_values(array_filter(
            $container->getCompiler()->getLog(),
            static fn (string $message): bool => str_contains($message, 'tool.missing'),
        ));
        static::assertCount(1, $warnings);
        static::assertStringContainsString('cannot be loaded', $warnings[0]);
    }

    public function testSkipsWhenNoMcpServerBuilder(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('shopware.mcp.tool_dependencies', []);
        $container->setParameter('shopware.mcp.tool_privileges', []);

        $def = new Definition(McpAnalysisTestCoreTool::class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.core', $def);

        $pass = new McpToolAnalysisCompilerPass();
        $pass->process($container);

        static::assertSame([], $container->getParameter('shopware.mcp.tool_dependencies'));
    }

    public function testACoreDescriptionWinsOverAnExtensionDescriptionOfTheSameGroup(): void
    {
        $container = $this->createContainer();

        // The extension tool sorts before the core tool by name, so only the core rule can let core win.
        $container->setDefinition('tool.extension', (new Definition(McpAnalysisTestDescribingCoreGroupTool::class))->addTag('mcp.tool'));
        $container->setDefinition('tool.core', (new Definition(MediaUploadTool::class))->addTag('mcp.tool'));

        (new McpToolAnalysisCompilerPass())->process($container);

        $coreDescription = McpToolAttributeReader::resolveAttribute(MediaUploadTool::class, McpToolGroup::class)?->description;
        static::assertIsString($coreDescription);

        static::assertSame(['media' => $coreDescription], $container->getParameter('shopware.mcp.tool_group_descriptions'));
        static::assertSame('media', $container->getParameter('shopware.mcp.tool_groups')['acme-analysis-media-export'] ?? null, 'the extension tool still joins the core group');

        $ignored = array_values(array_filter(
            $container->getCompiler()->getLog(),
            static fn (string $message): bool => str_contains($message, 'extensions cannot change a core toolset description'),
        ));
        static::assertCount(1, $ignored);
        static::assertStringContainsString('"acme-analysis-media-export" describes the core "media" toolset', $ignored[0]);
    }

    public function testACommercialToolCannotChangeACoreGroupDescription(): void
    {
        // Commercial is a separately versioned plugin; a Shopware\Commercial class name must not count as core.
        $commercialClass = 'Shopware\\Commercial\\Mcp\\Tool\\AnalysisMediaExportTool';
        if (!class_exists($commercialClass)) {
            class_alias(McpAnalysisTestDescribingCoreGroupTool::class, $commercialClass);
        }

        $container = $this->createContainer();
        $container->setDefinition('tool.commercial', (new Definition($commercialClass))->addTag('mcp.tool'));
        $container->setDefinition('tool.core', (new Definition(MediaUploadTool::class))->addTag('mcp.tool'));

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame(
            ['media' => McpToolAttributeReader::resolveAttribute(MediaUploadTool::class, McpToolGroup::class)?->description],
            $container->getParameter('shopware.mcp.tool_group_descriptions'),
        );

        $ignored = array_values(array_filter(
            $container->getCompiler()->getLog(),
            static fn (string $message): bool => str_contains($message, 'extensions cannot change a core toolset description'),
        ));
        static::assertCount(1, $ignored);
    }

    public function testDescriptionsOfReservedToolsetsAreIgnored(): void
    {
        $container = $this->createContainer();
        $container->setDefinition('tool.other', (new Definition(McpAnalysisTestDescribingFallbackGroupTool::class))->addTag('mcp.tool'));
        $container->setDefinition('tool.all', (new Definition(McpAnalysisTestDescribingAllGroupTool::class))->addTag('mcp.tool'));

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame([], $container->getParameter('shopware.mcp.tool_group_descriptions'));
        static::assertSame(
            ['swag-analysis-describing-other-tool' => McpToolsetRegistry::FALLBACK_GROUP, 'swag-analysis-describing-all-tool' => McpToolsetRegistry::ALL_TOOLSETS],
            $container->getParameter('shopware.mcp.tool_groups'),
            'the tools keep their group',
        );

        $ignored = array_values(array_filter(
            $container->getCompiler()->getLog(),
            static fn (string $message): bool => str_contains($message, 'reserved'),
        ));
        static::assertCount(2, $ignored);
    }

    /**
     * @param class-string $class
     * @param list<string> $expected
     */
    #[DataProvider('subclassPrivilegeProvider')]
    public function testASubclassGetsThePrivilegesOfItsNearestDeclaringAncestor(string $class, array $expected): void
    {
        $container = $this->createContainer();

        $def = new Definition($class);
        $def->addTag('mcp.tool');
        $container->setDefinition('tool.subclass', $def);

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame(['my-analysis-static-priv-tool'], $container->getParameter('shopware.mcp.tool_names'), 'the subclass is the tool of its parent');

        /** @var array<string, list<array{privilege: ?string}>> $rules */
        $rules = $container->getParameter('shopware.mcp.tool_privilege_rules');
        static::assertSame(
            $expected,
            array_map(static fn (array $rule): ?string => $rule['privilege'], $rules['my-analysis-static-priv-tool'] ?? []),
        );
    }

    /**
     * @return iterable<string, array{class-string, list<string>}>
     */
    public static function subclassPrivilegeProvider(): iterable
    {
        yield 'inherits the privileges of its parent' => [McpAnalysisTestInheritingPrivilegeTool::class, ['system_config:read']];
        yield 'inherits them over several levels' => [McpAnalysisTestInheritingPrivilegeGrandchildTool::class, ['system_config:read']];
        yield 'its own privileges replace the inherited ones' => [McpAnalysisTestReplacingPrivilegeTool::class, ['system_config:update']];
        yield 'the opt-out drops the inherited privileges' => [McpAnalysisTestNoPrivilegeSubclassTool::class, []];
        yield 'the opt-out of an ancestor drops the privileges above it' => [McpAnalysisTestBelowNoPrivilegeSubclassTool::class, []];
    }

    public function testASubclassInheritsTheDependenciesOfItsParent(): void
    {
        $container = $this->createContainer();

        foreach ([McpAnalysisTestCoreTool::class, McpAnalysisTestInheritingDependencyTool::class] as $class) {
            $def = new Definition($class);
            $def->addTag('mcp.tool');
            $container->setDefinition($class, $def);
        }

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame(
            ['my-analysis-dep-tool' => ['shopware-analysis-core-tool']],
            $container->getParameter('shopware.mcp.tool_dependencies'),
        );
    }

    public function testTheDependenciesOfASubclassReplaceTheInheritedOnes(): void
    {
        $container = $this->createContainer();

        foreach ([McpAnalysisTestStaticPrivilegeTool::class, McpAnalysisTestReplacingDependencyTool::class] as $class) {
            $def = new Definition($class);
            $def->addTag('mcp.tool');
            $container->setDefinition($class, $def);
        }

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame(
            ['my-analysis-dep-tool' => ['my-analysis-static-priv-tool']],
            $container->getParameter('shopware.mcp.tool_dependencies'),
            'shopware-analysis-core-tool is not registered, so an inherited dependency on it would fail the build',
        );
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('subclassEntityParamProvider')]
    public function testASubclassInheritsTheEntityParameterThatNeedsNoPrivilege(string $class, string $toolName): void
    {
        $container = $this->createContainer();
        $container->setDefinition('tool.subclass', (new Definition($class))->addTag('mcp.tool'));

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame(
            [$toolName => 'entity'],
            $container->getParameter('shopware.mcp.tool_entity_params_without_privilege'),
        );
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function subclassEntityParamProvider(): iterable
    {
        yield 'from an inherited opt-out' => [McpAnalysisTestInheritingNoPrivilegeEntityTool::class, 'my-analysis-no-priv-entity-tool'];
        yield 'from an inherited conditional privilege' => [McpAnalysisTestInheritingConditionalEntityTool::class, 'my-analysis-conditional-entity-tool'];
    }

    public function testASubclassWithItsOwnToolAttributeKeepsItsDependenciesUnderTheNameItRunsBy(): void
    {
        $container = $this->createContainer();

        foreach ([McpAnalysisTestCoreTool::class, McpAnalysisTestRenamedDependentTool::class] as $class) {
            $container->setDefinition($class, (new Definition($class))->addTag('mcp.tool'));
        }

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame(
            ['my-analysis-dep-tool' => ['shopware-analysis-core-tool']],
            $container->getParameter('shopware.mcp.tool_dependencies'),
            'the inherited __invoke() carries the #[McpTool] of the parent, so the SDK runs the subclass under the name of the parent',
        );
    }

    public function testAnInheritedRuleReadingAParameterTheOverridingMethodLacksNamesTheAncestor(): void
    {
        $container = $this->createContainer();
        $container->setDefinition('tool.renamed', (new Definition(McpAnalysisTestRenamedEntityParameterTool::class))->addTag('mcp.tool'));

        $this->expectExceptionObject(DependencyInjectionException::unknownInheritedMcpToolPrivilegeArgument(
            'my-analysis-renamed-entity-tool',
            '__invoke',
            'entity',
            McpAnalysisTestConditionalEntityPrivilegeTool::class,
        ));

        (new McpToolAnalysisCompilerPass())->process($container);
    }

    public function testAStoreApiToolDoesNotInheritAdminPrivileges(): void
    {
        $container = $this->createContainer();
        $container->setDefinition('tool.store-api', (new Definition(McpAnalysisTestInheritingPrivilegeTool::class))->addTag('shopware.store_api_mcp.tool'));

        (new McpToolAnalysisCompilerPass())->process($container);

        static::assertSame(['my-analysis-static-priv-tool'], $container->getParameter('shopware.store_api_mcp.tool_names'));
        static::assertSame([], $container->getParameter('shopware.store_api_mcp.tool_privileges'));
        static::assertSame([], $container->getParameter('shopware.store_api_mcp.tool_privilege_rules'));
    }

    private function createContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register('mcp.server.admin.builder');
        $container->setParameter('shopware.mcp.tool_dependencies', []);
        $container->setParameter('shopware.mcp.tool_privileges', []);
        $container->setParameter('shopware.mcp.tool_groups', []);

        return $container;
    }

    /**
     * @return list<string>
     */
    private function groupDescriptionConflicts(ContainerBuilder $container): array
    {
        return array_values(array_filter(
            $container->getCompiler()->getLog(),
            static fn (string $message): bool => str_contains($message, 'toolset differently'),
        ));
    }
}

/**
 * @internal
 */
#[McpTool(name: 'shopware-analysis-core-tool', description: 'analysis test core tool')]
class McpAnalysisTestCoreTool extends McpToolResponse
{
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-dep-tool', description: 'tool that depends on shopware-analysis-core-tool')]
#[McpToolDependsOn('shopware-analysis-core-tool')]
class McpAnalysisTestDependentTool extends McpToolResponse
{
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-static-priv-tool', description: 'tool with a static privilege', annotations: new ToolAnnotations(readOnlyHint: true))]
#[McpToolRequires('system_config:read')]
class McpAnalysisTestStaticPrivilegeTool extends McpToolResponse
{
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-dynamic-priv-tool', description: 'tool with dynamic privileges per entity')]
#[McpToolRequires(entityParam: 'entity', operations: ['read'])]
#[McpToolRequires(entityParam: 'entity', operations: ['update'])]
class McpAnalysisTestDynamicPrivilegeTool extends McpToolResponse
{
    public function __invoke(string $entity): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-entity-key-priv-tool', description: 'tool whose records name their entity')]
#[McpToolRequires(operations: ['read'], recordsArgument: 'transitions', entityKey: 'entity')]
#[McpToolRequires(operations: ['update'], recordsArgument: 'transitions', entityKey: 'entity', exceptDryRun: true)]
class McpAnalysisTestEntityKeyPrivilegeTool extends McpToolResponse
{
    public function __invoke(string $transitions, bool $dryRun = true): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
enum McpAnalysisTestBackedEnum: string
{
    case Case = 'backed-value';
}

/**
 * @internal
 */
enum McpAnalysisTestUnitEnum
{
    case Case;
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-defaulted-priv-tool', description: 'tool whose conditions read arguments with defaults')]
#[McpToolRequires('media:create', whenArgument: 'productId')]
#[McpToolRequires('theme:update', whenArgument: 'action', whenArgumentEquals: 'update', exceptDryRun: true)]
#[McpToolRequires(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload', modeArgument: 'mode')]
#[McpToolRequires(entityParam: 'entity', operations: ['create', 'update', 'delete'], operationsArgument: 'operations')]
#[McpToolRequires('order:read', whenArgument: 'required')]
#[McpToolRequires('order:read', whenArgument: 'nullable')]
#[McpToolRequires('order:read', whenArgument: 'backed')]
#[McpToolRequires('order:read', whenArgument: 'unit')]
#[McpToolRequires('order:read', whenArgument: 'object')]
#[McpToolRequires('order:read', whenArgument: 'list')]
class McpAnalysisTestDefaultedPrivilegeTool extends McpToolResponse
{
    /**
     * @param \ArrayObject<int, mixed> $object
     * @param list<McpAnalysisTestBackedEnum|string> $list
     */
    public function __invoke(
        string $required,
        string $productId = 'abc',
        string $action = 'update',
        bool $dryRun = false,
        string $entity = 'product',
        string $payload = '{}',
        string $operations = '[]',
        string $mode = 'create',
        ?string $nullable = null,
        string $unread = 'not read by any rule',
        McpAnalysisTestBackedEnum $backed = McpAnalysisTestBackedEnum::Case,
        McpAnalysisTestUnitEnum $unit = McpAnalysisTestUnitEnum::Case,
        \ArrayObject $object = new \ArrayObject(),
        array $list = [McpAnalysisTestBackedEnum::Case, 'x'],
    ): McpToolResult {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-conditional-priv-tool', description: 'tool with conditional privileges')]
#[McpToolRequires('order:read')]
#[McpToolRequires('product:update', whenArgument: 'action', whenArgumentEquals: 'update', exceptDryRun: true)]
#[McpToolRequires(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload', modeArgument: 'mode')]
class McpAnalysisTestConditionalPrivilegeTool extends McpToolResponse
{
    public function __invoke(string $action, bool $dryRun, string $entity, string $payload, ?string $mode = null): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(description: 'tool without a name', annotations: new ToolAnnotations(readOnlyHint: true))]
#[McpToolRequires('system_config:read')]
class McpAnalysisTestNameLessTool extends McpToolResponse
{
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-several-operations-tool', description: 'tool that creates or updates an entity')]
#[McpToolRequires(entityParam: 'entity', operations: ['create', 'update'])]
class McpAnalysisTestSeveralOperationsTool extends McpToolResponse
{
    public function __invoke(string $entity): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpToolRequires('order:read')]
#[McpToolRequires('order:update', whenArgument: 'orderId')]
class McpAnalysisTestMethodLevelTools extends McpToolResponse
{
    #[McpTool(name: 'my-analysis-method-tool', description: 'tool on a method')]
    public function listOrders(string $orderId = 'abc'): McpToolResult
    {
        return McpToolResult::success([]);
    }

    #[McpTool(description: 'tool without a name on a method')]
    public function exportOrders(?string $orderId = null): McpToolResult
    {
        return McpToolResult::success([]);
    }

    #[McpTool(name: 'my-analysis-method-tool-without-order-id', description: 'tool on a method without the argument a rule reads')]
    public function withoutOrderId(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-entity-param-typo-tool', description: 'tool whose entity parameter is unknown', annotations: new ToolAnnotations(readOnlyHint: true))]
#[McpToolRequires(entityParam: 'entiy', operations: ['read'])]
class McpAnalysisTestEntityParamTypoTool extends McpToolResponse
{
    public function __invoke(string $entity): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-operations-entity-key-tool', description: 'tool whose entity is a key inside each operation')]
#[McpToolRequires(entityParam: 'entity', operations: ['create', 'update', 'delete'], operationsArgument: 'operations')]
class McpAnalysisTestOperationsEntityKeyTool extends McpToolResponse
{
    public function __invoke(string $operations): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-when-argument-typo-tool', description: 'tool whose condition names an unknown argument')]
#[McpToolRequires('product:update', whenArgument: 'prodcutId')]
class McpAnalysisTestWhenArgumentTypoTool extends McpToolResponse
{
    public function __invoke(?string $productId = null): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-records-argument-typo-tool', description: 'tool whose records argument is unknown')]
#[McpToolRequires(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'paylaod')]
class McpAnalysisTestRecordsArgumentTypoTool extends McpToolResponse
{
    public function __invoke(string $entity, string $payload): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-operations-argument-typo-tool', description: 'tool whose operations argument is unknown')]
#[McpToolRequires(entityParam: 'entity', operations: ['create', 'update', 'delete'], operationsArgument: 'operatoins')]
class McpAnalysisTestOperationsArgumentTypoTool extends McpToolResponse
{
    public function __invoke(string $operations): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-mode-argument-typo-tool', description: 'tool whose mode argument is unknown')]
#[McpToolRequires(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload', modeArgument: 'mdoe')]
class McpAnalysisTestModeArgumentTypoTool extends McpToolResponse
{
    public function __invoke(string $entity, string $payload, string $mode = 'upsert'): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-except-dry-run-tool', description: 'tool that skips a privilege on a dry run it does not have')]
#[McpToolRequires('order:update', exceptDryRun: true)]
class McpAnalysisTestExceptDryRunWithoutDryRunTool extends McpToolResponse
{
    public function __invoke(string $orderId): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'swag-analysis-claims-discovery', description: 'extension tool claiming the reserved group')]
#[McpToolGroup(McpToolsetRegistry::DISCOVERY_GROUP, description: 'Always there.')]
class McpAnalysisTestClaimingDiscoveryTool extends McpToolResponse
{
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: McpToolsetRegistry::ENABLE_TOOLSET_TOOL, description: 'the core enable meta-tool')]
#[McpToolGroup(McpToolsetRegistry::DISCOVERY_GROUP)]
class McpAnalysisTestDiscoveryMetaTool extends McpToolResponse
{
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'shopware-analysis-explicit-group-tool', description: 'tool with explicit group')]
#[McpToolGroup('catalogue')]
class McpAnalysisTestExplicitGroupTool extends McpToolResponse
{
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
class McpAnalysisTestMethodLevelGroupTool extends McpToolResponse
{
    #[McpTool(name: 'shopware-analysis-method-level-group-tool', description: 'method-level group tool')]
    #[McpToolGroup('orders', description: 'Manage orders.')]
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 *
 * Intentionally has no #[McpTool] attribute — exercises the toolInfo === null continue path.
 */
class McpAnalysisTestNoAttributeTool extends McpToolResponse
{
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'swag-analysis-describing-tool', description: 'tool that describes its group')]
#[McpToolGroup('catalogue', description: '  Browse and edit the catalogue. ')]
class McpAnalysisTestDescribingGroupTool extends McpToolResponse
{
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'swag-analysis-z-conflicting-tool', description: 'tool that describes its group differently')]
#[McpToolGroup('catalogue', description: 'Something else.')]
class McpAnalysisTestConflictingDescriptionTool extends McpToolResponse
{
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'swag-analysis-blank-description-tool', description: 'tool with a blank group description')]
#[McpToolGroup('blank', description: '   ')]
class McpAnalysisTestBlankDescriptionTool extends McpToolResponse
{
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'acme-analysis-media-export', description: 'extension tool in a core group')]
#[McpToolGroup('media', description: 'Export media, and everything else.')]
class McpAnalysisTestDescribingCoreGroupTool extends McpToolResponse
{
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'swag-analysis-describing-other-tool', description: 'tool that describes the fallback toolset')]
#[McpToolGroup(McpToolsetRegistry::FALLBACK_GROUP, description: 'Everything from Swag.')]
class McpAnalysisTestDescribingFallbackGroupTool extends McpToolResponse
{
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'swag-analysis-describing-all-tool', description: 'tool that describes the all selector')]
#[McpToolGroup(McpToolsetRegistry::ALL_TOOLSETS, description: 'All of it.')]
class McpAnalysisTestDescribingAllGroupTool extends McpToolResponse
{
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-no-priv-entity-tool', description: 'tool without privilege that takes an entity')]
#[McpToolRequiresNoPrivilege(reason: 'Reads entity definitions only.', entityParam: 'entity')]
class McpAnalysisTestNoPrivilegeEntityTool extends McpToolResponse
{
    public function __invoke(string $entity): McpToolResult
    {
        return McpToolResult::success([$entity]);
    }
}

/**
 * @internal
 */
class McpAnalysisTestInheritingPrivilegeTool extends McpAnalysisTestStaticPrivilegeTool
{
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-no-priv-tool', description: 'tool without privilege')]
#[McpToolRequiresNoPrivilege(reason: 'Reads no shop data.')]
class McpAnalysisTestNoPrivilegeTool extends McpToolResponse
{
    public function __invoke(): McpToolResult
    {
        return McpToolResult::success([]);
    }
}

/**
 * @internal
 */
class McpAnalysisTestInheritingPrivilegeGrandchildTool extends McpAnalysisTestInheritingPrivilegeTool
{
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-conditional-entity-tool', description: 'tool that needs the entity privilege only for an argument', annotations: new ToolAnnotations(readOnlyHint: true))]
#[McpToolRequires(entityParam: 'entity', operations: ['read'], whenArgument: 'includeStored')]
class McpAnalysisTestConditionalEntityPrivilegeTool extends McpToolResponse
{
    public function __invoke(string $entity, bool $includeStored = false): McpToolResult
    {
        return McpToolResult::success([$entity, $includeStored]);
    }
}

/**
 * @internal
 */
#[McpToolRequires('system_config:update')]
class McpAnalysisTestReplacingPrivilegeTool extends McpAnalysisTestStaticPrivilegeTool
{
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-mixed-entity-tool', description: 'tool that needs one entity privilege only for an argument and another one always')]
#[McpToolRequires(entityParam: 'entity', operations: ['read'], whenArgument: 'includeStored')]
#[McpToolRequires(entityParam: 'entity', operations: ['update'])]
class McpAnalysisTestMixedEntityPrivilegeTool extends McpToolResponse
{
    public function __invoke(string $entity, bool $includeStored = false): McpToolResult
    {
        return McpToolResult::success([$entity, $includeStored]);
    }
}

/**
 * @internal
 */
#[McpToolRequiresNoPrivilege(reason: 'test opt-out')]
class McpAnalysisTestNoPrivilegeSubclassTool extends McpAnalysisTestStaticPrivilegeTool
{
}

/**
 * @internal
 */
class McpAnalysisTestBelowNoPrivilegeSubclassTool extends McpAnalysisTestNoPrivilegeSubclassTool
{
}

/**
 * @internal
 */
class McpAnalysisTestInheritingDependencyTool extends McpAnalysisTestDependentTool
{
}

/**
 * @internal
 */
#[McpToolDependsOn('my-analysis-static-priv-tool')]
class McpAnalysisTestReplacingDependencyTool extends McpAnalysisTestDependentTool
{
}

/**
 * @internal
 */
class McpAnalysisTestInheritingNoPrivilegeEntityTool extends McpAnalysisTestNoPrivilegeEntityTool
{
}

/**
 * @internal
 */
class McpAnalysisTestInheritingConditionalEntityTool extends McpAnalysisTestConditionalEntityPrivilegeTool
{
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-renamed-dep-tool', description: 'subclass with its own name that inherits __invoke()')]
class McpAnalysisTestRenamedDependentTool extends McpAnalysisTestDependentTool
{
}

/**
 * @internal
 */
#[McpTool(name: 'my-analysis-renamed-entity-tool', description: 'subclass that renames the entity parameter')]
class McpAnalysisTestRenamedEntityParameterTool extends McpAnalysisTestConditionalEntityPrivilegeTool
{
    public function __invoke(string $entityName = '', bool $includeStored = false): McpToolResult
    {
        return McpToolResult::success([$entityName, $includeStored]);
    }
}
