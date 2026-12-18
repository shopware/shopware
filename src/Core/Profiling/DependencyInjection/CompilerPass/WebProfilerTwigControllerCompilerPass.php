<?php declare(strict_types=1);

namespace Shopware\Core\Profiling\DependencyInjection\CompilerPass;

use Shopware\Core\Framework\DependencyInjection\CompilerPass\TwigControllerAllowlistCompilerPass;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Allows the Symfony Web Profiler panels that templates render through `render(controller(...))`.
 *
 * Registered only in the dev environment, with a higher priority than {@see TwigControllerAllowlistCompilerPass}.
 *
 * @internal
 */
#[Package('framework')]
class WebProfilerTwigControllerCompilerPass implements CompilerPassInterface
{
    /**
     * Must run before {@see TwigControllerAllowlistCompilerPass} collects the tags.
     */
    public const PRIORITY = 1;

    /**
     * @var array<string, list<string>>
     */
    private const CONTROLLER_ACTIONS = [
        'web_profiler.controller.exception_panel' => ['stylesheet', 'body'],
        'web_profiler.controller.router' => ['panelAction'],
        'web_profiler.controller.profiler' => ['searchBarAction'],
    ];

    public function process(ContainerBuilder $container): void
    {
        $controllerClasses = [];
        foreach (self::CONTROLLER_ACTIONS as $serviceId => $actions) {
            if (!$container->hasDefinition($serviceId)) {
                continue;
            }

            $definition = $container->getDefinition($serviceId);
            foreach ($actions as $action) {
                $definition->addTag(TwigControllerAllowlistCompilerPass::ALLOWED_CONTROLLER_TAG, [
                    'controller' => $serviceId . '::' . $action,
                ]);
            }

            $class = $definition->getClass();
            if (\is_string($class)) {
                $controllerClasses[] = $class;
            }
        }

        // The allowlist marks rendered fragments with `_check_controller_is_allowed`, which Symfony's resolver
        // only accepts for allowed controller types. The profiler controllers are neither tagged nor attributed.
        if ($controllerClasses !== [] && $container->hasDefinition('controller_resolver')) {
            $container->getDefinition('controller_resolver')->addMethodCall('allowControllers', [$controllerClasses]);
        }
    }
}
