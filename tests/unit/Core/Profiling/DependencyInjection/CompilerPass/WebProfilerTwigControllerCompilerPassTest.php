<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Profiling\DependencyInjection\CompilerPass;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\TwigControllerAllowlist;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\TwigControllerAllowlistCompilerPass;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Profiling\DependencyInjection\CompilerPass\WebProfilerTwigControllerCompilerPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(WebProfilerTwigControllerCompilerPass::class)]
class WebProfilerTwigControllerCompilerPassTest extends TestCase
{
    public function testAllowsTheWebProfilerPanelsBeforeTheAllowlistIsCollected(): void
    {
        $container = new ContainerBuilder();
        $allowlist = new Definition(TwigControllerAllowlist::class);
        $allowlist->setArguments([[]]);
        $container->setDefinition(TwigControllerAllowlist::class, $allowlist);
        $container->setDefinition('web_profiler.controller.exception_panel', new Definition(\stdClass::class));
        $container->setDefinition('web_profiler.controller.router', new Definition(\stdClass::class));
        $container->setDefinition('web_profiler.controller.profiler', new Definition(\stdClass::class));

        $container->addCompilerPass(new TwigControllerAllowlistCompilerPass());
        $container->addCompilerPass(
            new WebProfilerTwigControllerCompilerPass(),
            PassConfig::TYPE_BEFORE_OPTIMIZATION,
            WebProfilerTwigControllerCompilerPass::PRIORITY,
        );

        foreach ($container->getCompilerPassConfig()->getBeforeOptimizationPasses() as $pass) {
            if ($pass instanceof WebProfilerTwigControllerCompilerPass || $pass instanceof TwigControllerAllowlistCompilerPass) {
                $pass->process($container);
            }
        }

        static::assertSame([
            'web_profiler.controller.exception_panel::stylesheet',
            'web_profiler.controller.exception_panel::body',
            'web_profiler.controller.router::panelAction',
            'web_profiler.controller.profiler::searchBarAction',
        ], $container->getDefinition(TwigControllerAllowlist::class)->getArgument(0));
    }

    public function testAllowsTheWebProfilerControllersOnTheControllerResolver(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('controller_resolver', new Definition(ControllerResolver::class));
        $container->setDefinition('web_profiler.controller.profiler', new Definition(WebProfilerTestController::class));

        (new WebProfilerTwigControllerCompilerPass())->process($container);

        static::assertSame(
            [['allowControllers', [[WebProfilerTestController::class]]]],
            $container->getDefinition('controller_resolver')->getMethodCalls(),
        );

        $resolver = new ControllerResolver();
        foreach ($container->getDefinition('controller_resolver')->getMethodCalls() as [$method, $arguments]) {
            $resolver->{$method}(...$arguments);
        }

        $request = new Request(attributes: [
            '_controller' => [new WebProfilerTestController(), 'searchBarAction'],
            '_check_controller_is_allowed' => true,
        ]);

        static::assertIsCallable($resolver->getController($request));
    }

    public function testIgnoresMissingWebProfilerServices(): void
    {
        $container = new ContainerBuilder();

        (new WebProfilerTwigControllerCompilerPass())->process($container);

        static::assertSame([], $container->findTaggedServiceIds(TwigControllerAllowlistCompilerPass::ALLOWED_CONTROLLER_TAG));
    }
}

/**
 * @internal
 */
class WebProfilerTestController
{
    public function searchBarAction(): void
    {
    }
}
