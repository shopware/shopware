<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\DualEra;

use Mcp\Capability\RegistryInterface;
use Mcp\Schema\Tool;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Prepares a kernel for the dual-era conformance scenarios. Both MCP servers serve the handshake and the
 * stateless era by default (`shopware.mcp.protocol_era` is `auto`), so no server is rebuilt here. What
 * remains is the test tools the scenarios need, put into the registries of that kernel only.
 *
 * @internal
 */
#[Package('framework')]
final class DualEraServerFixture
{
    /**
     * Sorts before every other tool, but is registered after all of them, like a tool of a plugin that boots late.
     */
    public const LATE_ADMIN_TOOL = 'aaa-dual-era-test-late-registered';

    public static function install(ContainerInterface $container): void
    {
        OversizedResultTool::register(self::registry($container, 'mcp.server.store_api.registry'));

        $adminRegistry = self::registry($container, 'mcp.server.admin.registry');

        $adminRegistry->getTools();
        $adminRegistry->registerTool(
            new Tool(self::LATE_ADMIN_TOOL, null, ['type' => 'object', 'properties' => new \stdClass()], 'Registered after the registry loaded.', null),
            static fn (): string => 'ok',
        );
    }

    /**
     * The container is the test container, which also holds the private services.
     */
    private static function registry(ContainerInterface $container, string $id): RegistryInterface
    {
        $registry = $container->get($id);
        \assert($registry instanceof RegistryInterface);

        return $registry;
    }
}
