<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Asset;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\Asset\AssetInstallCommand;
use Shopware\Core\Framework\App\ActiveAppsLoader;
use Shopware\Core\Framework\Plugin\Util\AssetService;
use Shopware\Core\Installer\Installer;
use Shopware\Tests\Unit\Core\Framework\Plugin\_fixtures\ExampleBundle\ExampleBundle;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 */
#[CoversClass(AssetInstallCommand::class)]
class AssetInstallCommandTest extends TestCase
{
    public function testHtaccessCopy(): void
    {
        $fs = new Filesystem();
        $tmpDir = sys_get_temp_dir() . '/' . uniqid('shopware', true);
        $fs->mkdir($tmpDir . '/public');
        $fs->dumpFile($tmpDir . '/public/.htaccess.dist', 'FOO');

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn($tmpDir);

        $command = new AssetInstallCommand(
            $kernel,
            $this->createMock(AssetService::class),
            $this->createMock(ActiveAppsLoader::class)
        );

        $runner = new CommandTester($command);
        $status = $runner->execute([]);

        static::assertSame(Command::SUCCESS, $status);
        static::assertFileExists($tmpDir . '/public/.htaccess');
        static::assertFileEquals($tmpDir . '/public/.htaccess.dist', $tmpDir . '/public/.htaccess');

        $fs->remove($tmpDir);
    }

    public function testForceOptionIsForwardedToService(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getBundles')->willReturn([$this->getBundle()]);

        $service = $this->createMock(AssetService::class);
        $appLoader = $this->createMock(ActiveAppsLoader::class);
        $appLoader->method('getActiveApps')->willReturn([]);

        $service->expects($this->once())
            ->method('copyAssetsFromBundle')
            ->with('ExampleBundle', true);

        $service->expects($this->once())
            ->method('copyAssets')
            ->with(static::isInstanceOf(Installer::class), true);

        $command = new AssetInstallCommand(
            $kernel,
            $service,
            $appLoader
        );

        $runner = new CommandTester($command);
        $runner->execute(['--force' => true]);
    }

    #[DataProvider('refusedAppAssetsProvider')]
    public function testItSkipsAnAppWithRefusedAssetsAndCopiesTheNextApp(AdapterException $refusal): void
    {
        $activeAppsLoader = static::createStub(ActiveAppsLoader::class);
        $activeAppsLoader->method('getActiveApps')->willReturn([
            ['name' => 'RefusedApp', 'path' => 'custom/apps/RefusedApp', 'author' => 'shopware AG'],
            ['name' => 'NextApp', 'path' => 'custom/apps/NextApp', 'author' => 'shopware AG'],
        ]);
        $copiedApps = [];
        $assetService = static::createStub(AssetService::class);
        $assetService->method('copyAssetsFromApp')->willReturnCallback(static function (string $appName) use ($refusal, &$copiedApps): void {
            if ($appName === 'RefusedApp') {
                throw $refusal;
            }

            $copiedApps[] = $appName;
        });

        $runner = new CommandTester(new AssetInstallCommand(static::createStub(KernelInterface::class), $assetService, $activeAppsLoader));

        static::assertSame(Command::SUCCESS, $runner->execute([]));
        static::assertStringContainsString(
            'Skipped the files of app RefusedApp: ' . $refusal->getMessage(),
            (string) preg_replace('/\s+/', ' ', $runner->getDisplay()),
        );
        static::assertSame(['NextApp'], $copiedApps);
    }

    /**
     * @return iterable<string, array{AdapterException}>
     */
    public static function refusedAppAssetsProvider(): iterable
    {
        yield 'app without an asset directory of its own' => [AdapterException::invalidAssetDirectory('RefusedApp')];
        yield 'app that uses the asset directory of a bundle' => [AdapterException::assetDirectoryInUse('RefusedApp', 'RefusedAppBundle')];
        yield 'app with a file outside of its asset directory' => [AdapterException::invalidAssetPath('bundles/refusedapp', '..\\app.js')];
    }

    public function testItFailsWhenAnAppCannotBeCopiedForAnotherReason(): void
    {
        $failure = AdapterException::unknownRedisConnection('cache');
        $activeAppsLoader = static::createStub(ActiveAppsLoader::class);
        $activeAppsLoader->method('getActiveApps')->willReturn([
            ['name' => 'TestApp', 'path' => 'custom/apps/TestApp', 'author' => 'shopware AG'],
        ]);
        $assetService = static::createStub(AssetService::class);
        $assetService->method('copyAssetsFromApp')->willThrowException($failure);

        $runner = new CommandTester(new AssetInstallCommand(static::createStub(KernelInterface::class), $assetService, $activeAppsLoader));

        $this->expectExceptionObject($failure);

        $runner->execute([]);
    }

    private function getBundle(): ExampleBundle
    {
        return new ExampleBundle(true, __DIR__ . '/_fixtures/ExampleBundle');
    }
}
