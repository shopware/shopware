<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Mcp\Capability\RegistryInterface;
use Mcp\Schema\Tool;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistProvider;
use Shopware\Core\Framework\Mcp\McpProtocolEra;
use Shopware\Core\Framework\Mcp\McpToolsetRegistry;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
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
abstract class AbstractToolSearchTool extends McpToolResponse
{
    final public const NAME = 'shopware-tool-search';

    /**
     * Deprecated tools stay callable by name, but search leaves them out when their replacement is a candidate:
     * their name matches the words a merchant uses ("order", "state") better than their replacement does, so they
     * would win the query. Without the replacement (for example, an allowlist that names only the deprecated tool),
     * the deprecated tool stays searchable.
     *
     * @var array<string, string> deprecated tool name => replacement tool name
     */
    final public const DEPRECATED_TOOLS = [OrderStateTool::NAME => 'shopware-state-transition'];

    /**
     * The search takes time in proportion to the length of the query, about 7 seconds for a megabyte. A query is a few
     * keywords, the longest an evaluated model sent had nine words, so this leaves ample room and costs milliseconds.
     */
    final public const MAX_QUERY_LENGTH = 1000;

    public function __construct(
        private readonly ?RegistryInterface $registry,
        private readonly ToolSearch $search,
        private readonly ?McpAllowlistProvider $allowlistProvider = null,
        private readonly ?McpToolsetRegistry $toolsetRegistry = null,
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    public function __invoke(string $query, int $maxResults = 3): McpToolResult
    {
        if ($this->registry === null) {
            return $this->errorResult('MCP registry is not available.');
        }

        if (mb_strlen($query) > self::MAX_QUERY_LENGTH) {
            return $this->errorResult(\sprintf(
                'The query has %d characters, the limit is %d. Use a few keywords, such as "update product price".',
                mb_strlen($query),
                self::MAX_QUERY_LENGTH,
            ), McpToolError::INVALID_ARGUMENTS);
        }

        $allowlist = $this->allowlistProvider?->forCurrentRequest();
        $stateless = McpProtocolEra::isStateless($this->requestStack?->getMainRequest());
        $tools = [];

        foreach ($this->registry->getTools()->references as $tool) {
            \assert($tool instanceof Tool);

            if ($tool->name === self::NAME) {
                continue;
            }

            if ($stateless && \in_array($tool->name, McpProtocolEra::HIDDEN_ON_STATELESS_ERA, true)) {
                continue;
            }

            if ($allowlist?->tools !== null && !\in_array($tool->name, $allowlist->tools, true)) {
                continue;
            }

            $tools[$tool->name] = $tool;
        }

        foreach (self::DEPRECATED_TOOLS as $deprecated => $replacement) {
            if (isset($tools[$replacement])) {
                unset($tools[$deprecated]);
            }
        }

        $tools = array_values($tools);

        // Each match names its toolset: a stateless client puts it into `?toolsets=`, and a client on the handshake
        // era enables it with shopware-toolset-enable without a shopware-toolsets-list call first.
        $toolsetOf = $this->toolsetsByTool();

        $results = [];
        foreach ($this->search->search($tools, $query, min($maxResults, 20), $this->searchEntities()) as $result) {
            $entry = [
                // The SDK Tool serializes itself with the JSON Schema object invariant intact
                // (an empty `properties` stays `{}`), so it is embedded as is.
                'tool' => $result->tool,
                'score' => $result->score,
                'matchedIn' => $result->matchedIn,
            ];

            if ($result->entity !== null) {
                $entry['entity'] = $result->entity;
            }

            if ($toolsetOf !== []) {
                $entry['toolset'] = $toolsetOf[$result->tool->name] ?? null;
            }

            $results[] = $entry;
        }

        $meta = [
            'query' => $query,
            'totalCandidates' => \count($tools),
        ];

        // A hint how to call a matched tool only sends the model on useless steps when nothing matched.
        $usage = $results === [] ? null : ($stateless ? $this->statelessUsageHint() : $this->usageHint());
        if ($usage !== null) {
            $meta['usage'] = $usage;
        }

        return $this->successResult($results, $meta);
    }

    /**
     * Optional guidance appended to the search result telling the model how to make a matched
     * tool callable when the client cannot invoke it directly from the inline result. Only added
     * when the search matched a tool. Null when the scope has no progressive disclosure.
     */
    protected function usageHint(): ?string
    {
        return null;
    }

    /**
     * The entities the search recognises in a query, for the tools that take an entity as a parameter. Null when
     * the scope has no such tools.
     */
    protected function searchEntities(): ?ToolSearchEntities
    {
        return null;
    }

    /**
     * The guidance on the stateless era (2026-07-28), which has no toolset session tools to point to.
     */
    private function statelessUsageHint(): string
    {
        return 'A matched tool may not be advertised in tools/list. Call it by name with tools/call; it does not need '
            . 'to be advertised. If your MCP client only calls advertised tools, reconnect to the MCP endpoint URL with '
            . 'the toolset of the match in the query, for example "?toolsets=<toolset>". Several toolsets are separated by commas.';
    }

    /**
     * @return array<string, string> tool name => toolset
     */
    private function toolsetsByTool(): array
    {
        $toolsetOf = [];

        foreach ($this->toolsetRegistry?->toolsets() ?? [] as $toolset) {
            foreach ($toolset['tools'] as $tool) {
                $toolsetOf[$tool] = $toolset['name'];
            }
        }

        return $toolsetOf;
    }
}
