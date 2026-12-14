<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DependencyInjection\CompilerPass;

use Shopware\Core\Framework\Adapter\Twig\DebugTwigEnvironment;
use Shopware\Core\Framework\Adapter\Twig\HierarchyAwareLoader;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Gives Symfony's `debug:twig` command a Twig environment configured like `twig` whose loader is the plain chain loader.
 *
 * @internal
 */
#[Package('framework')]
class TwigDebugCommandCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('twig.command.debug') || !$container->hasDefinition(HierarchyAwareLoader::class)) {
            return;
        }

        // WHY: Symfony's DebugCommand only finds template paths when Environment::getLoader() returns a FilesystemLoader or a
        // ChainLoader of them, not the decorated `twig.loader`. This can go once the command no longer needs a concrete chain
        // loader, see https://github.com/symfony/symfony/pull/68645.
        // WHY: a child definition inherits the arguments, method calls and configurator of `twig`, so the command still lists
        // every function, filter, test and global.
        $container->setDefinition(
            DebugTwigEnvironment::class,
            (new ChildDefinition('twig'))->setClass(DebugTwigEnvironment::class)->setPublic(false),
        );

        $container->getDefinition('twig.command.debug')->replaceArgument(0, new Reference(DebugTwigEnvironment::class));
    }
}
