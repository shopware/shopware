<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DependencyInjection\CompilerPass;

use Mcp\Capability\Attribute\McpTool;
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
     * Reads #[McpToolRequires] attributes from every registered tool and stores two container parameters.
     *
     * `tool_privileges` lists every privilege a tool can need, conditional ones included, for the API
     * endpoint, the CLI command and the Admin UI. `tool_privilege_rules` keeps each attribute with its
     * conditions, and McpToolPrivilegeEnforcer enforces it before the tool runs. `tool_names` lists every class-based
     * tool, so the enforcer tells them from app tools, which have no class and are read from the app storage.
     * `tool_argument_defaults` keeps the PHP defaults of the `__invoke()` parameters the rules read, see
     * argumentDefaults().
     */
    private function buildToolPrivilegeMap(ContainerBuilder $container, string $tag, string $paramPrefix): void
    {
        /** @var array<string, array{static: list<string>, entityParam: ?string, operations: list<string>}> $privilegeMap */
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
            $toolInfo = McpToolAttributeReader::resolveInfo($class, McpTool::class, ['name', 'description']);

            if ($toolInfo === null || $toolInfo['name'] === null || !class_exists($class)) {
                continue;
            }

            $toolNames[] = $toolInfo['name'];

            $static = [];
            $entityParam = null;
            $operations = [];
            $rules = [];
            $instances = [];

            foreach ((new \ReflectionClass($class))->getAttributes(McpToolRequires::class) as $attr) {
                /** @var McpToolRequires $instance */
                $instance = $attr->newInstance();
                $instances[] = $instance;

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
                }
            }

            if ($static !== [] || $entityParam !== null) {
                $privilegeMap[$toolInfo['name']] = [
                    'static' => $static,
                    'entityParam' => $entityParam,
                    'operations' => array_values(array_unique($operations)),
                ];
                $ruleMap[$toolInfo['name']] = $rules;

                $defaults = $this->argumentDefaults($class, $instances);
                if ($defaults !== []) {
                    $defaultMap[$toolInfo['name']] = $defaults;
                }
            }
        }

        $container->setParameter($paramPrefix . 'tool_privileges', $privilegeMap);
        $container->setParameter($paramPrefix . 'tool_privilege_rules', $ruleMap);
        $container->setParameter($paramPrefix . 'tool_names', $toolNames);
        $container->setParameter($paramPrefix . 'tool_argument_defaults', $defaultMap);
    }

    /**
     * The MCP SDK calls `__invoke()` with the PHP default of every parameter the call leaves out or sets to null.
     * McpToolPrivilegeEnforcer must decide on the same values, or a tool with, for example, `bool $dryRun = false`
     * would write while the enforcer assumed a dry run. So this keeps the default of every parameter a rule reads.
     *
     * A parameter without a default, or with `null`, is left out: the call then carries no value, as before. A default
     * becomes a value the container can dump, in the form a client would send it, see normalizeDefault().
     *
     * @param class-string $class
     * @param list<McpToolRequires> $instances
     *
     * @return array<string, mixed> argument => default
     */
    private function argumentDefaults(string $class, array $instances): array
    {
        $reflection = new \ReflectionClass($class);
        if (!$reflection->hasMethod('__invoke')) {
            return [];
        }

        $arguments = [];
        foreach ($instances as $instance) {
            $arguments[] = $instance->whenArgument;
            $arguments[] = $instance->exceptDryRun ? McpToolPrivilegeEnforcer::DRY_RUN_ARGUMENT : null;
            $arguments[] = $instance->entityParam;
            $arguments[] = $instance->recordsArgument;
            $arguments[] = $instance->modeArgument;
            $arguments[] = $instance->operationsArgument;
        }
        $arguments = array_flip(array_filter($arguments, static fn (?string $argument): bool => $argument !== null));

        $defaults = [];
        foreach ($reflection->getMethod('__invoke')->getParameters() as $parameter) {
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

            // `whenArgument` exists on the attribute from the enforcement of the declared privileges on.
            if (!property_exists($instance, 'whenArgument') || $instance->whenArgument === null) {
                return null;
            }

            $entityParam = $instance->entityParam;
        }

        return $entityParam;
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

            // `whenArgument` exists on the attribute from the enforcement of the declared privileges on.
            if (!property_exists($instance, 'whenArgument') || $instance->whenArgument === null) {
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
