<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DependencyInjection\CompilerPass;

use Composer\InstalledVersions;
use Composer\Semver\VersionParser;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Since Symfony 8.2, the debug event dispatcher calls the listeners itself and skips the `dispatch()` of the dispatchers it decorates.
 * Decorating `event_dispatcher` first keeps the `dispatch()` of all other decorators in the chain.
 *
 * @internal
 */
#[Package('framework')]
class DebugEventDispatcherCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        // @deprecated tag:v6.8.0 - remove the version check once Symfony 8.2 is the minimum version
        if (!$container->hasDefinition('debug.event_dispatcher') || !InstalledVersions::satisfies(new VersionParser(), 'symfony/event-dispatcher', '>=8.2')) {
            return;
        }

        $container->getDefinition('debug.event_dispatcher')->setDecoratedService('event_dispatcher', null, \PHP_INT_MAX);

        // The profiler reads events only from the debug event dispatcher, which is no longer the `event_dispatcher` service.
        if ($container->hasDefinition('data_collector.events')) {
            $container->getDefinition('data_collector.events')->replaceArgument(0, new Reference('debug.event_dispatcher'));
        }
    }
}
