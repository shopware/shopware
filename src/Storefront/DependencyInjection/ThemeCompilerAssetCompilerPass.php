<?php declare(strict_types=1);

namespace Shopware\Storefront\DependencyInjection;

use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Theme\ThemeScssVariablesDumper;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Wires the `shopware.asset`-tagged services into Storefront's ThemeScssVariablesDumper as its `$packages` argument.
 *
 * Lives in Storefront (not Core) so Core stays unaware of the theme compilation. The pass is a no-op when ThemeScssVariablesDumper is not registered.
 *
 * @internal
 */
#[Package('discovery')]
class ThemeCompilerAssetCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(ThemeScssVariablesDumper::class)) {
            return;
        }

        $assets = [];
        foreach ($container->findTaggedServiceIds('shopware.asset') as $id => $config) {
            $assets[$config[0]['asset']] = new Reference($id);
        }

        $container->getDefinition(ThemeScssVariablesDumper::class)->setArgument('$packages', $assets);
    }
}
