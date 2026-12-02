<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DependencyInjection\CompilerPass;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\DebugTwigEnvironment;
use Shopware\Core\Framework\Adapter\Twig\HierarchyAwareLoader;
use Shopware\Core\Framework\Adapter\Twig\TwigEnvironment;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\TwigDebugCommandCompilerPass;
use Shopware\Core\Framework\Log\Package;
use Symfony\Bridge\Twig\Command\DebugCommand;
use Symfony\Component\DependencyInjection\Compiler\ResolveChildDefinitionsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TwigDebugCommandCompilerPass::class)]
class TwigDebugCommandCompilerPassTest extends TestCase
{
    public function testDebugCommandGetsADebugEnvironmentConfiguredLikeTwig(): void
    {
        $container = new ContainerBuilder();
        $container->register('twig', TwigEnvironment::class)
            ->setArguments([new Reference('twig.loader'), ['debug' => true]])
            ->addMethodCall('addExtension', [new Reference('twig.extension.example')])
            ->setConfigurator([new Reference('twig.configurator.environment'), 'configure']);
        $container->register('twig.command.debug', DebugCommand::class)
            ->setArguments([new Reference('twig'), '%kernel.project_dir%']);
        $container->register(HierarchyAwareLoader::class, HierarchyAwareLoader::class)->setDecoratedService('twig.loader');

        (new TwigDebugCommandCompilerPass())->process($container);
        (new ResolveChildDefinitionsPass())->process($container);

        static::assertEquals(
            new Reference(DebugTwigEnvironment::class),
            $container->getDefinition('twig.command.debug')->getArgument(0),
        );
        $debugEnvironment = $container->getDefinition(DebugTwigEnvironment::class);
        $twig = $container->getDefinition('twig');
        static::assertSame(DebugTwigEnvironment::class, $debugEnvironment->getClass());
        static::assertEquals($twig->getArguments(), $debugEnvironment->getArguments());
        static::assertEquals($twig->getMethodCalls(), $debugEnvironment->getMethodCalls());
        static::assertEquals($twig->getConfigurator(), $debugEnvironment->getConfigurator());
        static::assertFalse($debugEnvironment->isPublic());
    }

    public function testDoesNothingWithoutTheDebugCommand(): void
    {
        $container = new ContainerBuilder();
        $container->register('twig', TwigEnvironment::class);
        $container->register(HierarchyAwareLoader::class, HierarchyAwareLoader::class)->setDecoratedService('twig.loader');

        (new TwigDebugCommandCompilerPass())->process($container);

        static::assertFalse($container->hasDefinition(DebugTwigEnvironment::class));
    }

    public function testDoesNothingWithoutTheHierarchyAwareLoader(): void
    {
        $container = new ContainerBuilder();
        $container->register('twig', TwigEnvironment::class);
        $container->register('twig.command.debug', DebugCommand::class)->setArguments([new Reference('twig')]);

        (new TwigDebugCommandCompilerPass())->process($container);

        static::assertFalse($container->hasDefinition(DebugTwigEnvironment::class));
        static::assertEquals(new Reference('twig'), $container->getDefinition('twig.command.debug')->getArgument(0));
    }
}
