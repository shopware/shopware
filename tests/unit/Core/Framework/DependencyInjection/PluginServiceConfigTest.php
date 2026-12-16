<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Asset\AssetService;
use Shopware\Core\Framework\App\AppAssetFileFilter;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Guards the service definitions of the Core plugin.php.
 *
 * @internal
 */
#[Package('framework')]
#[CoversNothing]
class PluginServiceConfigTest extends TestCase
{
    private ContainerBuilder $container;

    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();
        $loader = new PhpFileLoader($this->container, new FileLocator());
        $loader->load(__DIR__ . '/../../../../../src/Core/Framework/DependencyInjection/plugin.php');
    }

    public function testAppAssetFileFilterReceivesAllowedExtensionsAndIsInjectedIntoAssetService(): void
    {
        static::assertSame(
            ['%shopware.filesystem.allowed_extensions%'],
            $this->container->getDefinition(AppAssetFileFilter::class)->getArguments(),
        );

        $assetServiceArguments = $this->container->getDefinition(AssetService::class)->getArguments();
        static::assertEquals(new Reference(AppAssetFileFilter::class), end($assetServiceArguments));
    }
}
