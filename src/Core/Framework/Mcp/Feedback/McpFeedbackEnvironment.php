<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Feedback;

use Mcp\Capability\RegistryInterface;
use Mcp\Schema\Tool;
use Mcp\Server\RequestContext;
use Mcp\Server\Stateless\RequestMeta;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistProvider;
use Shopware\Core\Framework\Mcp\Loader\AppMcpPrivilegeProvider;
use Shopware\Core\Framework\Mcp\McpAllowedHostsProvider;
use Shopware\Core\Framework\Mcp\McpProtocolEra;
use Shopware\Core\Framework\Mcp\McpRequestedToolsetResolver;
use Shopware\Core\Framework\Mcp\McpToolsetRegistry;
use Shopware\Core\Framework\Mcp\McpToolsetSessionStorage;
use Shopware\Core\Framework\Plugin\KernelPluginCollection;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * What the server adds to a feedback report: Shopware version, protocol revision, client, enabled toolsets and
 * the extensions that own the tools involved. It never adds the shop URL, the principal or an id, because the
 * report leaves the shop; the report does not need them to be reproduced. A custom plugin or app is reported
 * by a marker instead of its name, see {@see self::KNOWN_VENDOR_PREFIX}.
 *
 * It also answers which tool names an agent may refer to in a report: those of the catalogue the caller can use.
 *
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 */
#[Package('framework')]
class McpFeedbackEnvironment
{
    public const CUSTOM_PLUGIN = '[custom plugin]';

    public const CUSTOM_APP = '[custom app]';

    public const CUSTOM_PLUGIN_TOOL = '[custom plugin tool]';

    public const CUSTOM_APP_TOOL = '[custom app tool]';

    public const CUSTOM_TOOLSET = '[custom toolset]';
    private const CORE_NAMESPACES = [
        'Shopware\\Core\\',
        'Shopware\\Administration\\',
        'Shopware\\Storefront\\',
        'Shopware\\Elasticsearch\\',
    ];

    /**
     * The tools a principal can always call, whatever its allowlist says, so a report may name them.
     */
    private const ALWAYS_KNOWN_TOOLS = [
        McpToolsetRegistry::TOOL_SEARCH_TOOL,
        McpToolsetRegistry::LIST_TOOLSETS_TOOL,
        McpToolsetRegistry::ENABLE_TOOLSET_TOOL,
    ];

    /**
     * Hosts every installation has. They identify no shop, and the pattern rules of the scrubber replace them.
     */
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * Extensions of shopware AG carry this prefix in their technical name (`SwagCommercial`, `SwagPayPal`).
     * Their names are kept in a report. A shop has no local marker for an extension from the Store (the Store
     * source of an extension is only known from a Store API response), so every other extension counts as
     * custom: its name often carries the name of the shop or its agency.
     */
    private const KNOWN_VENDOR_PREFIX = 'Swag';

    public function __construct(
        private readonly string $shopwareVersion,
        private readonly ?RegistryInterface $registry,
        private readonly ?McpAllowlistProvider $allowlistProvider,
        private readonly KernelPluginCollection $plugins,
        private readonly AppMcpPrivilegeProvider $appPrivilegeProvider,
        private readonly McpToolsetRegistry $toolsetRegistry,
        private readonly McpRequestedToolsetResolver $requestedToolsetResolver,
        private readonly McpToolsetSessionStorage $sessionStorage,
        private readonly RequestStack $requestStack,
        private readonly McpAllowedHostsProvider $allowedHostsProvider,
    ) {
    }

    /**
     * @param list<string> $toolNames
     *
     * @return list<string> the names the caller has no tool for
     */
    public function unknownTools(array $toolNames): array
    {
        $known = $this->knownToolNames();

        return array_values(array_unique(array_filter($toolNames, static fn (string $name): bool => !isset($known[$name]))));
    }

    /**
     * The name of a tool as a report shows it: a tool of a custom plugin or app is replaced by a marker,
     * see {@see self::KNOWN_VENDOR_PREFIX}.
     */
    public function reportedToolName(string $toolName): string
    {
        $owner = $this->owner($toolName, $this->appPrivilegeProvider->getAppToolGroups());
        if ($owner === null || $this->isKnownVendor($owner['name'])) {
            return $toolName;
        }

        return $owner['type'] === 'app' ? self::CUSTOM_APP_TOOL : self::CUSTOM_PLUGIN_TOOL;
    }

