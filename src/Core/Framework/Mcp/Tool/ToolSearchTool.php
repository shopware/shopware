<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\RegistryInterface;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistProvider;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequiresNoPrivilege;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\McpToolsetRegistry;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\Search\ToolSearch;
use Shopware\Core\Framework\Mcp\Tool\Search\ToolSearchEntities;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 */
#[Package('framework')]
#[McpTool(name: self::NAME, title: 'Tool Search', annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false), description: 'Search the allowed Shopware MCP tool catalogue by free-text query and return the most relevant tool definitions inline. Use this when a needed tool is not visible in tools/list.')]
#[McpToolGroup('discovery')]
#[McpToolRequiresNoPrivilege(reason: 'Discovery meta-tool, it only returns capabilities the allowlist of the caller already permits.')]
class ToolSearchTool extends AbstractToolSearchTool
{
    /**
     * @param array<string, array{static: list<string>, entityParam: ?string, operations: list<string>}> $toolPrivileges tool name => privilege info
     * @param array<string, string> $entityParamsWithoutPrivilege tool name => entity parameter, for the tools whose
     *                                                            #[McpToolRequiresNoPrivilege] names one, or whose entity
     *                                                            privileges all apply only `whenArgument`. They match the
     *                                                            entity of a query for every caller.
     */
    public function __construct(
        ?RegistryInterface $registry,
        ToolSearch $search,
        ?McpAllowlistProvider $allowlistProvider = null,
        ?McpToolsetRegistry $toolsetRegistry = null,
        ?RequestStack $requestStack = null,
        private readonly ?DefinitionInstanceRegistry $definitions = null,
        private readonly ?McpContextProvider $contextProvider = null,
        private readonly array $toolPrivileges = [],
        private readonly array $entityParamsWithoutPrivilege = [],
    ) {
        parent::__construct($registry, $search, $allowlistProvider, $toolsetRegistry, $requestStack);
    }

    /**
     * Re-declares the inherited handler on the concrete class so the MCP SDK discoverer
     * binds the tool to this class instead of the (non-instantiable) abstract base.
     */
    #[\Override]
    public function __invoke(string $query, int $maxResults = 3): McpToolResult
    {
        return parent::__invoke($query, $maxResults);
    }

    #[\Override]
    protected function searchEntities(): ?ToolSearchEntities
    {
        if ($this->definitions === null || $this->contextProvider === null) {
            return null;
        }

        $toolOperations = [];
        foreach ($this->toolPrivileges as $tool => $privileges) {
            if ($privileges['entityParam'] !== null) {
                $toolOperations[$tool] = $privileges['operations'];
            }
        }

        $context = $this->contextProvider->getContext();

        $definitions = $this->definitions;

        return new ToolSearchEntities(
            $definitions->has(...),
            $toolOperations,
            $context->isAllowed(...),
            static fn (string $entity): array => array_map(\strval(...), $definitions->getByEntityName($entity)->getFields()->getKeys()),
            array_keys($this->entityParamsWithoutPrivilege),
        );
    }

    #[\Override]
    protected function usageHint(): ?string
    {
        return 'A matched tool may not be advertised in tools/list yet, and most MCP clients refuse to call a tool '
            . 'that is not advertised. Before you call it, run shopware-toolsets-list to find the toolset that contains it '
            . 'and enable that toolset with shopware-toolset-enable. Enabling a toolset emits a tools/listChanged '
            . 'notification so the client refreshes tools/list.';
    }
}
