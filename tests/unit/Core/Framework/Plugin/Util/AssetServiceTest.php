<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Plugin\Util;

use Composer\Autoload\ClassLoader;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Administration\Administration as ShopwareAdministration;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Adapter\Filesystem\MemoryFilesystemAdapter;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\Plugin\Exception\PluginNotFoundException;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\KernelPluginLoader;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\StaticKernelPluginLoader;
use Shopware\Core\Framework\Plugin\Util\AssetService;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Util\Filesystem as ThemeFilesystem;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\App\StaticSourceResolver;
use Shopware\Core\Test\Stub\Framework\Util\StaticFilesystem;
use Shopware\Tests\Unit\Core\Framework\Plugin\_fixtures\ExampleBundle\ExampleBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 */
#[CoversClass(AssetService::class)]
class AssetServiceTest extends TestCase
{
    use EnvTestBehaviour;

    /**
     * @var list<string>
     */
    private array $appDirectories = [];

    protected function tearDown(): void
    {
        (new SymfonyFilesystem())->remove($this->appDirectories);
    }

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
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []])
        );

        $assetService->copyAssetsFromApp('ExampleBundle', __DIR__ . '/_fixtures/ExampleBundle');

        static::assertTrue($filesystem->has('bundles/example'));
        static::assertTrue($filesystem->has('bundles/example/test.txt'));
        static::assertSame('TEST', trim($filesystem->read('bundles/example/test.txt')));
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
            new ParameterBag(['shopware.filesystem.asset.type' => 'local', 'shopware.filesystem.asset.config' => []])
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
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []])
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

    #[DataProvider('namesWithoutOwnAssetDirectoryProvider')]
    public function testCopyAssetsFromAppRejectsNameWithoutOwnAssetDirectory(string $appName): void
    {
        $assetService = $this->createAssetService($this->createInMemoryFilesystem());

        $this->expectExceptionObject(AdapterException::invalidAssetDirectory($appName));

        $assetService->copyAssetsFromApp($appName, '');
    }

    #[DataProvider('assetFilesOutsideTheAssetDirectoryProvider')]
    public function testCopyAssetsFromAppRejectsAnAssetFileOutsideItsDirectory(string $file): void
    {
        $appDirectory = $this->createAppDirectory(['Resources/public/' . $file => 'escaped']);
        $assetService = $this->createAssetService(
            $this->createInMemoryFilesystem(),
            staticSourceResolver: new StaticSourceResolver(['TestApp' => new ThemeFilesystem($appDirectory)]),
        );

        $this->expectExceptionObject(AdapterException::invalidAssetPath('bundles/testapp', $file));

        $assetService->copyAssetsFromApp('TestApp', $appDirectory);
    }

    public function testCopyAssetsFromAppDoesNotDeleteAManifestFileOutsideTheAssetDirectory(): void
    {
        $filesystem = $this->createInMemoryFilesystem();
        $filesystem->write('index.php', 'shop');
        $privateFilesystem = $this->createInMemoryFilesystem();
        $privateFilesystem->write('asset-manifest.json', json_encode(['exampleapp' => ['..\\..\\index.php' => 'hash']], \JSON_THROW_ON_ERROR));
        $appDirectory = $this->createAppDirectory(['Resources/public/test.txt' => 'TEST']);
        $assetService = $this->createAssetService(
            $filesystem,
            $privateFilesystem,
            staticSourceResolver: new StaticSourceResolver(['ExampleApp' => new ThemeFilesystem($appDirectory)]),
        );

        $assetService->copyAssetsFromApp('ExampleApp', $appDirectory);

        static::assertSame('shop', $filesystem->read('index.php'));
        static::assertTrue($filesystem->fileExists('bundles/exampleapp/test.txt'));
    }

    public function testCopyAssetsFromAppRejectsTheAssetDirectoryOfAKernelBundle(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getBundles')->willReturn(['FrameworkBundle' => new FrameworkBundle()]);
        $assetService = $this->createAssetService($this->createInMemoryFilesystem(), kernel: $kernel);

        $this->expectExceptionObject(AdapterException::assetDirectoryInUse('Framework', 'FrameworkBundle'));

        $assetService->copyAssetsFromApp('Framework', '');
    }

    public function testCopyAssetsFromAppRejectsTheAssetDirectoryOfAnInactivePlugin(): void
    {
        $assetService = $this->createAssetService(
            $this->createInMemoryFilesystem(),
            pluginLoader: $this->createPluginLoader(active: false),
        );

        $this->expectExceptionObject(AdapterException::assetDirectoryInUse('Example', 'ExampleBundle'));

        $assetService->copyAssetsFromApp('Example', '');
    }

    public function testValidateAppAssetDirectoryIgnoresTheBundlesOfAnInactivePlugin(): void
    {
        $assetService = $this->createAssetService(
            $this->createInMemoryFilesystem(),
            pluginLoader: $this->createPluginLoader(active: false),
        );

        $assetService->validateAppAssetDirectory($this->createManifest('FeatureA'), []);

        $this->expectNotToPerformAssertions();
    }

    public function testCopyAssetsFromAppRejectsTheAssetDirectoryOfTheInstaller(): void
    {
        $assetService = $this->createAssetService($this->createInMemoryFilesystem());

        $this->expectExceptionObject(AdapterException::assetDirectoryInUse('InstallerBundle', 'Installer'));

        $assetService->copyAssetsFromApp('InstallerBundle', '');
    }

    public function testValidateAppAssetDirectoryAcceptsAnAppWithItsOwnDirectory(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getBundles')->willReturn(['FrameworkBundle' => new FrameworkBundle()]);
        $assetService = $this->createAssetService($this->createInMemoryFilesystem(), kernel: $kernel, pluginLoader: $this->createPluginLoader(active: true));

        $assetService->validateAppAssetDirectory($this->createManifest('TestApp'), ['testapp', 'OtherApp']);

        $this->expectNotToPerformAssertions();
    }

    #[DataProvider('appsSharingAnAssetDirectoryProvider')]
    public function testValidateAppAssetDirectoryRejectsTheAssetDirectoryOfAnotherApp(string $appName, string $installedAppName): void
    {
        $assetService = $this->createAssetService($this->createInMemoryFilesystem());

        $this->expectExceptionObject(AdapterException::assetDirectoryInUse($appName, $installedAppName));

        $assetService->validateAppAssetDirectory($this->createManifest($appName), ['OtherApp', $installedAppName]);
    }

    #[DataProvider('assetFilesOutsideTheAssetDirectoryProvider')]
    public function testValidateAppAssetDirectoryRejectsAnAssetFileOutsideItsDirectory(string $file): void
    {
        $appDirectory = $this->createAppDirectory(['Resources/public/' . $file => 'escaped']);
        $assetService = $this->createAssetService(
            $this->createInMemoryFilesystem(),
            staticSourceResolver: new StaticSourceResolver(['TestApp' => new ThemeFilesystem($appDirectory)]),
        );

        $this->expectExceptionObject(AdapterException::invalidAssetPath('bundles/testapp', $file));

        $assetService->validateAppAssetDirectory($this->createManifest('TestApp'), []);
    }

    public function testValidateAppAssetDirectoryAcceptsAssetFilesInsideItsDirectory(): void
    {
        $appDirectory = $this->createAppDirectory([
            'Resources/public/js/app.js' => 'app',
            'Resources/public/..app.js' => 'app',
            'Resources/public/.htaccess' => 'deny',
        ]);
        $assetService = $this->createAssetService(
            $this->createInMemoryFilesystem(),
            staticSourceResolver: new StaticSourceResolver(['TestApp' => new ThemeFilesystem($appDirectory)]),
        );

        $assetService->validateAppAssetDirectory($this->createManifest('TestApp'), []);

        $this->expectNotToPerformAssertions();
    }

    public function testRemoveAssetsOfAppDeletesOnlyItsOwnDirectory(): void
    {
        $filesystem = $this->createInMemoryFilesystem();
        $filesystem->write('index.php', 'shop');
        $filesystem->write('bundles/testapp/app.js', 'app');
        $filesystem->write('bundles/other/other.js', 'other');
        $assetService = $this->createAssetService($filesystem);

        $assetService->removeAssetsOfApp('TestApp', ['testapp', 'OtherApp']);

        static::assertFalse($filesystem->directoryExists('bundles/testapp'));
        static::assertSame('shop', $filesystem->read('index.php'));
        static::assertSame('other', $filesystem->read('bundles/other/other.js'));
    }

    #[DataProvider('appsSharingAnAssetDirectoryProvider')]
    public function testRemoveAssetsOfAppKeepsTheAssetDirectoryOfAnotherApp(string $appName, string $installedAppName): void
    {
        $filesystem = $this->createInMemoryFilesystem();
        $filesystem->write('bundles/testapp/app.js', 'app');
        $assetService = $this->createAssetService($filesystem);

        $assetService->removeAssetsOfApp($appName, [$installedAppName]);

        static::assertSame('app', $filesystem->read('bundles/testapp/app.js'));
    }

    #[DataProvider('namesWithoutOwnAssetDirectoryProvider')]
    public function testRemoveAssetsDeletesNothingForNameWithoutOwnAssetDirectory(string $name): void
    {
        $filesystem = $this->createInMemoryFilesystem();
        $filesystem->write('index.php', 'shop');
        $filesystem->write('bundles/other/other.js', 'other');
        $assetService = $this->createAssetService($filesystem);

        $assetService->removeAssetsOfApp($name, []);
        $assetService->removeAssets($name);

        static::assertSame('shop', $filesystem->read('index.php'));
        static::assertSame('other', $filesystem->read('bundles/other/other.js'));
    }

    public function testRemoveAssetsOfAppKeepsTheAssetDirectoryOfAPlugin(): void
    {
        $filesystem = $this->createInMemoryFilesystem();
        $filesystem->write('bundles/example/test.txt', 'plugin');
        $assetService = $this->createAssetService($filesystem, pluginLoader: $this->createPluginLoader(active: true));

        $assetService->removeAssetsOfApp('Example', []);

        static::assertSame('plugin', $filesystem->read('bundles/example/test.txt'));
    }

    public function testRemoveAssetsOfAppKeepsTheAssetDirectoryOfTheInstaller(): void
    {
        $filesystem = $this->createInMemoryFilesystem();
        $filesystem->write('bundles/installer/installer.js', 'installer');
        $assetService = $this->createAssetService($filesystem);

        $assetService->removeAssetsOfApp('Installer', []);

        static::assertSame('installer', $filesystem->read('bundles/installer/installer.js'));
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

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function appsSharingAnAssetDirectoryProvider(): iterable
    {
        yield 'bundle suffix added to an installed app' => ['TestAppBundle', 'TestApp'];
        yield 'bundle suffix dropped from an installed app' => ['TestApp', 'TestAppBundle'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function assetFilesOutsideTheAssetDirectoryProvider(): iterable
    {
        yield 'parent directories' => ['..\\..\\index.php'];
        yield 'parent directories in a subdirectory' => ['js/..\\..\\..\\index.php'];
        yield 'zero-width space' => ["js/app\u{200B}.js"];
    }

    private function createAssetService(
        Filesystem $filesystem,
        ?Filesystem $privateFilesystem = null,
        ?KernelInterface $kernel = null,
        ?StaticKernelPluginLoader $pluginLoader = null,
        ?StaticSourceResolver $staticSourceResolver = null,
    ): AssetService {
        if ($kernel === null) {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('getBundles')->willReturn([]);
        }

        return new AssetService(
            $filesystem,
            $privateFilesystem ?? $this->createInMemoryFilesystem(),
            $kernel,
            $pluginLoader ?? new StaticKernelPluginLoader($this->createMock(ClassLoader::class)),
            $this->createMock(CacheInvalidator::class),
            $staticSourceResolver ?? new StaticSourceResolver(),
            new ParameterBag(['shopware.filesystem.asset.type' => 's3', 'shopware.filesystem.asset.config' => []])
        );
    }

    private function createInMemoryFilesystem(): Filesystem
    {
        return new Filesystem(new InMemoryFilesystemAdapter());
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
                    'path' => __DIR__ . '/../_fixtures/ExampleBundle',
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

    /**
     * @param array<string, string> $files
     */
    private function createAppDirectory(array $files): string
    {
        $directory = sys_get_temp_dir() . '/asset-service-test-' . Uuid::randomHex();
        $this->appDirectories[] = $directory;

        foreach ($files as $path => $content) {
            (new SymfonyFilesystem())->dumpFile($directory . '/' . $path, $content);
        }

        return $directory;
    }

    private function createManifest(string $appName): Manifest
    {
        return Manifest::createFromXml(<<<XML
<?xml version="1.0" encoding="UTF-8"?>
<manifest xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
    <meta>
        <name>{$appName}</name>
        <label>{$appName}</label>
        <version>1.0.0</version>
        <author>test</author>
        <license>MIT</license>
        <copyright>test</copyright>
    </meta>
</manifest>
XML);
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