    /**
     * @param list<string> $toolNames names that exist, see {@see self::unknownTools()}
     *
     * @return array{
     *     shopwareVersion: string,
     *     protocolVersion: ?string,
     *     client: array{name: ?string, version: ?string},
     *     toolsets: list<string>,
     *     extensions: list<array{type: string, name: string}>
     * }
     */
    public function describe(?RequestContext $requestContext, array $toolNames): array
    {
        $clientInfo = $this->clientInfo($requestContext);

        return [
            'shopwareVersion' => $this->shopwareVersion,
            'protocolVersion' => $requestContext?->getProtocolVersion()->value,
            'client' => [
                'name' => $this->stringOrNull($clientInfo['name'] ?? null),
                'version' => $this->stringOrNull($clientInfo['version'] ?? null),
            ],
            'toolsets' => $this->enabledToolsets(),
            'extensions' => $this->extensionsOwning($toolNames),
        ];
    }

    /**
     * Strings that identify this shop, to be removed from every free-text field even when the generic rules
     * of the scrubber would not recognise them: the host of the request, of APP_URL and of every sales channel
     * domain, and the names of the custom plugins and apps with their tools and toolsets. A domain such as
     * `meinshop.at` ends in a top-level domain the host rule leaves alone on purpose.
     *
     * @return list<string>
     */
    public function shopLiterals(): array
    {
        $literals = [...array_diff($this->allowedHostsProvider->getAllowedHosts(), self::LOCAL_HOSTS), ...$this->customNames()];

        $request = $this->requestStack->getMainRequest();
        if ($request !== null) {
            $literals = [$request->getHost(), $request->getHttpHost(), $request->getSchemeAndHttpHost() . $request->getBaseUrl(), ...$literals];
        }

        return array_values(array_unique(array_filter($literals)));
    }

    /**
     * @return list<string>
     */
    private function customNames(): array
    {
        $names = [];
        foreach ($this->plugins->getActives() as $plugin) {
            if (!$this->isKnownVendor($plugin->getName())) {
                $names[] = $plugin->getName();
            }
        }

        $appToolGroups = $this->appPrivilegeProvider->getAppToolGroups();
        foreach (array_unique($appToolGroups) as $appName) {
            if (!$this->isKnownVendor($appName)) {
                $names[] = $appName;
            }
        }

        if ($this->registry !== null) {
            foreach ($this->registry->getTools()->references as $tool) {
                \assert($tool instanceof Tool);
                $owner = $this->owner($tool->name, $appToolGroups);
                if ($owner !== null && !$this->isKnownVendor($owner['name'])) {
                    $names[] = $tool->name;
                }
            }
        }

        foreach ($this->toolsetRegistry->toolsets() as $toolset) {
            if ($this->isCustomToolset($toolset['tools'], $appToolGroups)) {
                $names[] = $toolset['name'];
            }
        }

        return $names;
    }

    /**
     * @return array<string, true>
     */
    private function knownToolNames(): array
    {
        $known = array_fill_keys(self::ALWAYS_KNOWN_TOOLS, true);

        if ($this->registry === null) {
            return $known;
        }

        $allowedTools = $this->allowlistProvider?->forCurrentRequest()->tools;

        foreach ($this->registry->getTools()->references as $tool) {
            \assert($tool instanceof Tool);

            if ($allowedTools === null || \in_array($tool->name, $allowedTools, true)) {
                $known[$tool->name] = true;
            }
        }

        return $known;
    }

    /**
     * @return array<string, mixed>
     */
    private function clientInfo(?RequestContext $requestContext): array
    {
        if ($requestContext === null) {
            return [];
        }

        // The stateless era sends the client with every request, the handshake eras once on `initialize`.
        $fromRequest = $requestContext->getRequest()->getMeta()[RequestMeta::CLIENT_INFO] ?? null;
        $fromSession = $requestContext->getSession()->get('client_info');
        $clientInfo = \is_array($fromRequest) ? $fromRequest : $fromSession;

        return \is_array($clientInfo) ? $clientInfo : [];
    }

