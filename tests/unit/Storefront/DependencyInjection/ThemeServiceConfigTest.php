<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\AppAssetFileFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Theme\ThemeCompiler;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\XmlFileLoader;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Guards the service definitions of the Storefront theme.xml.
 *
 * @internal
 */
#[Package('framework')]
#[CoversNothing]
class ThemeServiceConfigTest extends TestCase
{
    private ContainerBuilder $container;

    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();
        $loader = new XmlFileLoader($this->container, new FileLocator());
        $loader->load(__DIR__ . '/../../../../src/Storefront/DependencyInjection/theme.xml');
    }

    public function testThemeCompilerReceivesAppAssetFileFilter(): void
    {
        $arguments = $this->container->getDefinition(ThemeCompiler::class)->getArguments();

        static::assertEquals(new Reference(AppAssetFileFilter::class), end($arguments));
    }
}
