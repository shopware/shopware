<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DependencyInjection\CompilerPass;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 *
 * Keeps the MCP bundle from routing any server over HTTP.
 *
 * Shopware serves MCP over HTTP only through its own endpoints, api.mcp.endpoint and
 * store-api.mcp.endpoint, which authenticate the caller, resolve its context and apply rate
 * limiting and the capability allowlist. The bundle's route loader adds a plain `_mcp_endpoint_<name>`
 * route for every configured server with the HTTP transport enabled, and those routes run outside
 * all of that.
 *
 * The upstream Flex recipe of symfony/mcp-bundle configures exactly such a server: `default`, with
 * `registry: '*'` on `/mcp`. The wildcard pulls in every Shopware tool and resource, so the recipe
 * alone exposes the whole MCP surface without authentication, guarded only by the SDK's Host check.
 * Disabling just the server called `default` would miss a renamed or hand-written one, so the
 * route loader is emptied for every server instead.
 *
 * Extensions add capabilities to Shopware's own servers (see McpToolDiscoveryCompilerPass), not
 * through a server of their own. The STDIO transport of the `mcp:server` command is not affected.
 */
#[Package('framework')]
class McpBundleHttpRouteCompilerPass implements CompilerPassInterface
{
    public const ROUTE_LOADER_ID = 'mcp.server.route_loader';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::ROUTE_LOADER_ID)) {
            return;
        }

        $container->getDefinition(self::ROUTE_LOADER_ID)->replaceArgument(0, []);
    }
}
