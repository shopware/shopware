<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Adapter\Asset;

use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\Asset\AssetService;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\KernelPluginLoader;
use Shopware\Core\Framework\Util\Filesystem as AppFilesystem;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\App\StaticSourceResolver;
use Shopware\Tests\Unit\Core\Framework\App\Manifest\ManifestFixture;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 */
#[Package('framework')]
class AssetServiceTest extends TestCase
{
    private Filesystem $filesystem;

    private string $appDirectory;

    private Flysystem $assetFilesystem;

    private AssetService $assetService;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->appDirectory = Path::join(sys_get_temp_dir(), 'asset-service-test-' . Uuid::randomHex());
        $this->assetFilesystem = new Flysystem(new InMemoryFilesystemAdapter());
        $this->assetService = new AssetService(
            $this->assetFilesystem,
            new Flysystem(new InMemoryFilesystemAdapter()),
            static::createStub(KernelInterface::class),
            static::createStub(KernelPluginLoader::class),
            static::createStub(CacheInvalidator::class),
            new StaticSourceResolver(['TestApp' => new AppFilesystem($this->appDirectory)]),
            new ParameterBag(['shopware.filesystem.asset.type' => 'local']),
            new EventDispatcher(),
        );
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->appDirectory);
    }

    #[DataProvider('assetFilesOutsideTheAssetDirectoryProvider')]
    public function testValidateAppAssetDirectoryRejectsAnAssetFileOutsideItsDirectory(string $file): void
    {
        $this->filesystem->dumpFile($this->appDirectory . '/Resources/public/' . $file, 'escaped');

        $this->expectExceptionObject(AdapterException::invalidAssetPath('bundles/testapp', $file));

        $this->assetService->validateAppAssetDirectory(ManifestFixture::empty()->withName('TestApp'), []);
    }

    public function testValidateAppAssetDirectoryChecksFilesThatAreNeverPublished(): void
    {
        $this->filesystem->dumpFile($this->appDirectory . '/Resources/public/..\\..\\index.php', 'escaped');

        $this->expectExceptionObject(AdapterException::invalidAssetPath('bundles/testapp', '..\\..\\index.php'));

        $this->assetService->validateAppAssetDirectory(ManifestFixture::empty()->withName('TestApp'), []);
    }

    #[DataProvider('assetFilesOutsideTheAssetDirectoryProvider')]
    public function testCopyAssetsFromAppRejectsAnAssetFileOutsideItsDirectory(string $file): void
    {
        $this->filesystem->dumpFile($this->appDirectory . '/Resources/public/' . $file, 'escaped');

        $this->expectExceptionObject(AdapterException::invalidAssetPath('bundles/testapp', $file));

        $this->assetService->copyAssetsFromApp('TestApp', $this->appDirectory);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function assetFilesOutsideTheAssetDirectoryProvider(): iterable
    {
        yield 'parent directories' => ['..\\..\\index.js'];
        yield 'parent directories in a subdirectory' => ['js/..\\..\\..\\index.js'];
        yield 'zero-width space' => ["js/app\u{200B}.js"];
    }

    public function testAssetFilesInsideTheAssetDirectoryAreAcceptedAndPublished(): void
    {
        $this->filesystem->dumpFile($this->appDirectory . '/Resources/public/js/app.js', 'nested file');
        $this->filesystem->dumpFile($this->appDirectory . '/Resources/public/.app.js', 'dotfile');
        $this->filesystem->dumpFile($this->appDirectory . '/Resources/public/..app.js', 'two leading dots');

        $this->assetService->validateAppAssetDirectory(ManifestFixture::empty()->withName('TestApp'), []);
        $this->assetService->copyAssetsFromApp('TestApp', $this->appDirectory);

        static::assertSame('nested file', $this->assetFilesystem->read('bundles/testapp/js/app.js'));
        static::assertSame('dotfile', $this->assetFilesystem->read('bundles/testapp/.app.js'));
        static::assertSame('two leading dots', $this->assetFilesystem->read('bundles/testapp/..app.js'));
    }
}
