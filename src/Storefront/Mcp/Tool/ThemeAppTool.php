<?php declare(strict_types=1);

namespace Shopware\Storefront\Mcp\Tool;

use Doctrine\DBAL\Connection;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Storefront\Mcp\Theme\ThemeAppDraft;
use Shopware\Storefront\Mcp\Theme\ThemeAppPublisher;

/**
 * @internal
 */
#[Package('discovery')]
#[McpTool(name: 'shopware-theme-app', description: 'Design and publish a private Storefront theme app from original Twig templates and SCSS. Use the template lookup to see installed Storefront blocks. Review the draft before installing its source. To publish, repeat the inputs with the returned revision and dryRun=false. Check compilation with the same design and dryRun=true.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false))]
#[McpToolGroup('theme')]
#[McpToolRequires('sales_channel:read')]
#[McpToolRequires('theme_sales_channel:create')]
#[McpToolRequires('theme_sales_channel:delete')]
#[McpToolRequires('theme:read')]
#[McpToolRequires('theme:create')]
#[McpToolRequires('theme:update')]
#[McpToolRequires('system.plugin_upload')]
#[McpToolRequires('system.plugin_maintain')]
final class ThemeAppTool extends McpToolResponse
{
    public function __construct(
        private readonly McpContextProvider $contextProvider,
        private readonly Connection $connection,
        private readonly ThemeAppPublisher $publisher,
        private readonly bool $runtimeExtensionManagementAllowed,
    ) {
    }

    /**
     * @param array<mixed> $templates
     */
    public function __invoke(
        #[Schema(description: 'Storefront sales channel UUID from shopware://sales-channels.')]
        string $salesChannelId,
        #[Schema(description: 'Display name of the new theme.')]
        string $label,
        #[Schema(description: 'Free-form theme SCSS compiled after the standard Storefront styles.')]
        string $stylesheet = '',
        #[Schema(description: 'Storefront Twig overrides or new partials. Extend existing templates using sw_extends. Use relative storefront/ paths.', type: 'array', items: ['type' => 'object', 'properties' => ['path' => ['type' => 'string'], 'source' => ['type' => 'string']], 'required' => ['path', 'source'], 'additionalProperties' => false], maxItems: 32)]
        array $templates = [],
        #[Schema(description: 'Optional six-digit hex brand color including #.')]
        string $primaryColor = '',
        #[Schema(description: 'Review the design without installing or assigning anything.')]
        bool $dryRun = true,
        #[Schema(description: 'Exact revision from the reviewed dry run, required to publish.')]
        string $revision = '',
    ): McpToolResult {
        $context = $this->contextProvider->getContext();
        if ($error = $this->requirePrivilegeResult($context, 'sales_channel:read', 'theme_sales_channel:create', 'theme_sales_channel:delete', 'theme:read', 'theme:create', 'theme:update', 'system.plugin_upload', 'system.plugin_maintain')) {
            return $error;
        }

        if (!$this->runtimeExtensionManagementAllowed) {
            return $this->errorResult('Runtime extension management is disabled on this shop.');
        }

        $salesChannelId = strtolower($salesChannelId);
        if (!Uuid::isValid($salesChannelId) || !$this->connection->fetchOne('SELECT 1 FROM sales_channel WHERE id = ? AND type_id = ?', [Uuid::fromHexToBytes($salesChannelId), Uuid::fromHexToBytes(Defaults::SALES_CHANNEL_TYPE_STOREFRONT)])) {
            return $this->errorResult('Choose a Storefront sales channel from shopware://sales-channels.');
        }

        $draft = new ThemeAppDraft($label, $stylesheet, $templates, strtolower($primaryColor));
        if (($message = $draft->error()) !== null) {
            return $this->errorResult($message);
        }

        $expectedRevision = $draft->revision($salesChannelId);
        $result = ['revision' => $expectedRevision, 'appName' => $draft->technicalName(), 'salesChannelId' => $salesChannelId];
        if ($dryRun) {
            return $this->successResult($result + $this->publisher->status($draft->technicalName(), $salesChannelId) + ['label' => $label, 'files' => array_map('strlen', $draft->files())], ['dryRun' => true]);
        }

        if ($revision !== $expectedRevision) {
            return $this->errorResult('The revision does not match this design and sales channel. Review the new dry run first.');
        }

        try {
            return $this->successResult($result + $this->publisher->publish($draft, $salesChannelId, $context), ['dryRun' => false]);
        } catch (ShopwareHttpException $e) {
            return $this->errorResult($e->getMessage());
        }
    }
}
