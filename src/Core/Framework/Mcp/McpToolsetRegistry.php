<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistProvider;
use Shopware\Core\Framework\Mcp\Tool\AbstractToolSearchTool;

/**
 * @experimental stableVersion:v6.8.0
 */
#[Package('framework')]
class McpToolsetRegistry
{
    final public const LIST_TOOLSETS_TOOL = 'shopware-toolsets-list';

    final public const ENABLE_TOOLSET_TOOL = 'shopware-toolset-enable';

    final public const TOOL_SEARCH_TOOL = AbstractToolSearchTool::NAME;

    /**
     * The tool an agent calls when it is stuck. It sits in the discovery group so that it is on the first
     * `tools/list`, but it is not a discovery tool: unlike the three above it follows the caller's allowlist.
     */
    final public const FEEDBACK_TOOL = 'shopware-mcp-feedback';

    /**
     * The always-advertised discovery interface (tool-search + toolsets-list/-enable). It is the
     * single source of truth for what is visible on a fresh session: tools in this group are the
     * only ones advertised up front, and it is never itself an enable-able toolset. Every other
     * tool is deferred and reachable only after its toolset is enabled.
     *
     * The group is reserved for {@see self::DISCOVERY_META_TOOLS}. Any other tool that claims it is
     * moved to {@see self::FALLBACK_GROUP} at compile time and reported by `debug:mcp`, so an
     * extension cannot put domain tools on the default surface of every connection. The supported
     * way to make tools visible on the first `tools/list` is connect-time selection (`?toolsets=`).
     */
    final public const DISCOVERY_GROUP = 'discovery';

    /**
     * The only tools allowed in {@see self::DISCOVERY_GROUP}. Both endpoints use the same names, except
     * for {@see self::FEEDBACK_TOOL}, which only the Admin endpoint has.
     */
    final public const DISCOVERY_META_TOOLS = [
        self::TOOL_SEARCH_TOOL,
        self::LIST_TOOLSETS_TOOL,
        self::ENABLE_TOOLSET_TOOL,
        self::FEEDBACK_TOOL,
    ];

    /**
     * The toolset for tools that claimed the reserved discovery group, and for an ungrouped tool whose
     * name has no prefix to group it by (see McpCapabilityCatalog).
     */
    final public const FALLBACK_GROUP = 'other';

    /**
     * Spelled out rather than "*" so it survives being pasted into clients that escape wildcards. A tool
     * group with this name is resolved to {@see self::FALLBACK_GROUP} (see McpCapabilityCatalog).
     */
    final public const ALL_TOOLSETS = 'all';

    /**
     * The query parameter of the MCP connect URL that selects toolsets: `/api/_mcp?toolsets=state,media`
     * and `/store-api/_mcp?toolsets=all`. The parameter exists since 6.7.15.0, this constant only since 6.7.16.0:
     * code that also supports 6.7.15 detects the parameter with `\defined(McpToolsetRegistry::class . '::ALL_TOOLSETS')`
     * and uses the literal `'toolsets'`.
     */
    final public const QUERY_PARAMETER = 'toolsets';

    /**
     * @internal
     *
     * $allowlistProvider is null in scopes without a per-integration allowlist (e.g. the Store API
     * registry, which advertises all its tools); a null provider leaves toolset generation unscoped.
     *
     * @param array<string, string> $toolsetDescriptions group => description, from `#[McpToolGroup(description: ...)]`
     */
    public function __construct(
        private readonly McpCapabilityCatalog $catalog,
        private readonly ?McpAllowlistProvider $allowlistProvider = null,
        private readonly array $toolsetDescriptions = [],
    ) {
    }

    /**
     * Whether a tool claims the reserved discovery group without being one of the meta-tools. Both
     * compiler passes and the `shopware.mcpReservedToolGroup` PHPStan rule decide through this, so
     * they cannot drift apart.
     */
    public static function isReservedGroupClaim(?string $group, string $toolName): bool
    {
        return $group === self::DISCOVERY_GROUP && !\in_array($toolName, self::DISCOVERY_META_TOOLS, true);
    }

