<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Mcp\Tool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\McpToolAnalysisCompilerPass;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Mcp\Tool\ThemeAppTool;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThemeAppTool::class)]
class ThemeAppToolTest extends TestCase
{
    public function testAllowlistingThePublisherShowsItsExtensionAndAssignmentPrivileges(): void
    {
        $container = new ContainerBuilder();
        $container->register('mcp.server.admin.builder');
        $container->register(ThemeAppTool::class)->addTag('mcp.tool');
        (new McpToolAnalysisCompilerPass())->process($container);

        /** @var array<string, array{static: list<string>}> $tools */
        $tools = $container->getParameter('shopware.mcp.tool_privileges');

        static::assertEqualsCanonicalizing([
            'sales_channel:read',
            'theme:read',
            'theme:create',
            'theme:update',
            'theme_sales_channel:create',
            'theme_sales_channel:delete',
            'system.plugin_upload',
            'system.plugin_maintain',
        ], $tools['shopware-theme-app']['static']);
    }
}