    /**
     * @return list<string>
     */
    private function enabledToolsets(): array
    {
        $toolsets = $this->requestedToolsetResolver->resolve();

        // The stateless era has no session, and its session binding does not check an Mcp-Session-Id sent on it,
        // so a header there must not reach the toolsets of another session.
        $sessionId = McpProtocolEra::isStateless($this->requestStack->getMainRequest())
            ? ''
            : $this->requestStack->getCurrentRequest()?->headers->get('Mcp-Session-Id') ?? '';
        if ($sessionId !== '') {
            $toolsets = [...$toolsets, ...$this->sessionStorage->enabledToolsets($sessionId)];
        }

        // The connect URL is free text of the client, so only names of toolsets that exist are reported.
        $existing = [McpToolsetRegistry::ALL_TOOLSETS => []];
        foreach ($this->toolsetRegistry->toolsets() as $toolset) {
            $existing[$toolset['name']] = $toolset['tools'];
        }

        $appToolGroups = $this->appPrivilegeProvider->getAppToolGroups();
        $reported = [];
        foreach (array_unique($toolsets) as $toolset) {
            if (!isset($existing[$toolset])) {
                continue;
            }

            $reported[] = $this->isCustomToolset($existing[$toolset], $appToolGroups) ? self::CUSTOM_TOOLSET : $toolset;
        }

        return array_values(array_unique($reported));
    }

    /**
     * A toolset is custom when all of its tools belong to custom plugins or apps. A custom tool in a toolset
     * of Core, such as `order`, does not make the name of that toolset custom.
     *
     * @param list<string> $tools
     * @param array<string, string> $appToolGroups
     */
    private function isCustomToolset(array $tools, array $appToolGroups): bool
    {
        if ($tools === []) {
            return false;
        }

        foreach ($tools as $tool) {
            $owner = $this->owner($tool, $appToolGroups);
            if ($owner === null || $this->isKnownVendor($owner['name'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $toolNames
     *
     * @return list<array{type: string, name: string}>
     */
    private function extensionsOwning(array $toolNames): array
    {
        if ($this->registry === null) {
            return [];
        }

        $appToolGroups = $this->appPrivilegeProvider->getAppToolGroups();
        $extensions = [];

        foreach (array_unique($toolNames) as $toolName) {
            $owner = $this->owner($toolName, $appToolGroups);
            if ($owner === null) {
                continue;
            }

            if (!$this->isKnownVendor($owner['name'])) {
                $owner['name'] = $owner['type'] === 'app' ? self::CUSTOM_APP : self::CUSTOM_PLUGIN;
            }

            $extensions[$owner['type'] . ':' . $owner['name']] = $owner;
        }

        ksort($extensions);

        return array_values($extensions);
    }

    /**
     * The plugin or app a tool belongs to, null for a tool of Core.
     *
     * @param array<string, string> $appToolGroups
     *
     * @return array{type: string, name: string}|null
     */
    private function owner(string $toolName, array $appToolGroups): ?array
    {
        if (isset($appToolGroups[$toolName])) {
            return ['type' => 'app', 'name' => $appToolGroups[$toolName]];
        }

        if ($this->registry === null) {
            return null;
        }

        $class = $this->handlerClass($toolName);
        if ($class === null) {
            return null;
        }

        foreach ($this->plugins->getActives() as $plugin) {
            if (str_starts_with($class, $plugin->getNamespace() . '\\')) {
                return ['type' => 'plugin', 'name' => $plugin->getName()];
            }
        }

        return null;
    }

    private function isKnownVendor(string $name): bool
    {
        return str_starts_with($name, self::KNOWN_VENDOR_PREFIX);
    }

    private function handlerClass(string $toolName): ?string
    {
        \assert($this->registry !== null);

        if (!$this->registry->hasTool($toolName)) {
            return null;
        }

        $handler = $this->registry->getTool($toolName)->handler;
        $class = match (true) {
            \is_array($handler) => \is_object($handler[0]) ? $handler[0]::class : $handler[0],
            \is_string($handler) => $handler,
            default => null,
        };

        if ($class === null) {
            return null;
        }

        foreach (self::CORE_NAMESPACES as $namespace) {
            if (str_starts_with($class, $namespace)) {
                return null;
            }
        }

        return $class;
    }

    private function stringOrNull(mixed $value): ?string
    {
        return \is_string($value) && $value !== '' ? $value : null;
    }
}
