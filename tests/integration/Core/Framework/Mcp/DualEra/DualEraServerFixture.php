<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\DualEra;

use Mcp\Capability\Registry;
use Mcp\Capability\RegistryInterface;
use Mcp\Schema\ServerCapabilities;
use Mcp\Server;
use Mcp\Server\Builder;
use Mcp\Server\Subscription\NotificationBusInterface;
use Mcp\Server\Subscription\PublishingEventDispatcher;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistFilter;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistProvider;
use Shopware\Core\Framework\Mcp\Controller\McpServerController;
use Shopware\Core\Framework\Mcp\Controller\StoreApiMcpServerController;
use Shopware\Core\Framework\Mcp\Http\McpHttpTransportFactory;
use Shopware\Core\Framework\Mcp\Notification\McpListChangedNotifier;
use Shopware\Core\Framework\Mcp\RateLimit\McpRateLimiter;
use Shopware\Core\Framework\Mcp\Session\McpSessionIdValidator;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Builds a server with both protocol legs from the builder the container configured, and puts it into
 * both MCP controllers. The container must not have created the controllers yet. The builder is put back
 * to the handshake-only pin right away, so nothing else built from it changes.
 *
 * With a notification bus, the Admin API server announces list changes on it, the way
 * `shopware.mcp.protocol_era.admin: auto` wires it. The Store API server never gets one.
 *
 * @internal
 */
#[Package('framework')]
final class DualEraServerFixture
{
    /**
     * @param float|null $subscriptionLifetime seconds a `subscriptions/listen` stream stays open, the default of the SDK when null
     */
    public static function install(ContainerInterface $container, ?NotificationBusInterface $adminBus = null, ?float $subscriptionLifetime = null): void
    {
        $container->set(McpServerController::class, new McpServerController(
            $adminBus === null
                ? self::dualEraServer($container, 'mcp.server.admin.builder')
                : self::listeningServer($container, 'mcp.server.admin.builder', $adminBus, $subscriptionLifetime),
            self::service($container, McpHttpTransportFactory::class),
            self::service($container, McpRateLimiter::class),
            self::service($container, McpSessionIdValidator::class),
            self::service($container, McpAllowlistProvider::class),
            self::service($container, LoggerInterface::class),
            self::service($container, McpAllowlistFilter::class),
            self::service($container, McpListChangedNotifier::class),
        ));

        $container->set(StoreApiMcpServerController::class, new StoreApiMcpServerController(
            self::dualEraServer($container, 'mcp.server.store_api.builder'),
            self::service($container, McpHttpTransportFactory::class),
            self::service($container, McpRateLimiter::class),
            self::service($container, McpSessionIdValidator::class),
            self::service($container, LoggerInterface::class),
            self::service($container, McpListChangedNotifier::class, 'mcp.store_api.list_changed_notifier'),
        ));

        OversizedResultTool::register(self::service($container, RegistryInterface::class, 'mcp.server.store_api.registry'));
    }

    private static function dualEraServer(ContainerInterface $container, string $builderId): Server
    {
        $builder = self::service($container, Builder::class, $builderId);

        try {
            return $builder->setModernVersions([McpEra::Stateless->protocolVersion()])->build();
        } finally {
            $builder->withoutModernEra();
        }
    }

    /**
     * Wires the bus like McpServerBuilderCompilerPass does on `auto`: on the builder, and as the publishing
     * dispatcher of the registry, which the SDK requires before it announces `listChanged`. The capabilities
     * the container's builder states are those of `legacy`, so they are stated again with `listChanged`. A
     * clone, so the builder of the container stays as it is.
     */
    private static function listeningServer(ContainerInterface $container, string $builderId, NotificationBusInterface $bus, ?float $subscriptionLifetime): Server
    {
        $builder = (clone self::service($container, Builder::class, $builderId))
            ->setModernVersions([McpEra::Stateless->protocolVersion()])
            ->setRegistry(new Registry(new PublishingEventDispatcher($bus), new NullLogger()))
            ->setNotificationBus($bus)
            ->setCapabilities(new ServerCapabilities(
                toolsListChanged: true,
                resourcesListChanged: true,
                promptsListChanged: true,
                logging: true,
                completions: true,
            ));

        if ($subscriptionLifetime !== null) {
            $builder->setSubscriptionLifetime($subscriptionLifetime);
        }

        return $builder->build();
    }

    /**
     * The container is the test container, which also holds the private services.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function service(ContainerInterface $container, string $class, ?string $id = null): object
    {
        $service = $container->get($id ?? $class);
        \assert($service instanceof $class);

        return $service;
    }
}
