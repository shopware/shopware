<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * @experimental stableVersion:v6.8.0
 */
#[Package('framework')]
#[McpTool(
    name: 'shopware-system-config-read',
    title: 'System Config Read',
    annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
    description: 'Read shop settings, such as the shop name, from the Shopware application configuration in the core.* namespace. Pass a domain prefix (e.g. "core.listing") to get all keys, or a full dotted key to read a single value. For theme appearance settings (colors, logos, fonts), use shopware-theme-config instead. Settings of a single sales channel, such as its active state, languages, currencies and domains, are no system config keys but fields of the sales_channel entity: look them up with shopware-entity-schema and read them with shopware-entity-search. Optionally scope to a sales channel.'
)]
#[McpToolGroup('system-config', description: 'Read and change shop settings in the core.* system configuration, for all sales channels or one. Theme colors, logos and fonts are in the theme toolset. Switches of a single sales channel, such as maintenance mode, its active state or its domains, are no system config: they are fields of the sales_channel entity in the entity toolset.')]
#[McpToolRequires('system_config:read')]
class SystemConfigReadTool extends McpToolResponse
{
    /**
     * @internal
     */
    public function __construct(
        private readonly SystemConfigService $systemConfigService,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(string $key, ?string $salesChannelId = null): McpToolResult
    {
        $context = $this->contextProvider->getContext();

        if ($error = $this->requirePrivilegeResult($context, 'system_config:read')) {
            return $error;
        }

        if (str_contains($key, '.') && substr_count($key, '.') >= 2) {
            $value = $this->systemConfigService->get($key, $salesChannelId);

            return $this->successResult(['key' => $key, 'value' => $value], summary: $value === null ? $this->notFoundHint($key) : null);
        }

        $domain = $this->systemConfigService->getDomain($key, $salesChannelId);

        return $this->successResult(['domain' => $key, 'values' => $domain], summary: $domain === [] ? $this->notFoundHint($key) : null);
    }

    /**
     * An empty result often means the setting is no system config key at all but a field of an entity,
     * such as the maintenance mode of a sales channel. The hint sends the model to the entity schema
     * instead of guessing further keys.
     */
    private function notFoundHint(string $key): string
    {
        return \sprintf(
            'No system config value is set for "%s". A setting that is not in the core.* system configuration may be a field of an entity, for example maintenance mode is the maintenance field of sales_channel. Find the field with shopware-entity-schema and read it with shopware-entity-search.',
            $key
        );
    }
}