    /**
     * @return list<array{name: string, title: string, description: string, tools: list<string>}>
     */
    public function toolsets(): array
    {
        // Scope discovery to the caller's allowlist: toolsets-list and toolset-enable must never
        // surface tool names outside the caller's allowlist. Null passes through and lists
        // everything; only an administrator user, a scope without allowlists, or a call made outside
        // the request cycle yields it.
        $allowlist = $this->allowlistProvider?->toolsForCurrentRequest();

        $toolsByGroup = $this->toolsByGroup($allowlist);

        // An authored description promises the whole toolset. When the allowlist hides some of its
        // tools, the description could send a model to a toolset for an operation it cannot call,
        // so the toolset falls back to the generated description.
        $completeToolsets = $allowlist === null || $this->toolsetDescriptions === []
            ? null
            : $this->toolsByGroup(null);

        $toolsets = [];
        foreach ($toolsByGroup as $group => $tools) {
            sort($tools);

            $description = $this->toolsetDescriptions[$group] ?? null;
            if ($description !== null && $completeToolsets !== null && \count($completeToolsets[$group] ?? []) !== \count($tools)) {
                $description = null;
            }

            $toolsets[] = [
                'name' => $group,
                'title' => $this->humanizeToolsetName($group),
                'description' => $description ?? \sprintf('Tools explicitly assigned to the "%s" MCP tool group.', $group),
                'tools' => $tools,
            ];
        }

        return $toolsets;
    }

    /**
     * @return array{name: string, title: string, description: string, tools: list<string>}|null
     */
    public function find(string $name): ?array
    {
        foreach ($this->toolsets() as $toolset) {
            if ($toolset['name'] === $name) {
                return $toolset;
            }
        }

        return null;
    }

    /**
     * The tools of every named toolset, resolving {@see self::ALL_TOOLSETS} on the way. Unknown
     * names are dropped, not rejected: a name can outlive the plugin that contributed its toolset,
     * and a typo must not break an otherwise fine connection.
     *
     * Takes connect-URL and session names together because each call costs one catalogue read.
     *
     * @param list<string> $names
     *
     * @return list<string>
     */
    public function advertisedToolsForNames(array $names): array
    {
        if ($names === []) {
            return [];
        }

        $toolsets = $this->toolsets();
        $known = array_column($toolsets, 'name');

        $enabled = \in_array(self::ALL_TOOLSETS, $names, true)
            ? $known
            : array_intersect($names, $known);

        $tools = [];

        foreach ($toolsets as $toolset) {
            if (!\in_array($toolset['name'], $enabled, true)) {
                continue;
            }

            array_push($tools, ...$toolset['tools']);
        }

        $tools = array_values(array_unique($tools));
        sort($tools);

        return $tools;
    }

    /**
     * @param list<string> $enabledToolsets
     *
     * @return list<string>
     */
    public function advertisedTools(array $enabledToolsets): array
    {
        return $this->advertisedToolsForNames($enabledToolsets);
    }

    /**
     * @param list<string>|null $allowlist
     *
     * @return array<string, list<string>> group => tool names, sorted by group
     */
    private function toolsByGroup(?array $allowlist): array
    {
        $toolsByGroup = [];

        foreach ($this->catalog->enrichedTools($allowlist) as $tool) {
            $group = $tool['group'];

            // The "discovery" group holds the always-advertised meta-tools and is never an
            // enable-able toolset. Every other group is, including the "other" catch-all: an
            // ungrouped tool (e.g. a bundle tool without #[McpToolGroup]) must still have a
            // guaranteed enable path instead of being reachable through tool-search alone.
            if ($group === self::DISCOVERY_GROUP) {
                continue;
            }

            $toolsByGroup[$group][] = $tool['name'];
        }

        ksort($toolsByGroup);

        return $toolsByGroup;
    }

    private function humanizeToolsetName(string $name): string
    {
        return ucfirst(str_replace('-', ' ', $name)) . ' tools';
    }
}
