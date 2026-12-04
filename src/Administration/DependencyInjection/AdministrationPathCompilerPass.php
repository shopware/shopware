<?php declare(strict_types=1);

namespace Shopware\Administration\DependencyInjection;

use Shopware\Administration\Framework\Routing\AdministrationRouteScope;
use Shopware\Administration\Framework\Routing\NotFound\AdministrationNotFoundSubscriber;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 *
 * @deprecated tag:v6.8.0 - Remove this pass with the legacy Administration path configuration.
 */
#[Package('framework')]
final class AdministrationPathCompilerPass implements CompilerPassInterface
{
    /**
     * @phpstan-ignore shopware.deprecatedClass (The method content will only be executed with 6.8 feature flag)
     */
    public function process(ContainerBuilder $container): void
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return;
        }

        // Do not pass the container parameter anymore with activated major feature flag
        $container->getDefinition(AdministrationRouteScope::class)->setArguments([]);
        $notFoundSubscriber = $container->getDefinition(AdministrationNotFoundSubscriber::class);
        $notFoundSubscriber->setArguments([$notFoundSubscriber->getArgument(0)]);

        $container->getParameterBag()->remove('shopware_administration.path_name');
        $container->getParameterBag()->remove('env(SHOPWARE_ADMINISTRATION_PATH_NAME)');
    }
}
