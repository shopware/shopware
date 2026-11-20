<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DependencyInjection\CompilerPass;

use Shopware\Core\Framework\Adapter\Twig\TwigControllerAllowlist;
use Shopware\Core\Framework\DependencyInjection\DependencyInjectionException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Collects controllers that templates may reference through Twig `controller()`.
 *
 * Tag a service with `shopware.twig.allowed_controller` and set `controller` to `ClassName::method`.
 * An action on this list is rendered as an unrouted sub-request, without that action's route access checks.
 *
 * @internal
 */
#[Package('framework')]
class TwigControllerAllowlistCompilerPass implements CompilerPassInterface
{
    public const ALLOWED_CONTROLLER_TAG = 'shopware.twig.allowed_controller';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(TwigControllerAllowlist::class)) {
            return;
        }

        $allowed = [];

        foreach ($container->findTaggedServiceIds(self::ALLOWED_CONTROLLER_TAG) as $serviceId => $tags) {
            foreach ($tags as $tag) {
                $controller = $tag['controller'] ?? null;

                if (!\is_string($controller) || !$this->isControllerMethod(ltrim($controller, '\\'))) {
                    throw DependencyInjectionException::twigControllerTagMissingController($serviceId);
                }

                $allowed[ltrim($controller, '\\')] = true;
            }
        }

        $container->getDefinition(TwigControllerAllowlist::class)->setArgument(0, array_keys($allowed));
    }

    private function isControllerMethod(string $controller): bool
    {
        $parts = explode('::', $controller);

        return \count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '';
    }
}
