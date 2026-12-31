<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Storefront\DependencyInjection\ThemeCompilerAssetCompilerPass;
use Shopware\Storefront\Theme\ThemeScssVariablesDumper;
use Symfony\Component\Asset\Package;
use Symfony\Component\Asset\Packages;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * @internal
 */
#[\Shopware\Core\Framework\Log\Package('discovery')]
#[CoversClass(ThemeCompilerAssetCompilerPass::class)]
class ThemeCompilerAssetCompilerPassTest extends TestCase
{
    public function testInjectsShopwareAssetReferencesIntoScssVariablesDumperWhenPresent(): void
    {
        $container = $this->createContainerWithAssets();

        $dumperDefinition = new Definition(ThemeScssVariablesDumper::class);
        $dumperDefinition->setPublic(true);
        $container->setDefinition(ThemeScssVariablesDumper::class, $dumperDefinition);

        (new ThemeCompilerAssetCompilerPass())->process($container);

        $argument = $container->getDefinition(ThemeScssVariablesDumper::class)->getArgument('$packages');

        static::assertIsArray($argument);
        static::assertArrayHasKey('asset', $argument);
    }

    public function testIsNoOpWhenScssVariablesDumperIsAbsent(): void
    {
        $container = $this->createContainerWithAssets();

        static::assertFalse($container->hasDefinition(ThemeScssVariablesDumper::class));

        (new ThemeCompilerAssetCompilerPass())->process($container);

        static::assertFalse($container->hasDefinition(ThemeScssVariablesDumper::class));
    }

    private function createContainerWithAssets(): ContainerBuilder
    {
        $container = new ContainerBuilder();

        $assetService = new Definition(Packages::class);
        $assetService->setPublic(true);
        $container->setDefinition('assets.packages', $assetService);

        $assetDefinition = new Definition(Package::class);
        $assetDefinition->addTag('shopware.asset', ['asset' => 'asset']);
        $assetDefinition->setPublic(true);
        $container->setDefinition('my.asset.service', $assetDefinition);

        return $container;
    }
}
