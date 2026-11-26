<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Plugin\Util;

use Composer\Autoload\ClassLoader;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Administration\Administration as ShopwareAdministration;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Adapter\Filesystem\MemoryFilesystemAdapter;
use Shopware\Core\Framework\App\AppAssetFileFilter;
use Shopware\Core\Framework\Plugin\Exception\PluginNotFoundException;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\KernelPluginLoader;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\StaticKernelPluginLoader;
use Shopware\Core\Framework\Plugin\Util\AssetService;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Util\Filesystem as ThemeFilesystem;
use Shopware\Core\Test\Stub\App\StaticSourceResolver;
use Shopware\Core\Test\Stub\Framework\Util\StaticFilesystem;
use Shopware\Tests\Unit\Core\Framework\Plugin\_fixtures\ExampleBundle\ExampleBundle;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 */
#[CoversClass(AssetService::class)]
class AssetServiceTest extends TestCase
{
    use EnvTestBehaviour;

    public function testCopyAssetsFromBundlePluginDoesNotExists(): void
    {
        $kernelMock = $this->createMock(KernelInterface::class);
        $kernelMock->expects($this->once())
            ->method('getBundle')
            ->with('bundleName')
            ->willThrowException(new \InvalidArgumentException());

        $filesystem = new Filesystem(new MemoryFilesystemAdapter());
        $assetService = new AssetService(
            $filesystem,
            $filesystem,
            $kernelMock,
            new StaticKernelPluginLoader($this->createMock(ClassLoader::class)),
            $this->createMock(CacheInvalidator::class),
            new StaticSourceResolver(),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3'])
        );

        static::expectException(PluginNotFoundException::class);
        $assetService->copyAssetsFromBundle('bundleName');
    }

