<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Administration\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Shopware\Administration\Administration;
use Shopware\Administration\DependencyInjection\AdministrationPathCompilerPass;
use Shopware\Administration\Framework\Routing\AdministrationRouteScope;
use Shopware\Administration\Framework\Routing\NotFound\AdministrationNotFoundSubscriber;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Feature\Triggerer;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AdministrationPathCompilerPass::class)]
#[UsesClass(Administration::class)]
class AdministrationPathCompilerPassTest extends TestCase
{
    use EnvTestBehaviour;

    private ContainerBuilder $container;

    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();
        $loader = new PhpFileLoader($this->container, new FileLocator((new Administration())->getPath() . '/DependencyInjection'));
        $loader->load('services.php');
        $loader->load('framework.php');
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testDefaultPathRemainsAvailableWithoutDeprecation(): void
    {
        $this->setEnvVars(['SHOPWARE_ADMINISTRATION_PATH_NAME' => null, 'TESTS_RUNNING' => null]);

        (new AdministrationPathCompilerPass())->process($this->container);

        static::assertTrue($this->container->hasParameter('shopware_administration.path_name'));
        static::assertSame('admin', $this->resolveRouteScopePath());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    #[DataProvider('customPaths')]
    public function testCustomPathRemainsAvailableWithDeprecation(?string $env, ?string $parameter, string $expectedPath): void
    {
        $this->setEnvVars(['SHOPWARE_ADMINISTRATION_PATH_NAME' => $env, 'TESTS_RUNNING' => null]);
        if ($parameter !== null) {
            $this->container->setParameter('shopware_administration.path_name', $parameter);
        }

        $triggerer = $this->createMock(Triggerer::class);
        $triggerer->expects($this->once())->method('deprecation')->with(
            '',
            '',
            'Custom Administration paths configured via SHOPWARE_ADMINISTRATION_PATH_NAME or shopware_administration.path_name are deprecated. Use /admin before upgrading to Shopware 6.8.',
        );
        $originalTriggerer = Feature::$triggerer;
        Feature::$triggerer = $triggerer;

        try {
            (new AdministrationPathCompilerPass())->process($this->container);
            $bundleContainer = new Container();
            $bundleContainer->setParameter('shopware_administration.path_name', $this->resolveRouteScopePath());
            $administration = new Administration();
            $administration->setContainer($bundleContainer);
            $administration->boot();
        } finally {
            Feature::$triggerer = $originalTriggerer;
        }

        static::assertSame($expectedPath, $this->resolveRouteScopePath());
    }

    /**
     * @return iterable<string, array{?string, ?string, string}>
     */
    public static function customPaths(): iterable
    {
        yield 'environment variable' => ['backoffice', null, 'backoffice'];
        yield 'container parameter override' => ['admin', 'management', 'management'];
    }

    public function testMajorFlagRemovesLegacyConfigurationAndUsesDefaultPath(): void
    {
        $this->setEnvVars(['SHOPWARE_ADMINISTRATION_PATH_NAME' => 'backoffice']);
        $this->container->setParameter('shopware_administration.path_name', 'management');

        (new AdministrationPathCompilerPass())->process($this->container);

        static::assertFalse($this->container->hasParameter('shopware_administration.path_name'));
        static::assertFalse($this->container->hasParameter('env(SHOPWARE_ADMINISTRATION_PATH_NAME)'));
        static::assertSame([], $this->container->getDefinition(AdministrationRouteScope::class)->getArguments());
        static::assertCount(1, $this->container->getDefinition(AdministrationNotFoundSubscriber::class)->getArguments());
    }

    private function resolveRouteScopePath(): mixed
    {
        $argument = $this->container->getDefinition(AdministrationRouteScope::class)->getArgument(0);
        $path = $this->container->getParameterBag()->resolveValue($argument);

        return $this->container->resolveEnvPlaceholders($path, true);
    }
}
