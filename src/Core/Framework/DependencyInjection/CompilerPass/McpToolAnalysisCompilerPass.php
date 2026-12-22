<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DependencyInjection\CompilerPass;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Discovery\ElementMetadataResolver;
use Shopware\Core\Framework\DependencyInjection\DependencyInjectionException;
use Shopware\Core\Framework\Deprecation\BCChange\BecomesInternal;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolDependsOn;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequiresNoPrivilege;
use Shopware\Core\Framework\Mcp\McpToolsetRegistry;
use Shopware\Core\Framework\Mcp\Privilege\McpToolPrivilegeEnforcer;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * @experimental stableVersion:v6.8.0
 *
 * Second MCP compiler pass: builds the tool dependency graph and privilege map from
 * #[McpToolDependsOn] and #[McpToolRequires] attributes, and the entity parameters of
 * #[McpToolRequiresNoPrivilege], storing them as container parameters for runtime use.
 *
 * Must run after McpToolDiscoveryCompilerPass.
 */
#[Package('framework')]
#[BecomesInternal(version: 'v6.8.0')]
class McpToolAnalysisCompilerPass implements CompilerPassInterface
{
    /**
     * Tools in these namespaces own the description of their toolset (see resolveGroupDescriptions()).
     */
    private const CORE_NAMESPACES = [
        'Shopware\\Core\\',
        'Shopware\\Storefront\\',
        'Shopware\\Administration\\',
        'Shopware\\Elasticsearch\\',
    ];

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('mcp.server.admin.builder')) {
            return;
        }

        // Build one param set per MCP scope so both endpoints get identical group/dependency/
        // privilege analysis. Admin tools carry the 'mcp.tool' tag; Store API tools carry
        // 'shopware.store_api_mcp.tool'. Each scope writes under its own param prefix.
        foreach ([['mcp.tool', 'shopware.mcp.'], ['shopware.store_api_mcp.tool', 'shopware.store_api_mcp.']] as [$tag, $paramPrefix]) {
            $this->buildAndValidateToolDependencies($container, $tag, $paramPrefix);
            $this->buildToolPrivilegeMap($container, $tag, $paramPrefix);
            $this->buildEntityParamsWithoutPrivilegeMap($container, $tag, $paramPrefix);
            $this->buildToolGroupMap($container, $tag, $paramPrefix);
        }
    }

    /**
     * The tool services of one scope. McpToolDiscoveryCompilerPass also gives every Store API tool the
     * SDK tag 'mcp.tool' so the bundle collects it for its own server, so the Admin scope leaves the
     * Store API tools out. Otherwise their groups, descriptions and privileges would leak into the
     * Admin API maps.
     *
     * @return list<string>
     */
    private function toolServiceIds(ContainerBuilder $container, string $tag): array
    {
        $serviceIds = array_keys($container->findTaggedServiceIds($tag));

        if ($tag !== 'mcp.tool') {
            return $serviceIds;
        }

        $storeApiTools = $container->findTaggedServiceIds('shopware.store_api_mcp.tool');

        return array_values(array_filter(
            $serviceIds,
            static fn (string $serviceId): bool => !isset($storeApiTools[$serviceId]),
        ));
    }

    /**
     * Reads #[McpToolDependsOn] attributes from every registered tool, validates that each
     * declared dependency name is itself a registered tool, then stores the resolved map as a
     * container parameter so the runtime provider can expand allowlists without reflection.
     *
     * @throws DependencyInjectionException when a dependency name does not match any registered tool
     */
    private function buildAndValidateToolDependencies(ContainerBuilder $container, string $tag, string $paramPrefix): void
    {
        /** @var array<string, class-string> $toolNames  tool-name => class */
        $toolNames = [];

        foreach ($this->toolServiceIds($container, $tag) as $serviceId) {
            $definition = $container->getDefinition($serviceId);
            $class = $definition->getClass() ?? $serviceId;
            if (!class_exists($class)) {
                continue;
            }

            $toolInfo = McpToolAttributeReader::resolveInfo($class, McpTool::class, ['name', 'description']);

            if ($toolInfo !== null && $toolInfo['name'] !== null) {
                $toolNames[$toolInfo['name']] = $class;
            }
        }

        /** @var array<string, list<string>> $dependencyMap  tool-name => [dep-name, ...] */
        $dependencyMap = [];

        foreach ($toolNames as $toolName => $class) {
            $dependencies = [];

            foreach ((new \ReflectionClass($class))->getAttributes(McpToolDependsOn::class) as $attr) {
                /** @var McpToolDependsOn $instance */
                $instance = $attr->newInstance();

                if (!isset($toolNames[$instance->toolName])) {
                    throw DependencyInjectionException::unknownMcpToolDependency($toolName, $instance->toolName);
                }

                $dependencies[] = $instance->toolName;
            }

            if ($dependencies !== []) {
                $dependencyMap[$toolName] = $dependencies;
            }
        }

        $container->setParameter($paramPrefix . 'tool_dependencies', $dependencyMap);
    }

    /**
     * Reads #[McpToolRequires] attributes from every registered tool and stores them as container parameters. A class
     * declares the privileges of every tool it provides, see toolsOf().
     *
     * `tool_privileges` lists every privilege a tool can need, conditional ones included, for the API
     * endpoint, the CLI command and the Admin UI. `tool_privilege_rules` keeps each attribute with its
     * conditions, and McpToolPrivilegeEnforcer enforces it before the tool runs. `tool_names` lists every class-based
     * tool, so the enforcer tells them from app tools, which have no class and are read from the app storage.
     * `tool_argument_defaults` keeps the PHP defaults of the parameters of the tool method the rules read, see
     * argumentDefaults().
     *
     * `static`, `entityParam` and `operations` merge all declarations of a tool into one flat list.
     * `entityRequirements` keeps one entry per entity declaration in declaration order:
     * a call needs every entry ("all of"), and an entry with `dependsOnArguments` needs the operations its call performs.
     */
    private function buildToolPrivilegeMap(ContainerBuilder $container, string $tag, string $paramPrefix): void
    {
        /** @var array<string, array{static: list<string>, entityParam: ?string, operations: list<string>, entityRequirements: list<array{entityParam: string, operations: list<string>, dependsOnArguments: bool}>}> $privilegeMap */
        $privilegeMap = [];

        /** @var array<string, list<array{privilege: ?string, entityParam: ?string, operations: list<string>, whenArgument: ?string, whenArgumentEquals: ?string, exceptDryRun: bool, recordsArgument: ?string, operationsArgument: ?string, entityKey: ?string, modeArgument: ?string}>> $ruleMap */
        $ruleMap = [];

        /** @var list<string> $toolNames */
        $toolNames = [];

        /** @var array<string, array<string, mixed>> $defaultMap tool-name => argument => default */
        $defaultMap = [];

        foreach ($this->toolServiceIds($container, $tag) as $serviceId) {
            $definition = $container->getDefinition($serviceId);
            $class = $definition->getClass() ?? $serviceId;
            if (!class_exists($class)) {
                continue;
            }

            /** @var list<McpToolRequires> $instances */
            $instances = array_map(
                static fn (\ReflectionAttribute $attr): McpToolRequires => $attr->newInstance(),
                (new \ReflectionClass($class))->getAttributes(McpToolRequires::class),
            );

            foreach ($this->toolsOf($definition, $class) as $toolName => $method) {
                $toolNames[] = $toolName;

                if ($instances === []) {
                    continue;
                }

                $this->assertArgumentsExist($toolName, $method, $instances);

                $static = [];
                $entityParam = null;
                $operations = [];
                $entityRequirements = [];
                $rules = [];

                foreach ($instances as $instance) {
                    $rules[] = [
                        'privilege' => $instance->privilege,
                        'entityParam' => $instance->entityParam,
                        'operations' => $instance->operations,
                        'whenArgument' => $instance->whenArgument,
                        'whenArgumentEquals' => $instance->whenArgumentEquals,
                        'exceptDryRun' => $instance->exceptDryRun,
                        'recordsArgument' => $instance->recordsArgument,
                        'operationsArgument' => $instance->operationsArgument,
                        'entityKey' => $instance->entityKey,
                        'modeArgument' => $instance->modeArgument,
                    ];

                    if ($instance->privilege !== null) {
                        $static[] = $instance->privilege;
                    } elseif ($instance->entityParam !== null || $instance->entityKey !== null) {
                        // Shown to operators as "<entity>:<operation>", whether one argument or each record names the entity.
                        $entityParam = $instance->entityParam ?? $instance->entityKey;
                        $operations = array_merge($operations, $instance->operations);
                        $entityRequirements[] = [
                            'entityParam' => $entityParam,
                            'operations' => array_values(array_unique($instance->operations)),
                            // The operations a call needs follow its arguments for such a declaration
                            // (recordsArgument, modeArgument, operationsArgument). Without these arguments
                            // a call needs every listed operation.
                            'dependsOnArguments' => \count(array_unique($instance->operations)) > 1
                                && ($instance->operationsArgument !== null || $instance->recordsArgument !== null || $instance->modeArgument !== null),
                        ];
                    }
                }

                if ($static === [] && $entityParam === null) {
                    continue;
                }

                $privilegeMap[$toolName] = [
                    'static' => $static,
                    'entityParam' => $entityParam,
                    'operations' => array_values(array_unique($operations)),
                    'entityRequirements' => $entityRequirements,
                ];
                $ruleMap[$toolName] = $rules;

                $defaults = $this->argumentDefaults($method, $instances);
                if ($defaults !== []) {
                    $defaultMap[$toolName] = $defaults;
                }
            }
        }

        $container->setParameter($paramPrefix . 'tool_privileges', $privilegeMap);
        $container->setParameter($paramPrefix . 'tool_privilege_rules', $ruleMap);
        $container->setParameter($paramPrefix . 'tool_names', $toolNames);
        $container->setParameter($paramPrefix . 'tool_argument_defaults', $defaultMap);
    }

    /**
     * The tools a service provides, by the name the MCP SDK gives them, with the method each one runs.
     *
     * Mirrors the bundle's McpPass, which registers one tool per `mcp.tool` tag: the tag names the method, `__invoke`
     * when it names none, and the method carries #[McpTool], or the class does for `__invoke`. A tool without a name
     * is named after its class when it is invokable and after its method otherwise, see ElementMetadataResolver.
     * A tool must be found under the name the SDK calls it by, or McpToolPrivilegeEnforcer takes it for an app tool
     * and enforces none of the privileges its class declares.
     *
     * @param class-string $class
     *
     * @return array<string, \ReflectionMethod> tool-name => method
     */
    private function toolsOf(Definition $definition, string $class): array
    {
        $tags = $definition->getTag('mcp.tool');
        if ($tags === []) {
            // A Store API tool in a container where McpToolDiscoveryCompilerPass has not added the SDK tag yet.
            $tags = [[]];
        }

        $tools = [];
        foreach ($tags as $tagAttributes) {
            $methodName = $tagAttributes['method'] ?? '__invoke';
            if (!\is_string($methodName) || !method_exists($class, $methodName)) {
                continue;
            }

            $method = new \ReflectionMethod($class, $methodName);
            $attributes = $method->getAttributes(McpTool::class, \ReflectionAttribute::IS_INSTANCEOF);
            if ($attributes === [] && $methodName === '__invoke') {
                $attributes = $method->getDeclaringClass()->getAttributes(McpTool::class, \ReflectionAttribute::IS_INSTANCEOF);
            }

            if ($attributes === []) {
                continue;
            }

            $tools[ElementMetadataResolver::resolveName($method, $attributes[0]->newInstance()->name)] = $method;
        }

        return $tools;
    }

    /**
     * A condition that names an argument the tool does not have would never apply, and the privilege would silently
     * not be enforced for `whenArgument`, `recordsArgument` or `operationsArgument`, so the container build fails
     * instead. A misspelled `modeArgument` would silently fall back to the record lookup, so it fails the build too.
     * `exceptDryRun` reads the `dryRun` argument.
     *
     * A misspelled `entityParam` would name no entity, so no privilege of the rule would be enforced; it fails the
     * build as well. With `operationsArgument` it names a key inside each operation instead of a parameter, so it is
     * not checked there.
     *
     * @param list<McpToolRequires> $instances
     */
    private function assertArgumentsExist(string $toolName, \ReflectionMethod $method, array $instances): void
    {
        $parameters = [];
        foreach ($method->getParameters() as $parameter) {
            $parameters[$parameter->getName()] = true;
        }

        foreach ($instances as $instance) {
            $arguments = [
                $instance->whenArgument,
                $instance->operationsArgument === null ? $instance->entityParam : null,
                $instance->recordsArgument,
                $instance->operationsArgument,
                $instance->modeArgument,
                $instance->exceptDryRun ? McpToolPrivilegeEnforcer::DRY_RUN_ARGUMENT : null,
            ];

            foreach ($arguments as $argument) {
                if ($argument !== null && !isset($parameters[$argument])) {
                    throw DependencyInjectionException::unknownMcpToolPrivilegeArgument($toolName, $method->getName(), $argument);
                }
            }
        }
    }

    /**
     * The MCP SDK calls the tool method with the PHP default of every parameter the call leaves out or sets to null.
     * McpToolPrivilegeEnforcer must decide on the same values, or a tool with, for example, `bool $dryRun = false`
     * would write while the enforcer assumed a dry run. So this keeps the default of every parameter a rule reads.
     *
     * A parameter without a default, or with `null`, is left out: the call then carries no value, as before. A default
     * becomes a value the container can dump, in the form a client would send it, see normalizeDefault().
     *
     * @param list<McpToolRequires> $instances
     *
     * @return array<string, mixed> argument => default
     */
    private function argumentDefaults(\ReflectionMethod $method, array $instances): array
    {
        $arguments = [];
        foreach ($instances as $instance) {
            $arguments[] = $instance->whenArgument;
            $arguments[] = $instance->exceptDryRun ? McpToolPrivilegeEnforcer::DRY_RUN_ARGUMENT : null;
            $arguments[] = $instance->entityParam;
            $arguments[] = $instance->recordsArgument;
            $arguments[] = $instance->operationsArgument;
            $arguments[] = $instance->modeArgument;
        }
        $arguments = array_flip(array_filter($arguments, static fn (?string $argument): bool => $argument !== null));

        $defaults = [];
        foreach ($method->getParameters() as $parameter) {
            if (!isset($arguments[$parameter->getName()]) || !$parameter->isDefaultValueAvailable()) {
                continue;
            }

            $default = $this->normalizeDefault($parameter->getDefaultValue());
            if ($default !== null) {
                $defaults[$parameter->getName()] = $default;
            }
        }

        return $defaults;
    }

    /**
     * A backed enum becomes its value and a unit enum its name, which the SDK casts back to the case. An object, such
     * as one created by `new` in the parameter list, cannot be dumped and is replaced by a non-empty array, which no
     * condition reads as unset, so every privilege of the rule stays required.
     */
    private function normalizeDefault(mixed $default): mixed
    {
        if ($default === null || \is_scalar($default)) {
            return $default;
        }

        if ($default instanceof \BackedEnum) {
            return $default->value;
        }

        if ($default instanceof \UnitEnum) {
            return $default->name;
        }

        if (\is_array($default)) {
            return array_map($this->normalizeDefault(...), $default);
        }

        return ['object' => get_debug_type($default)];
    }

    /**
     * Stores tool-name => entity parameter for the tools that take an entity but need no privilege on it
     * to be called without further arguments: those whose #[McpToolRequiresNoPrivilege] names an entity
     * parameter, and those whose #[McpToolRequires] entity rules all apply only when an argument is
     * passed (`whenArgument`). Without that argument the tool needs no privilege, so the tool search
     * matches the entity of a query for every caller. It grants nothing.
     */
    private function buildEntityParamsWithoutPrivilegeMap(ContainerBuilder $container, string $tag, string $paramPrefix): void
    {
        /** @var array<string, string> $entityParams */
        $entityParams = [];

        foreach ($this->toolServiceIds($container, $tag) as $serviceId) {
            $definition = $container->getDefinition($serviceId);
            $class = $definition->getClass() ?? $serviceId;
            $toolInfo = McpToolAttributeReader::resolveInfo($class, McpTool::class, ['name', 'description']);

            if ($toolInfo === null || $toolInfo['name'] === null || !class_exists($class)) {
                continue;
            }

            foreach ((new \ReflectionClass($class))->getAttributes(McpToolRequiresNoPrivilege::class) as $attr) {
                $entityParam = $attr->newInstance()->entityParam;

                if ($entityParam !== null) {
                    $entityParams[$toolInfo['name']] = $entityParam;
                }
            }

            $conditionalEntityParam = $this->conditionalEntityParam($class);
            if ($conditionalEntityParam !== null) {
                $entityParams[$toolInfo['name']] = $conditionalEntityParam;
            }
        }

        $container->setParameter($paramPrefix . 'tool_entity_params_without_privilege', $entityParams);
    }

    /**
     * The entity parameter of a tool whose #[McpToolRequires] entity rules all carry `whenArgument`, or null
     * when it has none or one of them applies on every call.
     *
     * @param class-string $class
     */
    private function conditionalEntityParam(string $class): ?string
    {
        $entityParam = null;

        foreach ((new \ReflectionClass($class))->getAttributes(McpToolRequires::class) as $attr) {
            $instance = $attr->newInstance();

            if ($instance->entityParam === null) {
                continue;
            }

            if ($instance->whenArgument === null) {
                return null;
            }

            $entityParam = $instance->entityParam;
        }

        return $entityParam;
    }

    /**
     * Stores tool-name => group and group => description. A description describes the whole toolset,
     * so a group needs it on one tool only. See resolveGroupDescriptions() for who wins.
     */
    private function buildToolGroupMap(ContainerBuilder $container, string $tag, string $paramPrefix): void
    {
        /** @var array<string, string> $groupMap tool-name => group */
        $groupMap = [];

        /** @var array<string, array{description: string, core: bool}> $describedGroups tool-name => description, for tools that describe their group */
        $describedGroups = [];

        foreach ($this->toolServiceIds($container, $tag) as $serviceId) {
            $definition = $container->getDefinition($serviceId);
            $class = $definition->getClass() ?? $serviceId;

            if (!class_exists($class)) {
                $this->warnMissingToolClass($container, $serviceId, $class);

                continue;
            }

            $tool = McpToolAttributeReader::resolveAttribute($class, McpTool::class);
            if ($tool === null || $tool->name === null || $tool->name === '') {
                continue;
            }

            $groupAttribute = McpToolAttributeReader::resolveAttribute($class, McpToolGroup::class);
            $group = $groupAttribute?->group;

            // The discovery group is reserved for the core meta-tools (see McpToolDiscoveryCompilerPass).
            // A demoted tool's description described the group it claimed, not the fallback, so it is dropped.
            if (McpToolsetRegistry::isReservedGroupClaim($group, $tool->name)) {
                $groupMap[$tool->name] = McpToolsetRegistry::FALLBACK_GROUP;

                continue;
            }

            if ($group === null || $group === '') {
                continue;
            }

            $groupMap[$tool->name] = $group;

            $description = trim($groupAttribute->description ?? '');
            if ($description === '') {
                continue;
            }

            // `other` collects the tools of many extensions, and `all` is resolved to `other` (see
            // McpCapabilityCatalog), so no single tool may describe either of them.
            if ($group === McpToolsetRegistry::FALLBACK_GROUP || $group === McpToolsetRegistry::ALL_TOOLSETS) {
                $container->log($this, \sprintf(
                    'MCP tool "%s" describes the reserved "%s" toolset; the description is ignored.',
                    $tool->name,
                    $group,
                ));

                continue;
            }

            $describedGroups[$tool->name] = ['description' => $description, 'core' => self::isCoreClass($class)];
        }

        $container->setParameter($paramPrefix . 'tool_groups', $groupMap);
        $descriptions = $this->resolveGroupDescriptions($container, $groupMap, $describedGroups);

        // An authored description promises the whole toolset. `shopware.mcp.allowed_tools` removes tools
        // before this pass, so McpToolsetRegistry cannot see the gap at runtime; such a toolset falls back
        // to the generated description.
        if ($paramPrefix === 'shopware.mcp.' && $container->hasParameter(McpToolDiscoveryCompilerPass::TRIMMED_TOOL_GROUPS_PARAMETER)) {
            /** @var list<string> $trimmedGroups */
            $trimmedGroups = $container->getParameter(McpToolDiscoveryCompilerPass::TRIMMED_TOOL_GROUPS_PARAMETER);
            $descriptions = array_diff_key($descriptions, array_flip($trimmedGroups));
        }

        $container->setParameter($paramPrefix . 'tool_group_descriptions', $descriptions);
    }

    /**
     * A core description (see CORE_NAMESPACES) always wins for its group: extensions may add tools to a core group, but
     * cannot change how it is described. An extension can only describe a group no core tool
     * describes. Within core, and among extensions, the tool whose name sorts first wins, which keeps
     * the result independent of service registration order. Every ignored description is logged.
     *
     * @param array<string, string> $groupMap tool-name => group
     * @param array<string, array{description: string, core: bool}> $describedGroups tool-name => description
     *
     * @return array<string, string> group => description
     */
    private function resolveGroupDescriptions(ContainerBuilder $container, array $groupMap, array $describedGroups): array
    {
        ksort($describedGroups);

        $descriptions = [];
        $describedBy = [];
        $coreGroups = [];

        foreach ([true, false] as $core) {
            foreach ($describedGroups as $toolName => $entry) {
                if ($entry['core'] !== $core) {
                    continue;
                }

                $group = $groupMap[$toolName];

                if (!isset($descriptions[$group])) {
                    $descriptions[$group] = $entry['description'];
                    $describedBy[$group] = $toolName;
                    $coreGroups[$group] = $core;

                    continue;
                }

                if (!$core && $coreGroups[$group]) {
                    $container->log($this, \sprintf(
                        'MCP tool "%s" describes the core "%s" toolset; extensions cannot change a core toolset description, the description of "%s" is used.',
                        $toolName,
                        $group,
                        $describedBy[$group],
                    ));

                    continue;
                }

                if ($descriptions[$group] !== $entry['description']) {
                    $container->log($this, \sprintf(
                        'MCP tool "%s" describes the "%s" toolset differently than "%s"; the description of "%s" is used.',
                        $toolName,
                        $group,
                        $describedBy[$group],
                        $describedBy[$group],
                    ));
                }
            }
        }

        ksort($descriptions);

        return $descriptions;
    }

    /**
     * The bundles shipped with Shopware core. Separately versioned plugins such as Commercial are extensions.
     */
    private static function isCoreClass(string $class): bool
    {
        foreach (self::CORE_NAMESPACES as $namespace) {
            if (str_starts_with($class, $namespace)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A service tagged "mcp.tool" whose class cannot be autoloaded is almost always a development or
     * configuration mistake. We skip it rather than fail the whole container build, but surface it as
     * a compiler log message so the misconfiguration is not lost silently.
     */
    private function warnMissingToolClass(ContainerBuilder $container, string $serviceId, string $class): void
    {
        $container->log(
            $this,
            \sprintf(
                'MCP tool service "%s" is tagged "mcp.tool" but its class "%s" cannot be loaded; skipping it during tool analysis.',
                $serviceId,
                $class,
            ),
        );
    }
}
