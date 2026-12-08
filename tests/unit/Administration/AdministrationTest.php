<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Administration;

use Composer\Autoload\ClassLoader;
use Pentatrion\ViteBundle\PentatrionViteBundle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Administration\Administration;
use Shopware\Administration\DependencyInjection\AdministrationMigrationCompilerPass;
use Shopware\Administration\Framework\Routing\AdministrationRouteScope;
use Shopware\Core\Framework\Feature\FeatureException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Parameter\AdditionalBundleParameters;
use Shopware\Core\Framework\Plugin\KernelPluginCollection;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Administration::class)]
class AdministrationTest extends TestCase
{
    public function testTemplatePriority(): void
    {
        $administration = new Administration();

        static::assertSame(-1, $administration->getTemplatePriority());
    }

    public function testBundle(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'prod');

        // Register the Vite bundle as the Admin bundle tries to loads it's config
        $viteBundle = new PentatrionViteBundle();
        $viteBundle->build($container);

        $viteContainerExtension = $viteBundle->getContainerExtension();
        if ($viteContainerExtension !== null) {
            $container->registerExtension($viteContainerExtension);
        }

        static::assertNotContains(
            AdministrationMigrationCompilerPass::class,
            $this->toClassNames($container->getCompilerPassConfig()->getPasses())
        );

        $administration = new Administration();
        $administration->build($container);

        static::assertContains(
            AdministrationMigrationCompilerPass::class,
            $this->toClassNames($container->getCompilerPassConfig()->getPasses())
        );

        $additionalBundles = $administration->getAdditionalBundles(
            new AdditionalBundleParameters(new ClassLoader(), new KernelPluginCollection(), [])
        );
        static::assertCount(1, $additionalBundles);
        static::assertInstanceOf(PentatrionViteBundle::class, $additionalBundles[0]);
    }

    public function testBootAcceptsTheDefaultAdministrationPath(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('shopware_administration.path_name', AdministrationRouteScope::ALLOWED_PATH);

        $administration = new Administration();
        $administration->setContainer($container);

        $this->expectNotToPerformAssertions();

        $administration->boot();
    }

    public function testBootAcceptsAMissingAdministrationPath(): void
    {
        $administration = new Administration();
        $administration->setContainer(new ContainerBuilder());

        $this->expectNotToPerformAssertions();

        $administration->boot();
    }

    /**
     * @deprecated tag:v6.8.0 - Remove together with the configurable Administration path.
     */
    public function testBootRejectsACustomAdministrationPath(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('shopware_administration.path_name', 'backend');

        $administration = new Administration();
        $administration->setContainer($container);

        $this->expectExceptionObject(FeatureException::error(
            'Tried to access deprecated functionality: Custom Administration path configured via SHOPWARE_ADMINISTRATION_PATH_NAME or shopware_administration.path_name is deprecated. Use /admin before upgrading to Shopware 6.8.'
        ));

        $administration->boot();
    }

    /**
     * @deprecated tag:v6.8.0 - Remove together with the configurable Administration path.
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testBootKeepsACustomAdministrationPathWorkingBeforeTheMajor(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('shopware_administration.path_name', 'backend');

        $administration = new Administration();
        $administration->setContainer($container);

        $this->expectNotToPerformAssertions();

        $administration->boot();
    }

    /**
     * @param CompilerPassInterface[] $initialPasses
     *
     * @return array<int, string>
     */
    protected function toClassNames(array $initialPasses): array
    {
        $result = [];
        foreach ($initialPasses as $pass) {
            $result[] = $pass::class;
        }

        return $result;
    }
}
