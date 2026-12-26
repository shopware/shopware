<?php declare(strict_types=1);

namespace Shopware\Administration;

use Pentatrion\ViteBundle\PentatrionViteBundle;
use Shopware\Administration\DependencyInjection\AdministrationMigrationCompilerPass;
use Shopware\Administration\DependencyInjection\AdministrationPathCompilerPass;
use Shopware\Administration\DependencyInjection\ViteEntrypointsLookupCompilerPass;
use Shopware\Administration\Framework\Routing\AdministrationRouteScope;
use Shopware\Core\Framework\Bundle;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\RouteScopeCompilerPass;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Parameter\AdditionalBundleParameters;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

/**
 * @internal
 */
#[Package('framework')]
class Administration extends Bundle
{
    public function getTemplatePriority(): int
    {
        return -1;
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $this->buildDefaultConfig($container);

        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/DependencyInjection/'));
        $loader->load('services.php');
        $loader->load('framework.php');

        $container->addCompilerPass(new AdministrationMigrationCompilerPass());
        $container->addCompilerPass(new ViteEntrypointsLookupCompilerPass());
        /** @deprecated tag:v6.8.0 - Remove compiler pass. Run before {@see RouteScopeCompilerPass} collects the route prefixes. */
        $container->addCompilerPass(new AdministrationPathCompilerPass(), priority: 50);
    }

    /**
     * @return list<PentatrionViteBundle>
     */
    public function getAdditionalBundles(AdditionalBundleParameters $parameters): array
    {
        return [
            new PentatrionViteBundle(),
        ];
    }

    public function boot(): void
    {
        parent::boot();

        /** @deprecated tag:v6.8.0 - Remove this check with the configurable Administration path. */
        if ($this->container?->hasParameter('shopware_administration.path_name')
            && $this->container->getParameter('shopware_administration.path_name') !== AdministrationRouteScope::ALLOWED_PATH
        ) {
            Feature::triggerDeprecationOrThrow(
                'v6.8.0.0',
                'Custom Administration path configured via SHOPWARE_ADMINISTRATION_PATH_NAME or shopware_administration.path_name is deprecated. Use /admin before upgrading to Shopware 6.8.',
            );
        }
    }
}