    public function testCopyAssetsFromBundlePlugin(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel
            ->method('getBundle')
            ->with('ExampleBundle')
            ->willReturn($this->getBundle());

        $filesystem = new Filesystem(new MemoryFilesystemAdapter());

        $cacheInvalidator = $this->createMock(CacheInvalidator::class);
        $cacheInvalidator->expects($this->exactly(2))->method('invalidate');

        $assetService = new AssetService(
            $filesystem,
            $filesystem,
            $kernel,
            new StaticKernelPluginLoader($this->createMock(ClassLoader::class)),
            $cacheInvalidator,
            new StaticSourceResolver(),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []])
        );

        $assetService->copyAssetsFromBundle('ExampleBundle');

        static::assertTrue($filesystem->has('bundles/example'));
        static::assertTrue($filesystem->has('bundles/example/test.txt'));
        static::assertSame('TEST', trim($filesystem->read('bundles/example/test.txt')));
        static::assertTrue($filesystem->has('bundles/featurea'));
    }

    public function testCopyAssetsFromBundlePluginWithoutInvalidation(): void
    {
        $this->setEnvVars(['SHOPWARE_SKIP_ASSET_INSTALL_CACHE_INVALIDATION' => '1']);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel
            ->method('getBundle')
            ->with('ExampleBundle')
            ->willReturn($this->getBundle());

        $filesystem = new Filesystem(new MemoryFilesystemAdapter());

        $cacheInvalidator = $this->createMock(CacheInvalidator::class);
        $cacheInvalidator->expects($this->never())->method('invalidate');

        $assetService = new AssetService(
            $filesystem,
            $filesystem,
            $kernel,
            new StaticKernelPluginLoader($this->createMock(ClassLoader::class)),
            $cacheInvalidator,
            new StaticSourceResolver(),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []])
        );

        $assetService->copyAssetsFromBundle('ExampleBundle');

        static::assertTrue($filesystem->has('bundles/example'));
        static::assertTrue($filesystem->has('bundles/example/test.txt'));
        static::assertSame('TEST', trim($filesystem->read('bundles/example/test.txt')));
        static::assertTrue($filesystem->has('bundles/featurea'));
    }

    public function testCopyAssetsFromBundlePluginInactivePlugin(): void
    {
        $filesystem = new Filesystem(new MemoryFilesystemAdapter());

        $classLoader = $this->createMock(ClassLoader::class);
        $classLoader->method('findFile')->willReturn(__FILE__);
        $pluginLoader = new StaticKernelPluginLoader(
            $classLoader,
            null,
            [
                [
                    'name' => 'ExampleBundle',
                    'baseClass' => ExampleBundle::class,
                    'path' => __DIR__ . '/_fixtures/ExampleBundle',
                    'active' => true,
                    'managedByComposer' => false,
                    'autoload' => [
                        'psr-4' => [
                            'ExampleBundle' => '',
                        ],
                    ],
                ],
            ]
        );

        $pluginLoader->initializePlugins(__DIR__);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel
            ->method('getBundle')
            ->willThrowException(new \InvalidArgumentException('asd'));

        $assetService = new AssetService(
            $filesystem,
            $filesystem,
            $kernel,
            $pluginLoader,
            $this->createMock(CacheInvalidator::class),
            new StaticSourceResolver(),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []])
        );

        $assetService->copyAssetsFromBundle(ExampleBundle::class);

        static::assertTrue($filesystem->has('bundles/example'));
        static::assertTrue($filesystem->has('bundles/example/test.txt'));
        static::assertSame('TEST', trim($filesystem->read('bundles/example/test.txt')));
    }

    public function testBundleDeletion(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel
            ->method('getBundle')
            ->with('ExampleBundle')
            ->willReturn($this->getBundle());

        $filesystem = new Filesystem(new MemoryFilesystemAdapter());
        $assetService = new AssetService(
            $filesystem,
            $filesystem,
            $kernel,
            new StaticKernelPluginLoader($this->createMock(ClassLoader::class)),
            $this->createMock(CacheInvalidator::class),
            new StaticSourceResolver(),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []])
        );

        $filesystem->write('bundles/example/test.txt', 'TEST');
        $filesystem->write('bundles/featurea/test.txt', 'TEST');

        $assetService->removeAssetsOfBundle('ExampleBundle');

        static::assertFalse($filesystem->has('bundles/example'));
        static::assertFalse($filesystem->has('bundles/example/test.txt'));
        static::assertFalse($filesystem->has('bundles/featurea'));
    }

    public function testCopyAssetsClosesStreamItself(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel
            ->method('getBundle')
            ->with('ExampleBundle')
            ->willReturn($this->getBundle());

        $adapter = $this->createMock(FilesystemAdapter::class);
        $adapter->method('writeStream')
            ->willReturnCallback(function (string $path, $stream) {
                static::assertIsResource($stream);
                // Some flysystem adapters automatically close the stream e.g. google adapter
                fclose($stream);

                return true;
            });

        $filesystem = new Filesystem($adapter);
        $assetService = new AssetService(
            $filesystem,
            $filesystem,
            $kernel,
            new StaticKernelPluginLoader($this->createMock(ClassLoader::class)),
            $this->createMock(CacheInvalidator::class),
            new StaticSourceResolver(),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []])
        );

        $assetService->copyAssetsFromBundle('ExampleBundle');
    }

    public function testCopyAssetsWithoutApp(): void
    {
        $filesystem = new Filesystem(new MemoryFilesystemAdapter());
        $assetService = new AssetService(
            $filesystem,
            $filesystem,
            $this->createMock(KernelInterface::class),
            $this->createMock(KernelPluginLoader::class),
            $this->createMock(CacheInvalidator::class),
            new StaticSourceResolver([
                'TestApp' => new StaticFilesystem(),
            ]),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []])
        );

        $assetService->copyAssetsFromApp('TestApp', __DIR__ . '/foo');

        static::assertEmpty($filesystem->listContents('bundles')->toArray());
    }

    public function testCopyAssetsWithApp(): void
    {
        $filesystem = new Filesystem(new MemoryFilesystemAdapter());

        $assetService = new AssetService(
            $filesystem,
            $filesystem,
            $this->createMock(KernelInterface::class),
            $this->createMock(KernelPluginLoader::class),
            $this->createMock(CacheInvalidator::class),
            new StaticSourceResolver([
                'ExampleBundle' => new ThemeFilesystem(__DIR__ . '/../_fixtures/ExampleBundle'),
            ]),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []]),
            appAssetFileFilter: new AppAssetFileFilter(['txt'])
        );

        $assetService->copyAssetsFromApp('ExampleBundle', __DIR__ . '/_fixtures/ExampleBundle');

        static::assertTrue($filesystem->has('bundles/example'));
        static::assertTrue($filesystem->has('bundles/example/test.txt'));
        static::assertSame('TEST', trim($filesystem->read('bundles/example/test.txt')));
    }

    #[DataProvider('unsafeAssetManifestProvider')]
    public function testAppAssetsExcludeUnsafeFilesAndRemovePreviousCopies(bool $hasManifest, bool $force): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $privateFilesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $unsafeFiles = ['app_code.php', 'image.PHP.jpg', '.htaccess', '.user.ini', 'web.config', 'untracked.php'];
        $manifest = [];
        foreach ($unsafeFiles as $file) {
            $filesystem->write('bundles/assetdemo/' . $file, 'previously published');
            if ($file !== 'untracked.php') {
                $manifest[$file] = 'old hash';
            }
        }
        if ($hasManifest) {
            $privateFilesystem->write('asset-manifest.json', json_encode(['assetdemo' => $manifest], \JSON_THROW_ON_ERROR));
        }

        $log = new TestHandler();
        $service = new AssetService(
            $filesystem,
            $privateFilesystem,
            $this->createMock(KernelInterface::class),
            $this->createMock(KernelPluginLoader::class),
            $this->createMock(CacheInvalidator::class),
            new StaticSourceResolver([
                'AssetDemo' => new ThemeFilesystem(__DIR__ . '/_fixtures/AppWithExecutableFiles'),
            ]),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []]),
            new Logger('app-assets', [$log]),
            new AppAssetFileFilter(['txt']),
        );

        $service->copyAssetsFromApp('AssetDemo', '', $force);
        $service->copyAssetsFromApp('AssetDemo', '', $force);

        foreach ($unsafeFiles as $file) {
            if ($file === 'untracked.php') {
                static::assertSame($hasManifest && !$force, $filesystem->fileExists('bundles/assetdemo/' . $file), $file);

                continue;
            }

            static::assertFalse($filesystem->fileExists('bundles/assetdemo/' . $file), $file);
        }
        static::assertFalse($filesystem->fileExists('bundles/assetdemo/page.html'));
        static::assertFalse($filesystem->fileExists('bundles/assetdemo/page.php.html'));
        static::assertTrue($filesystem->fileExists('bundles/assetdemo/styles.css'));
        static::assertTrue($filesystem->fileExists('bundles/assetdemo/.vite/build-meta.json'));
        $publishedManifest = json_decode($privateFilesystem->read('asset-manifest.json'), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame(['.vite/build-meta.json', 'styles.css'], array_keys($publishedManifest['assetdemo']));
        static::assertTrue($log->hasWarningThatContains('Skipped unsafe public app asset.'));
    }

    #[DataProvider('appWithoutPublicDirectoryProvider')]
    public function testAppWithoutPublicDirectoryRemovesPreviouslyPublishedAssets(string $fixture, bool $hasManifest, bool $force): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $privateFilesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write('bundles/assetdemo/app_code.php', 'previously published');
        $filesystem->write('bundles/assetdemo/styles.css', 'previously published');
        $filesystem->write('bundles/other/styles.css', 'other app');
        $manifest = ['other' => ['styles.css' => 'hash']];
        if ($hasManifest) {
            $manifest['assetdemo'] = ['app_code.php' => 'old hash', 'styles.css' => 'old hash'];
        }
        $privateFilesystem->write('asset-manifest.json', json_encode($manifest, \JSON_THROW_ON_ERROR));

        $cacheInvalidator = $this->createMock(CacheInvalidator::class);
        $cacheInvalidator->expects($this->once())->method('invalidate')->with(['asset-metaData'], true);

        $service = new AssetService(
            $filesystem,
            $privateFilesystem,
            $this->createMock(KernelInterface::class),
            $this->createMock(KernelPluginLoader::class),
            $cacheInvalidator,
            new StaticSourceResolver([
                'AssetDemo' => new ThemeFilesystem(__DIR__ . '/_fixtures/' . $fixture),
            ]),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []]),
        );

        $service->copyAssetsFromApp('AssetDemo', '', $force);

        static::assertFalse($filesystem->fileExists('bundles/assetdemo/app_code.php'));
        static::assertFalse($filesystem->fileExists('bundles/assetdemo/styles.css'));
        static::assertTrue($filesystem->fileExists('bundles/other/styles.css'));
        $publishedManifest = json_decode($privateFilesystem->read('asset-manifest.json'), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame(['other'], array_keys($publishedManifest));
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function appWithoutPublicDirectoryProvider(): iterable
    {
        yield 'missing public directory with existing manifest' => ['AppWithoutPublicFiles', true, false];
        yield 'missing public directory without manifest' => ['AppWithoutPublicFiles', false, false];
        yield 'missing public directory with forced publication' => ['AppWithoutPublicFiles', true, true];
        yield 'regular file instead of public directory with existing manifest' => ['AppWithRegularFileAsPublic', true, false];
        yield 'regular file instead of public directory without manifest' => ['AppWithRegularFileAsPublic', false, false];
        yield 'regular file instead of public directory with forced publication' => ['AppWithRegularFileAsPublic', true, true];
    }

    public function testAppWithoutPublicDirectoryAndPublishedAssetsWritesNothing(): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $privateFilesystem = new Filesystem(new InMemoryFilesystemAdapter());

        $cacheInvalidator = $this->createMock(CacheInvalidator::class);
        $cacheInvalidator->expects($this->never())->method('invalidate');

        $service = new AssetService(
            $filesystem,
            $privateFilesystem,
            $this->createMock(KernelInterface::class),
            $this->createMock(KernelPluginLoader::class),
            $cacheInvalidator,
            new StaticSourceResolver([
                'AssetDemo' => new ThemeFilesystem(__DIR__ . '/_fixtures/AppWithoutPublicFiles'),
            ]),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []]),
        );

        $service->copyAssetsFromApp('AssetDemo', '');

        static::assertFalse($privateFilesystem->fileExists('asset-manifest.json'));
        static::assertSame([], $filesystem->listContents('', true)->toArray());
    }

    public function testAppAssetsIncludeExtensionsAllowedByTheShop(): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $privateFilesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $service = new AssetService(
            $filesystem,
            $privateFilesystem,
            $this->createMock(KernelInterface::class),
            $this->createMock(KernelPluginLoader::class),
            $this->createMock(CacheInvalidator::class),
            new StaticSourceResolver([
                'AssetDemo' => new ThemeFilesystem(__DIR__ . '/_fixtures/AppWithExecutableFiles'),
            ]),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []]),
            appAssetFileFilter: new AppAssetFileFilter(['html', 'jpg']),
        );

        $service->copyAssetsFromApp('AssetDemo', '');

        $publishedManifest = json_decode($privateFilesystem->read('asset-manifest.json'), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame(['.vite/build-meta.json', 'page.html', 'styles.css'], array_keys($publishedManifest['assetdemo']));
        static::assertFalse($filesystem->fileExists('bundles/assetdemo/page.php.html'));
        static::assertFalse($filesystem->fileExists('bundles/assetdemo/image.PHP.jpg'));
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function unsafeAssetManifestProvider(): iterable
    {
        yield 'existing manifest' => [true, false];
        yield 'missing manifest' => [false, false];
        yield 'forced publication' => [true, true];
    }

    public function testTrustedBundleAssetsAreNotFiltered(): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $kernel = $this->createMock(KernelInterface::class);
        $extension = $this->createMock(BundleInterface::class);
        $extension->method('getName')->willReturn('TrustedBundle');
        $extension->method('getPath')->willReturn(__DIR__ . '/_fixtures/AppWithExecutableFiles');
        $kernel->method('getBundle')->willReturn($extension);

        $service = new AssetService(
            $filesystem,
            new Filesystem(new InMemoryFilesystemAdapter()),
            $kernel,
            $this->createMock(KernelPluginLoader::class),
            $this->createMock(CacheInvalidator::class),
            new StaticSourceResolver(),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []]),
        );

        $service->copyAssetsFromBundle('TrustedBundle');

        static::assertTrue($filesystem->fileExists('bundles/trusted/app_code.php'));
        static::assertTrue($filesystem->fileExists('bundles/trusted/.htaccess'));
    }

    /**
     * @return array<string, array{manifest: array<string, string>, expectedWrites: array<string, string>, expectedDeletes: array<string>}>
     */
    public static function adminFilesProvider(): array
    {
        return [
            'destination-empty' => [
                'manifest' => [],
                'expectedWrites' => [
                    'bundles/administration/static/js/app.js' => 'AdminBundle/Resources/public/static/js/app.js',
                    'bundles/administration/one.js' => 'AdminBundle/Resources/public/one.js',
                    'bundles/administration/two.js' => 'AdminBundle/Resources/public/two.js',
                    'bundles/administration/three.js' => 'AdminBundle/Resources/public/three.js',
                ],
                'expectedDeletes' => [],
            ],
            'destination-nothing-changed' => [
                'manifest' => [
                    'static/js/app.js' => '9b88085012a490e232336863bf269917',
                    'one.js' => '9b88085012a490e232336863bf269917',
                    'two.js' => '9b88085012a490e232336863bf269917',
                    'three.js' => '9b88085012a490e232336863bf269917',
                ],
                'expectedWrites' => [],
                'expectedDeletes' => [],
            ],
            'destination-new-and-removed' => [
                'manifest' => [
                    'static/js/app.js' => '9b88085012a490e232336863bf269917',
                    'one.js' => '9b88085012a490e232336863bf269917',
                    'two.js' => '9b88085012a490e232336863bf269917',
                    'four.js' => '9b88085012a490e232336863bf269917',
                ],
                'expectedWrites' => [
                    'bundles/administration/three.js' => 'AdminBundle/Resources/public/three.js',
                ],
                'expectedDeletes' => [
                    'bundles/administration/four.js',
                ],
            ],
            'destination-content-changed' => [
                'manifest' => [
                    'static/js/app.js' => '9b88085012a490e232336863bf269917',
                    'one.js' => 'xxx9b88085012a490e232336863bf269917', // incorrect hash to simulate content change
                    'two.js' => 'xxx9b88085012a490e232336863bf269917', // incorrect hash to simulate content change
                    'three.js' => '9b88085012a490e232336863bf269917',
                ],
                'expectedWrites' => [
                    'bundles/administration/one.js' => 'AdminBundle/Resources/public/one.js',
                    'bundles/administration/two.js' => 'AdminBundle/Resources/public/two.js',
                ],
                'expectedDeletes' => [],
            ],
        ];
    }

    /**
     * @param array<string, string> $manifest
     * @param array<string, string> $expectedWrites
     * @param array<string> $expectedDeletes
     */
    #[DataProvider('adminFilesProvider')]
    public function testCopyAssetsFromAdminBundle(array $manifest, array $expectedWrites, array $expectedDeletes): void
    {
        ksort($manifest);
        $bundle = new Administration();

        $kernel = $this->createMock(KernelInterface::class);
        $kernel
            ->method('getBundle')
            ->with('AdministrationBundle')
            ->willReturn($bundle);

        $filesystem = $this->createMock(FilesystemOperator::class);
        $privateFilesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $assetService = new AssetService(
            $filesystem,
            $privateFilesystem,
            $kernel,
            new StaticKernelPluginLoader($this->createMock(ClassLoader::class)),
            $this->createMock(CacheInvalidator::class),
            new StaticSourceResolver(),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []])
        );

        $privateFilesystem->write('asset-manifest.json', (string) json_encode(['administration' => $manifest], \JSON_PRETTY_PRINT));

        $filesystem
            ->expects($this->exactly(\count($expectedWrites)))
            ->method('writeStream')
            ->willReturnCallback(function (string $path, $stream) use ($expectedWrites) {
                static::assertIsResource($stream);
                $meta = stream_get_meta_data($stream);

                $local = $expectedWrites[$path];
                unset($expectedWrites[$path]);

                static::assertSame(__DIR__ . '/../_fixtures/' . $local, $meta['uri'] ?? '');

                return true;
            });

        $filesystem
            ->expects($this->exactly(\count($expectedDeletes)))
            ->method('delete')
            ->with(static::callback(function (string $path) use ($expectedDeletes) {
                return $path === array_pop($expectedDeletes);
            }));

        $expectedManifestFiles = [
            'one.js' => '9b88085012a490e232336863bf269917',
            'static/js/app.js' => '9b88085012a490e232336863bf269917',
            'three.js' => '9b88085012a490e232336863bf269917',
            'two.js' => '9b88085012a490e232336863bf269917',
        ];
        ksort($expectedManifestFiles);

        $assetService->copyAssetsFromBundle('AdministrationBundle');

        static::assertSame(
            json_encode(['administration' => $expectedManifestFiles], \JSON_PRETTY_PRINT),
            $privateFilesystem->read('asset-manifest.json')
        );
    }

    public function testCopyDoesNotWriteManifestForLocalFilesystems(): void
    {
        $filesystem = new Filesystem(new MemoryFilesystemAdapter());

        $mockFs = $this->createMock(FilesystemOperator::class);
        $mockFs
            ->expects($this->never())
            ->method('write');

        $mockFs
            ->expects($this->never())
            ->method('read');

        $assetService = new AssetService(
            $filesystem,
            $mockFs,
            $this->createMock(KernelInterface::class),
            $this->createMock(KernelPluginLoader::class),
            $this->createMock(CacheInvalidator::class),
            new StaticSourceResolver([
                'ExampleBundle' => new ThemeFilesystem(__DIR__ . '/../_fixtures/ExampleBundle'),
            ]),
            new ParameterBag(['shopware.filesystem.asset.type' => 'local', 'shopware.filesystem.asset.config' => []]),
            appAssetFileFilter: new AppAssetFileFilter(['txt'])
        );

        $assetService->copyAssetsFromApp('ExampleBundle', __DIR__ . '/_fixtures/ExampleBundle');

        static::assertTrue($filesystem->has('bundles/example'));
        static::assertTrue($filesystem->has('bundles/example/test.txt'));
        static::assertSame('TEST', trim($filesystem->read('bundles/example/test.txt')));
    }

    public function testCopyPerformsFullCopyWithForceFlag(): void
    {
        $bundle = new Administration();

        $kernel = $this->createMock(KernelInterface::class);
        $kernel
            ->method('getBundle')
            ->with('AdministrationBundle')
            ->willReturn($bundle);

        $filesystem = $this->createMock(FilesystemOperator::class);

        $filesystem
            ->expects($this->never())
            ->method('read');

        $expectedWrites = [
            'bundles/administration/static/js/app.js' => 'AdminBundle/Resources/public/static/js/app.js',
            'bundles/administration/one.js' => 'AdminBundle/Resources/public/one.js',
            'bundles/administration/two.js' => 'AdminBundle/Resources/public/two.js',
            'bundles/administration/three.js' => 'AdminBundle/Resources/public/three.js',
            'bundles/example/test.txt' => 'ExampleBundle/Resources/public/test.txt',
        ];

        $filesystem
            ->expects($this->exactly(\count($expectedWrites)))
            ->method('writeStream')
            ->willReturnCallback(function (string $path, $stream) use ($expectedWrites) {
                static::assertIsResource($stream);
                $meta = stream_get_meta_data($stream);

                $local = $expectedWrites[$path];
                unset($expectedWrites[$path]);

                static::assertSame(
                    realpath(__DIR__ . '/../_fixtures/' . $local),
                    isset($meta['uri']) ? realpath($meta['uri']) : ''
                );

                return true;
            });

        $privateFilesystem = new Filesystem(new InMemoryFilesystemAdapter());

        $assetService = new AssetService(
            $filesystem,
            $privateFilesystem,
            $kernel,
            $this->createMock(KernelPluginLoader::class),
            $this->createMock(CacheInvalidator::class),
            new StaticSourceResolver([
                'ExampleBundle' => new ThemeFilesystem(__DIR__ . '/../_fixtures/ExampleBundle'),
            ]),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []]),
            appAssetFileFilter: new AppAssetFileFilter(['txt'])
        );

        $assetService->copyAssetsFromBundle('AdministrationBundle', true);
        $assetService->copyAssetsFromApp('ExampleBundle', __DIR__ . '/_fixtures/ExampleBundle', true);

        $expectedManifestFiles = [
            'administration' => [
                'one.js' => '9b88085012a490e232336863bf269917',
                'static/js/app.js' => '9b88085012a490e232336863bf269917',
                'three.js' => '9b88085012a490e232336863bf269917',
                'two.js' => '9b88085012a490e232336863bf269917',
            ],
            'examplebundle' => [
                'test.txt' => '9b88085012a490e232336863bf269917',
            ],
        ];

        ksort($expectedManifestFiles);

        static::assertSame(
            json_encode($expectedManifestFiles, \JSON_PRETTY_PRINT),
            $privateFilesystem->read('asset-manifest.json')
        );
    }

    private function getBundle(): ExampleBundle
    {
        return new ExampleBundle(true, __DIR__ . '/_fixtures/ExampleBundle');
    }
}

/**
 * @internal
 */
class Administration extends ShopwareAdministration
{
    public function getPath(): string
    {
        return __DIR__ . '/../_fixtures/AdminBundle';
    }
}
