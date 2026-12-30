<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Plugin\Composer;

use Composer\IO\IOInterface;
use Composer\IO\NullIO;
use Composer\Package\CompletePackage;
use Composer\Package\RootPackageInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Composer\PackageProvider;
use Shopware\Core\Framework\Plugin\PluginException;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(PackageProvider::class)]
class PackageProviderTest extends TestCase
{
    public function testGetPluginInformation(): void
    {
        $packageProvider = $this->createProvider();
        $pluginPath = __DIR__ . '/_fixture/valid';
        $package = $packageProvider->getPluginComposerPackage($pluginPath, new NullIO());

        static::assertInstanceOf(RootPackageInterface::class, $package);
        static::assertSame('test/test', $package->getName());
    }

    public function testGetPluginInformationWithExplicitVersion(): void
    {
        $io = $this->createMock(IOInterface::class);
        $io->expects($this->never())->method('loadConfiguration');

        $packageProvider = $this->createProvider();
        $pluginPath = __DIR__ . '/_fixture/versioned';
        $package = $packageProvider->getPluginComposerPackage($pluginPath, $io);

        static::assertSame(CompletePackage::class, $package::class);
        static::assertSame('test/versioned-plugin', $package->getName());
        static::assertSame('1.2.3', $package->getPrettyVersion());
        static::assertSame('1.2.3.0', $package->getVersion());
        static::assertSame('shopware-platform-plugin', $package->getType());
        static::assertSame('Test\\VersionedPlugin', $package->getExtra()['shopware-plugin-class'] ?? null);
        static::assertArrayHasKey('shopware/core', $package->getRequires());
    }

    public function testGetPluginInformationInvalidJson(): void
    {
        $packageProvider = $this->createProvider();
        $pluginPath = __DIR__ . '/_fixture/invalid';

        $this->expectExceptionObject(PluginException::composerJsonInvalid($pluginPath . '/composer.json', []));

        $packageProvider->getPluginComposerPackage($pluginPath, new NullIO());
    }

    public function testGetPluginInformationInvalidJsonPath(): void
    {
        $packageProvider = $this->createProvider();
        $pluginPath = __DIR__ . '/invalid_path';

        $this->expectExceptionObject(PluginException::composerJsonInvalid($pluginPath . '/composer.json', []));

        $packageProvider->getPluginComposerPackage($pluginPath, new NullIO());
    }

    private function createProvider(): PackageProvider
    {
        return new PackageProvider();
    }
}
