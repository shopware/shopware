<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Plugin\Util;

use Composer\Autoload\ClassLoader;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\Visibility;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Administration\Administration as ShopwareAdministration;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\Asset\AssetService;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Adapter\Filesystem\Plugin\CopyBatchInput;
use Shopware\Core\Framework\Adapter\Filesystem\Plugin\WriteBatchInterface;
use Shopware\Core\Framework\App\AppAssetFileFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Event\AssetUploadEvent;
use Shopware\Core\Framework\Plugin\Exception\PluginNotFoundException;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\KernelPluginLoader;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\StaticKernelPluginLoader;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Util\Filesystem as ThemeFilesystem;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\App\StaticSourceResolver;
use Shopware\Core\Test\Stub\Framework\Util\StaticFilesystem;
use Shopware\Tests\Unit\Core\Framework\App\Manifest\ManifestFixture;
use Shopware\Tests\Unit\Core\Framework\Plugin\_fixtures\ExampleBundle\ExampleBundle;
use Shopware\Tests\Unit\Core\Framework\Plugin\_fixtures\ExampleBundle\FeatureA\FeatureA;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 */
#[Package('framework')]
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

        $assetService = $this->createAssetService($this->createFilesystem(), kernel: $kernelMock);

        $this->expectException(PluginNotFoundException::class);
        $assetService->copyAssetsFromBundle('bundleName');
    }

    public function testCopyAssetsFromBundlePlugin(): void
    {
        $filesystem = $this->createFilesystem();

        $cacheInvalidator = $this->createMock(CacheInvalidator::class);
        $cacheInvalidator->expects($this->exactly(2))->method('invalidate');

        $assetService = $this->createAssetService($filesystem, cacheInvalidator: $cacheInvalidator);

        $assetService->copyAssetsFromBundle('ExampleBundle');

        static::assertTrue($filesystem->has('bundles/example'));
        static::assertTrue($filesystem->has('bundles/example/test.txt'));
        static::assertSame('TEST', trim($filesystem->read('bundles/example/test.txt')));
        static::assertTrue($filesystem->has('bundles/featurea'));
    }

    public function testCopyAssetsFromBundlePluginWithoutInvalidation(): void
    {
        $this->setEnvVars(['SHOPWARE_SKIP_ASSET_INSTALL_CACHE_INVALIDATION' => '1']);

        $filesystem = $this->createFilesystem();

        $cacheInvalidator = $this->createMock(CacheInvalidator::class);
        $cacheInvalidator->expects($this->never())->method('invalidate');

        $assetService = $this->createAssetService($filesystem, cacheInvalidator: $cacheInvalidator);

        $assetService->copyAssetsFromBundle('ExampleBundle');

        static::assertTrue($filesystem->has('bundles/example'));
        static::assertTrue($filesystem->has('bundles/example/test.txt'));
        static::assertSame('TEST', trim($filesystem->read('bundles/example/test.txt')));
        static::assertTrue($filesystem->has('bundles/featurea'));
    }

    public function testCopyAssetsUsesTopLevelAssetFilesystemVisibility(): void
    {
        $adapter = new CapturingWriteBatchAdapter();
        $filesystem = new Filesystem($adapter);

        $assetService = $this->createAssetService(
            $filesystem,
            parameterBag: new ParameterBag([
                'shopware.filesystem.asset.type' => 's3',
                'shopware.filesystem.asset.visibility' => Visibility::PRIVATE,
                'shopware.filesystem.asset.config' => [
                    'visibility' => Visibility::PUBLIC,
                ],
            ])
        );

        $assetService->copyAssetsFromBundle('ExampleBundle');

        static::assertNotCount(0, $adapter->visibilities);
        static::assertSame([Visibility::PRIVATE], array_values(array_unique($adapter->visibilities)));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testCopyAssetsUsesDeprecatedAssetFilesystemConfigVisibilityBeforeNextMajor(): void
    {
        $adapter = new CapturingWriteBatchAdapter();
        $filesystem = new Filesystem($adapter);

        $assetService = $this->createAssetService(
            $filesystem,
            parameterBag: new ParameterBag([
                'shopware.filesystem.asset.type' => 's3',
                'shopware.filesystem.asset.visibility' => Visibility::PUBLIC,
                'shopware.filesystem.asset.config' => [
                    'visibility' => Visibility::PRIVATE,
                ],
            ])
        );

        $assetService->copyAssetsFromBundle('ExampleBundle');

        static::assertNotCount(0, $adapter->visibilities);
        static::assertSame([Visibility::PRIVATE], array_values(array_unique($adapter->visibilities)));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testCopyAssetsUsesTopLevelAssetFilesystemVisibilityWhenDeprecatedConfigVisibilityIsUnset(): void
    {
        $adapter = new CapturingWriteBatchAdapter();
        $filesystem = new Filesystem($adapter);

        $assetService = $this->createAssetService(
            $filesystem,
            parameterBag: new ParameterBag([
                'shopware.filesystem.asset.type' => 's3',
                'shopware.filesystem.asset.visibility' => Visibility::PRIVATE,
                'shopware.filesystem.asset.config' => [],
            ])
        );

        $assetService->copyAssetsFromBundle('ExampleBundle');

        static::assertNotCount(0, $adapter->visibilities);
        static::assertSame([Visibility::PRIVATE], array_values(array_unique($adapter->visibilities)));
    }

    public function testCopyAssetsFallsBackToPublicAssetFilesystemVisibility(): void
    {
        $adapter = new CapturingWriteBatchAdapter();
        $filesystem = new Filesystem($adapter);

        $assetService = $this->createAssetService(
            $filesystem,
            parameterBag: new ParameterBag([
                'shopware.filesystem.asset.type' => 's3',
                'shopware.filesystem.asset.config' => [],
            ])
        );

        $assetService->copyAssetsFromBundle('ExampleBundle');

        static::assertNotCount(0, $adapter->visibilities);
        static::assertSame([Visibility::PUBLIC], array_values(array_unique($adapter->visibilities)));
    }

    public function testCopyAssetsFromBundlePluginInactivePlugin(): void
    {
        $filesystem = $this->createFilesystem();

        $classLoader = static::createStub(ClassLoader::class);
        $classLoader->method('findFile')->willReturn(__FILE__);
        $pluginLoader = new StaticKernelPluginLoader(
            $classLoader,
            null,
            [
                [
                    'name' => 'ExampleBundle',
                    'version' => '1.0.0',
                    'baseClass' => ExampleBundle::class,
                    'path' => __DIR__ . '/_fixtures/ExampleBundle',
                    'active' => true,
                    'managedByComposer' => false,
                    'composerName' => 'Swag\ExampleBundle',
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
            ->expects($this->atLeastOnce())
            ->method('getBundle')
            ->willThrowException(new \InvalidArgumentException('foo'));

        $assetService = $this->createAssetService($filesystem, kernel: $kernel, pluginLoader: $pluginLoader);

        $assetService->copyAssetsFromBundle(ExampleBundle::class);

        static::assertTrue($filesystem->has('bundles/example'));
        static::assertTrue($filesystem->has('bundles/example/test.txt'));
        static::assertSame('TEST', trim($filesystem->read('bundles/example/test.txt')));
    }

    public function testBundleDeletion(): void
    {
        $filesystem = $this->createFilesystem();
        $assetService = $this->createAssetService($filesystem);

        $filesystem->write('bundles/example/test.txt', 'TEST');
        $filesystem->write('bundles/featurea/test.txt', 'TEST');

        $assetService->removeAssetsOfBundle('ExampleBundle');

        static::assertFalse($filesystem->has('bundles/example'));
        static::assertFalse($filesystem->has('bundles/example/test.txt'));
        static::assertFalse($filesystem->has('bundles/featurea'));
    }

    public function testRemoveAssetsOfBundleThrowsException(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel
            ->expects($this->atLeastOnce())
            ->method('getBundle')
            ->with('ExampleBundle')
            ->willThrowException(new \InvalidArgumentException());

        $assetFilesystem = $this->createMock(Filesystem::class);
        $assetFilesystem->expects($this->once())->method('deleteDirectory');

        $assetService = $this->createAssetService($assetFilesystem, $this->createFilesystem(), $kernel);

        $assetService->removeAssetsOfBundle('ExampleBundle');
    }

    public function testCopyAssetsClosesStreamItself(): void
    {
        $adapter = static::createStub(FilesystemAdapter::class);
        $adapter->method('writeStream')
            ->willReturnCallback(static function (string $path, $stream): bool {
                static::assertIsResource($stream);
                // Some flysystem adapters automatically close the stream e.g. google adapter
                fclose($stream);

                return true;
            });
        $adapter->method('read')->willReturn(json_encode([], \JSON_THROW_ON_ERROR));

        $assetService = $this->createAssetService(new Filesystem($adapter));

        $assetService->copyAssetsFromBundle('ExampleBundle');
    }

    public function testCopyAssetsWithoutApp(): void
    {
        $filesystem = $this->createFilesystem();
        $assetService = $this->createAssetService(
            $filesystem,
            staticSourceResolver: new StaticSourceResolver([
                'TestApp' => new StaticFilesystem(),
            ]),
        );

        $assetService->copyAssetsFromApp('TestApp', __DIR__ . '/foo');

        static::assertCount(0, $filesystem->listContents('bundles')->toArray());
    }

    public function testCopyAssetsWithApp(): void
    {
        $filesystem = $this->createFilesystem();
        $assetService = $this->createAssetService(
            $filesystem,
            staticSourceResolver: new StaticSourceResolver([
                'ExampleBundle' => new ThemeFilesystem(__DIR__ . '/../_fixtures/ExampleBundle'),
            ]),
        );

        $assetService->copyAssetsFromApp('ExampleBundle', __DIR__ . '/_fixtures/ExampleBundle');

        static::assertTrue($filesystem->has('bundles/example'));
        static::assertTrue($filesystem->has('bundles/example/test.txt'));
        static::assertSame('TEST', trim($filesystem->read('bundles/example/test.txt')));
    }

    #[DataProvider('unsafeAssetManifestProvider')]
    public function testAppAssetsExcludeUnsafeFilesAndRemovePreviousCopies(bool $hasManifest, bool $force): void
    {
        $filesystem = $this->createFilesystem();
        $privateFilesystem = $this->createFilesystem();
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
        $service = $this->createAssetService(
            $filesystem,
            $privateFilesystem,
            staticSourceResolver: new StaticSourceResolver([
                'AssetDemo' => new ThemeFilesystem(__DIR__ . '/_fixtures/AppWithExecutableFiles'),
            ]),
            logger: new Logger('app-assets', [$log]),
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
        $filesystem = $this->createFilesystem();
        $privateFilesystem = $this->createFilesystem();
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

        $this->createAssetService(
            $filesystem,
            $privateFilesystem,
            cacheInvalidator: $cacheInvalidator,
            staticSourceResolver: new StaticSourceResolver([
                'AssetDemo' => new ThemeFilesystem(__DIR__ . '/_fixtures/' . $fixture),
            ]),
        )->copyAssetsFromApp('AssetDemo', '', $force);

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
        $filesystem = $this->createFilesystem();
        $privateFilesystem = $this->createFilesystem();

        $cacheInvalidator = $this->createMock(CacheInvalidator::class);
        $cacheInvalidator->expects($this->never())->method('invalidate');

        $this->createAssetService(
            $filesystem,
            $privateFilesystem,
            cacheInvalidator: $cacheInvalidator,
            staticSourceResolver: new StaticSourceResolver([
                'AssetDemo' => new ThemeFilesystem(__DIR__ . '/_fixtures/AppWithoutPublicFiles'),
            ]),
        )->copyAssetsFromApp('AssetDemo', '');

        static::assertFalse($privateFilesystem->fileExists('asset-manifest.json'));
        static::assertSame([], $filesystem->listContents('', true)->toArray());
    }

    public function testAppAssetsIncludeExtensionsAllowedByTheShop(): void
    {
        $filesystem = $this->createFilesystem();
        $privateFilesystem = $this->createFilesystem();
        $service = $this->createAssetService(
            $filesystem,
            $privateFilesystem,
            staticSourceResolver: new StaticSourceResolver([
                'AssetDemo' => new ThemeFilesystem(__DIR__ . '/_fixtures/AppWithExecutableFiles'),
            ]),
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
        $filesystem = $this->createFilesystem();
        $kernel = static::createStub(KernelInterface::class);
        $extension = static::createStub(BundleInterface::class);
        $extension->method('getName')->willReturn('TrustedBundle');
        $extension->method('getPath')->willReturn(__DIR__ . '/_fixtures/AppWithExecutableFiles');
        $kernel->method('getBundle')->willReturn($extension);

        $this->createAssetService($filesystem, kernel: $kernel)->copyAssetsFromBundle('TrustedBundle');

        static::assertTrue($filesystem->fileExists('bundles/trusted/app_code.php'));
        static::assertTrue($filesystem->fileExists('bundles/trusted/.htaccess'));
    }

    /**
     * @return iterable<string, array{manifest: array<string, string>, expectedWrites: array<string, string>, expectedDeletes: array<string>}>
     */
    public static function adminFilesProvider(): iterable
    {
        yield 'destination-empty' => [
            'manifest' => [],
            'expectedWrites' => [
                'bundles/administration/static/js/app.js' => 'AdminBundle/Resources/public/static/js/app.js',
                'bundles/administration/one.js' => 'AdminBundle/Resources/public/one.js',
                'bundles/administration/two.js' => 'AdminBundle/Resources/public/two.js',
                'bundles/administration/three.js' => 'AdminBundle/Resources/public/three.js',
            ],
            'expectedDeletes' => [],
        ];
        yield 'destination-nothing-changed' => [
            'manifest' => [
                'static/js/app.js' => '9b88085012a490e232336863bf269917',
                'one.js' => '9b88085012a490e232336863bf269917',
                'two.js' => '9b88085012a490e232336863bf269917',
                'three.js' => '9b88085012a490e232336863bf269917',
            ],
            'expectedWrites' => [],
            'expectedDeletes' => [],
        ];
        yield 'destination-new-and-removed' => [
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
        ];
        yield 'destination-content-changed' => [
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
        $kernel = $this->createMock(KernelInterface::class);
        $kernel
            ->expects($this->atLeastOnce())
            ->method('getBundle')
            ->with('AdministrationBundle')
            ->willReturn(new Administration());

        $filesystem = $this->createMock(FilesystemOperator::class);
        $privateFilesystem = $this->createFilesystem();
        $assetService = $this->createAssetService($filesystem, $privateFilesystem, $kernel);

        $privateFilesystem->write('asset-manifest.json', json_encode(['administration' => $manifest], \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT));

        $filesystem
            ->expects($this->exactly(\count($expectedWrites)))
            ->method('writeStream')
            ->willReturnCallback(static function (string $path, $stream) use ($expectedWrites): bool {
                static::assertIsResource($stream);
                $meta = stream_get_meta_data($stream);

                $local = $expectedWrites[$path];
                unset($expectedWrites[$path]);

                static::assertSame(Path::join(__DIR__, '/../_fixtures/', $local), $meta['uri'] ?? '');

                return true;
            });

        $filesystem
            ->expects($this->exactly(\count($expectedDeletes)))
            ->method('delete')
            ->with(static::callback(static function (string $path) use ($expectedDeletes): bool {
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
            json_encode(['administration' => $expectedManifestFiles], \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT),
            $privateFilesystem->read('asset-manifest.json')
        );
    }

    public function testCopyDoesNotWriteManifestForLocalFilesystems(): void
    {
        $filesystem = $this->createFilesystem();

        $mockFs = $this->createMock(FilesystemOperator::class);
        $mockFs
            ->expects($this->never())
            ->method('write');

        $mockFs
            ->expects($this->never())
            ->method('read');

        $assetService = $this->createAssetService(
            $filesystem,
            $mockFs,
            staticSourceResolver: new StaticSourceResolver([
                'ExampleBundle' => new ThemeFilesystem(__DIR__ . '/../_fixtures/ExampleBundle'),
            ]),
            parameterBag: new ParameterBag([
                'shopware.filesystem.asset.type' => 'local',
                'shopware.filesystem.asset.visibility' => Visibility::PUBLIC,
                'shopware.filesystem.asset.config' => [],
            ])
        );

        $assetService->copyAssetsFromApp('ExampleBundle', __DIR__ . '/_fixtures/ExampleBundle');

        static::assertTrue($filesystem->has('bundles/example'));
        static::assertTrue($filesystem->has('bundles/example/test.txt'));
        static::assertSame('TEST', trim($filesystem->read('bundles/example/test.txt')));
    }

    public function testCopyPerformsFullCopyWithForceFlag(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel
            ->expects($this->atLeastOnce())
            ->method('getBundle')
            ->with('AdministrationBundle')
            ->willReturn(new Administration());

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
            ->willReturnCallback(static function (string $path, $stream) use ($expectedWrites): bool {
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

        $privateFilesystem = $this->createFilesystem();

        $assetService = $this->createAssetService(
            $filesystem,
            $privateFilesystem,
            $kernel,
            staticSourceResolver: new StaticSourceResolver([
                'ExampleBundle' => new ThemeFilesystem(__DIR__ . '/../_fixtures/ExampleBundle'),
            ])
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
            json_encode($expectedManifestFiles, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT),
            $privateFilesystem->read('asset-manifest.json')
        );
    }

    #[DataProvider('missingManifestProvider')]
    public function testCopyPreservesAssetsAfterDelayedDeletes(bool $force, bool $hasManifest): void
    {
        $adapter = new DelayedDeleteAdapter();
        $filesystem = new Filesystem($adapter);
        $privateFilesystem = $this->createFilesystem();
        $assetService = $this->createAssetService($filesystem, $privateFilesystem);

        if ($hasManifest) {
            $assetService->copyAssetsFromBundle('ExampleBundle');
            $adapter->completeDeletes();
        }

        $filesystem->write('bundles/example/test.txt', 'old content');
        $filesystem->write('bundles/example/nested/obsolete.js', 'obsolete');
        $filesystem->write('bundles/unrelated/keep.js', 'unrelated');

        $assetService->copyAssetsFromBundle('ExampleBundle', $force);
        $adapter->completeDeletes();

        static::assertTrue($filesystem->fileExists('bundles/example/test.txt'));
        static::assertSame('TEST', trim($filesystem->read('bundles/example/test.txt')));
        static::assertFalse($filesystem->fileExists('bundles/example/nested/obsolete.js'));
        static::assertSame('unrelated', $filesystem->read('bundles/unrelated/keep.js'));
        static::assertTrue($privateFilesystem->fileExists('asset-manifest.json'));
    }

    public function testCopyAfterDeactivationPreservesAssets(): void
    {
        $adapter = new DelayedDeleteAdapter();
        $filesystem = new Filesystem($adapter);
        $assetService = $this->createAssetService($filesystem, $this->createFilesystem());

        $assetService->copyAssetsFromBundle('ExampleBundle');
        $assetService->removeAssetsOfBundle('ExampleBundle', false);
        $assetService->copyAssetsFromBundle('ExampleBundle');
        $adapter->completeDeletes();

        static::assertTrue($filesystem->fileExists('bundles/example/test.txt'));
        static::assertSame('TEST', trim($filesystem->read('bundles/example/test.txt')));
    }

    public static function missingManifestProvider(): iterable
    {
        yield 'forced copy with an existing manifest' => [true, true];
        yield 'forced copy without a manifest' => [true, false];
        yield 'normal copy without a manifest' => [false, false];
    }

    #[DataProvider('namesWithoutOwnAssetDirectoryProvider')]
    public function testCopyAssetsFromAppRejectsNameWithoutOwnAssetDirectory(string $appName): void
    {
        $assetService = $this->createAssetService($this->createFilesystem());

        $this->expectExceptionObject(AdapterException::invalidAssetDirectory($appName));

        $assetService->copyAssetsFromApp($appName, '');
    }

    #[DataProvider('namesWithoutOwnAssetDirectoryProvider')]
    public function testRemoveAssetsDeletesNothingForNameWithoutOwnAssetDirectory(string $name): void
    {
        $filesystem = $this->createFilesystem();
        $filesystem->write('index.php', 'shop');
        $filesystem->write('bundles/other/other.js', 'other');
        $assetService = $this->createAssetService($filesystem);

        $assetService->removeAssetsOfApp($name, []);
        $assetService->removeAssets($name);

        static::assertSame('shop', $filesystem->read('index.php'));
        static::assertSame('other', $filesystem->read('bundles/other/other.js'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesWithoutOwnAssetDirectoryProvider(): iterable
    {
        yield 'parent directory with bundle suffix' => ['..Bundle'];
        yield 'parent directory' => ['..'];
        yield 'current directory' => ['.'];
        yield 'bundle suffix only' => ['Bundle'];
        yield 'slash' => ['Test/../..Bundle'];
        yield 'backslash' => ['Test\\..\\..Bundle'];
        yield 'hidden directory' => ['.htaccessBundle'];
        yield 'zero-width space' => ["Test\u{200B}Bundle"];
        yield 'invalid UTF-8' => ["Test\xC3Bundle"];
    }

    public function testCopyAssetsRejectsAPathOutsideTheBundleDirectoryThatAnUploadListenerAdds(): void
    {
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(AssetUploadEvent::class, static function (AssetUploadEvent $event): void {
            $event->filesToUpload[] = '..\\escaped.js';
        });
        $assetService = $this->createAssetService($this->createFilesystem(), eventDispatcher: $eventDispatcher);

        $this->expectExceptionObject(AdapterException::invalidAssetPath('bundles/featurea', '..\\escaped.js'));

        $assetService->copyAssets(new FeatureA());
    }

    public function testCopyAssetsFromAppDoesNotDeleteAManifestFileOutsideTheAssetDirectory(): void
    {
        $filesystem = $this->createFilesystem();
        $filesystem->write('index.php', 'shop');
        $privateFilesystem = $this->createFilesystem();
        $privateFilesystem->write('asset-manifest.json', json_encode(['examplebundle' => ['..\\..\\index.php' => 'hash']], \JSON_THROW_ON_ERROR));
        $assetService = $this->createAssetService(
            $filesystem,
            $privateFilesystem,
            staticSourceResolver: new StaticSourceResolver(['ExampleBundle' => new ThemeFilesystem(__DIR__ . '/../_fixtures/ExampleBundle')]),
        );

        $assetService->copyAssetsFromApp('ExampleBundle', __DIR__ . '/../_fixtures/ExampleBundle');

        static::assertSame('shop', $filesystem->read('index.php'));
        static::assertTrue($filesystem->fileExists('bundles/example/test.txt'));
    }

    public function testCopyAssetsFromAppRejectsTheAssetDirectoryOfAKernelBundle(): void
    {
        $kernel = static::createStub(KernelInterface::class);
        $kernel->method('getBundles')->willReturn(['FrameworkBundle' => new FrameworkBundle()]);
        $assetService = $this->createAssetService($this->createFilesystem(), kernel: $kernel);

        $this->expectExceptionObject(AdapterException::assetDirectoryInUse('Framework', 'FrameworkBundle'));

        $assetService->copyAssetsFromApp('Framework', '');
    }

    public function testCopyAssetsFromAppWithoutPublicDirectoryKeepsTheAssetDirectoryOfAKernelBundle(): void
    {
        $kernel = static::createStub(KernelInterface::class);
        $kernel->method('getBundles')->willReturn(['FrameworkBundle' => new FrameworkBundle()]);
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('directoryExists')->willReturn(true);
        $filesystem->expects($this->never())->method('deleteDirectory');
        $assetService = $this->createAssetService(
            $filesystem,
            $this->createFilesystem(),
            kernel: $kernel,
            staticSourceResolver: new StaticSourceResolver(['Framework' => new ThemeFilesystem(__DIR__ . '/_fixtures/AppWithoutPublicFiles')]),
        );

        $this->expectExceptionObject(AdapterException::assetDirectoryInUse('Framework', 'FrameworkBundle'));

        $assetService->copyAssetsFromApp('Framework', '');
    }

    public function testCopyAssetsFromAppRejectsTheAssetDirectoryOfAnInactivePlugin(): void
    {
        $assetService = $this->createAssetService(
            $this->createFilesystem(),
            pluginLoader: $this->createPluginLoader(active: false),
        );

        $this->expectExceptionObject(AdapterException::assetDirectoryInUse('Example', 'ExampleBundle'));

        $assetService->copyAssetsFromApp('Example', '');
    }

    public function testCopyAssetsFromAppIgnoresTheBundlesOfAnInactivePlugin(): void
    {
        $filesystem = $this->createFilesystem();
        $assetService = $this->createAssetService(
            $filesystem,
            pluginLoader: $this->createPluginLoader(active: false),
            staticSourceResolver: new StaticSourceResolver(['FeatureA' => new ThemeFilesystem(__DIR__ . '/../_fixtures/ExampleBundle')]),
        );

        $assetService->copyAssetsFromApp('FeatureA', __DIR__ . '/../_fixtures/ExampleBundle');

        static::assertTrue($filesystem->fileExists('bundles/featurea/test.txt'));
    }

    public function testCopyAssetsFromAppRejectsTheAssetDirectoryOfTheInstaller(): void
    {
        $assetService = $this->createAssetService($this->createFilesystem());

        $this->expectExceptionObject(AdapterException::assetDirectoryInUse('InstallerBundle', 'Installer'));

        $assetService->copyAssetsFromApp('InstallerBundle', '');
    }

    public function testAnAppWithItsOwnAssetDirectoryIsAcceptedAndPublished(): void
    {
        $filesystem = $this->createFilesystem();
        $kernel = static::createStub(KernelInterface::class);
        $kernel->method('getBundles')->willReturn(['FrameworkBundle' => new FrameworkBundle()]);
        $assetService = $this->createAssetService(
            $filesystem,
            kernel: $kernel,
            pluginLoader: $this->createPluginLoader(active: true),
            staticSourceResolver: new StaticSourceResolver(['TestApp' => new ThemeFilesystem(__DIR__ . '/../_fixtures/ExampleBundle')]),
        );

        $assetService->validateAppAssetDirectory(ManifestFixture::empty()->withName('TestApp'), ['testapp', 'OtherApp']);
        $assetService->copyAssetsFromApp('TestApp', __DIR__ . '/../_fixtures/ExampleBundle');

        static::assertTrue($filesystem->fileExists('bundles/testapp/test.txt'));
    }

    #[DataProvider('appsSharingAnAssetDirectoryProvider')]
    public function testValidateAppAssetDirectoryRejectsTheAssetDirectoryOfAnotherApp(string $appName, string $installedAppName): void
    {
        $assetService = $this->createAssetService($this->createFilesystem());

        $this->expectExceptionObject(AdapterException::assetDirectoryInUse($appName, $installedAppName));

        $assetService->validateAppAssetDirectory(ManifestFixture::empty()->withName($appName), ['OtherApp', $installedAppName]);
    }

    #[DataProvider('appsSharingAnAssetDirectoryProvider')]
    public function testRemoveAssetsOfAppKeepsTheAssetDirectoryOfAnotherApp(string $appName, string $installedAppName): void
    {
        $filesystem = $this->createFilesystem();
        $filesystem->write('bundles/testapp/app.js', 'app');
        $assetService = $this->createAssetService($filesystem);

        $assetService->removeAssetsOfApp($appName, [$installedAppName]);

        static::assertSame('app', $filesystem->read('bundles/testapp/app.js'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function appsSharingAnAssetDirectoryProvider(): iterable
    {
        yield 'bundle suffix added to an installed app' => ['TestAppBundle', 'TestApp'];
        yield 'bundle suffix dropped from an installed app' => ['TestApp', 'TestAppBundle'];
    }

    public function testRemoveAssetsOfAppDeletesOnlyItsOwnDirectory(): void
    {
        $filesystem = $this->createFilesystem();
        $filesystem->write('index.php', 'shop');
        $filesystem->write('bundles/testapp/app.js', 'app');
        $filesystem->write('bundles/other/other.js', 'other');
        $assetService = $this->createAssetService($filesystem);

        $assetService->removeAssetsOfApp('TestApp', ['testapp', 'OtherApp']);

        static::assertFalse($filesystem->directoryExists('bundles/testapp'));
        static::assertSame('shop', $filesystem->read('index.php'));
        static::assertSame('other', $filesystem->read('bundles/other/other.js'));
    }

    public function testRemoveAssetsOfAppKeepsTheAssetDirectoryOfAPlugin(): void
    {
        $filesystem = $this->createFilesystem();
        $filesystem->write('bundles/example/test.txt', 'plugin');
        $assetService = $this->createAssetService($filesystem, pluginLoader: $this->createPluginLoader(active: true));

        $assetService->removeAssetsOfApp('Example', []);

        static::assertSame('plugin', $filesystem->read('bundles/example/test.txt'));
    }

    public function testRemoveAssetsOfAppKeepsTheAssetDirectoryOfTheInstaller(): void
    {
        $filesystem = $this->createFilesystem();
        $filesystem->write('bundles/installer/installer.js', 'installer');
        $assetService = $this->createAssetService($filesystem);

        $assetService->removeAssetsOfApp('Installer', []);

        static::assertSame('installer', $filesystem->read('bundles/installer/installer.js'));
    }

    private function createPluginLoader(bool $active): StaticKernelPluginLoader
    {
        $classLoader = static::createStub(ClassLoader::class);
        $classLoader->method('findFile')->willReturn(__FILE__);
        $pluginLoader = new StaticKernelPluginLoader(
            $classLoader,
            null,
            [
                [
                    'name' => 'ExampleBundle',
                    'version' => '1.0.0',
                    'baseClass' => ExampleBundle::class,
                    'path' => __DIR__ . '/_fixtures/ExampleBundle',
                    'active' => $active,
                    'managedByComposer' => false,
                    'composerName' => 'Swag\ExampleBundle',
                    'autoload' => [
                        'psr-4' => [
                            'ExampleBundle' => '',
                        ],
                    ],
                ],
            ]
        );
        $pluginLoader->initializePlugins(__DIR__);

        return $pluginLoader;
    }

    private function getBundle(): ExampleBundle
    {
        return new ExampleBundle(true, __DIR__ . '/_fixtures/ExampleBundle');
    }

    private function createAssetService(
        FilesystemOperator $assetFilesystem,
        ?FilesystemOperator $privateFilesystem = null,
        ?KernelInterface $kernel = null,
        ?CacheInvalidator $cacheInvalidator = null,
        ?KernelPluginLoader $pluginLoader = null,
        ?StaticSourceResolver $staticSourceResolver = null,
        ?ParameterBag $parameterBag = null,
        ?EventDispatcher $eventDispatcher = null,
        ?LoggerInterface $logger = null,
        ?AppAssetFileFilter $appAssetFileFilter = null,
    ): AssetService {
        if ($kernel === null) {
            $kernel = static::createStub(KernelInterface::class);
            $kernel->method('getBundle')
                ->willReturn($this->getBundle());
        }

        return new AssetService(
            $assetFilesystem,
            $privateFilesystem ?? $assetFilesystem,
            $kernel,
            $pluginLoader ?? new StaticKernelPluginLoader(static::createStub(ClassLoader::class)),
            $cacheInvalidator ?? static::createStub(CacheInvalidator::class),
            $staticSourceResolver ?? new StaticSourceResolver(),
            $parameterBag ?? new ParameterBag([
                'shopware.filesystem.asset.type' => 's3',
                'shopware.filesystem.asset.visibility' => Visibility::PUBLIC,
                'shopware.filesystem.asset.config' => [],
            ]),
            $eventDispatcher ?? new EventDispatcher(),
            $logger ?? new NullLogger(),
            $appAssetFileFilter ?? new AppAssetFileFilter(['txt']),
        );
    }

    private function createFilesystem(): Filesystem
    {
        return new Filesystem(new InMemoryFilesystemAdapter());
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

/**
 * @internal
 */
class CapturingWriteBatchAdapter extends InMemoryFilesystemAdapter implements WriteBatchInterface
{
    /**
     * @var list<string>
     */
    public array $visibilities = [];

    public function writeBatch(CopyBatchInput ...$files): void
    {
        foreach ($files as $file) {
            $this->visibilities[] = $file->visibility;

            $sourceFile = $file->getSourceFile();
            $content = \is_string($sourceFile) ? file_get_contents($sourceFile) : stream_get_contents($sourceFile);

            \assert(\is_string($content));

            foreach ($file->getTargetFiles() as $targetFile) {
                $this->write($targetFile, $content, new Config());
            }
        }
    }
}

/**
 * A storage backend that acknowledges deletions before applying them.
 *
 * @internal
 */
class DelayedDeleteAdapter extends InMemoryFilesystemAdapter
{
    /**
     * @var list<string>
     */
    private array $pendingDeletes = [];

    public function deleteDirectory(string $path): void
    {
        foreach ($this->listContents($path, true) as $item) {
            if ($item->isFile()) {
                $this->delete($item->path());
            }
        }
    }

    public function delete(string $path): void
    {
        $this->pendingDeletes[] = $path;
    }

    public function completeDeletes(): void
    {
        foreach ($this->pendingDeletes as $path) {
            parent::delete($path);
        }

        $this->pendingDeletes = [];
    }
}
