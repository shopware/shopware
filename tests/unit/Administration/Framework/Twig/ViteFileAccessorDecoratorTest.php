<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Administration\Framework\Twig;

use League\Flysystem\Filesystem as FlysystemFilesystem;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use Pentatrion\ViteBundle\Service\FileAccessor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Administration\Framework\Twig\ViteFileAccessorDecorator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\Framework\BundleFixture;
use Shopware\Core\Test\Stub\Symfony\StubKernel;
use Symfony\Component\Asset\Package as AssetPackage;
use Symfony\Component\Asset\UrlPackage;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Bundle\Bundle as SymfonyBundle;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ViteFileAccessorDecorator::class)]
class ViteFileAccessorDecoratorTest extends TestCase
{
    private const ADMINISTRATION_ENTRYPOINTS = '{"entryPoints":{"administration":{"js":["/bundles/administration/administration/assets/app.js"]}}}';

    /**
     * @var array<string, array<string, string>>
     */
    private array $configs = [
        '_default' => [
            'base' => 'bundles/administration/',
        ],
    ];

    private Stub&AssetPackage $packageMock;

    private ViteFileAccessorDecorator $decorator;

    protected function setUp(): void
    {
        $kernel = new StubKernel([
            new BundleFixture('Administration', '/Administration'),
            new BundleFixture('TestBundle', '/TestBundle'),
        ]);

        $this->packageMock = static::createStub(UrlPackage::class);
        $this->packageMock->method('getUrl')
            ->willReturn('https:://shopware.com');

        $this->decorator = new ViteFileAccessorDecorator(
            $this->configs,
            $this->packageMock,
            $kernel,
            $this->localFilesystem(),
            new FlysystemFilesystem(new InMemoryFilesystemAdapter()),
            new TagAwareAdapter(new ArrayAdapter()),
        );
    }

    #[DataProvider('hasFileProvider')]
    public function testHasFile(string $configName, string $fileType, bool $fileExists): void
    {
        static::assertSame($fileExists, $this->decorator->hasFile($configName, $fileType));
    }

    #[DataProvider('getDataProvider')]
    public function testGetData(bool $pullFromCache, string $configName, string $bundleName, string $expectedAssetUrl): void
    {
        if ($pullFromCache) {
            $this->decorator->getData($configName, FileAccessor::ENTRYPOINTS);
        }

        $result = $this->decorator->getData($configName, FileAccessor::ENTRYPOINTS);

        static::assertSame($expectedAssetUrl, $result['entryPoints'][$bundleName]['js'][0]);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function hasFileProvider(): iterable
    {
        yield 'has file default file accessor entrypoints true' => [
            '_default',
            FileAccessor::ENTRYPOINTS,
            true,
        ];
        yield 'has file default file accessor manifest true' => [
            '_default',
            FileAccessor::MANIFEST,
            true,
        ];
        yield 'has file test bundle file accessor entrypoints true' => [
            'TestBundle',
            FileAccessor::ENTRYPOINTS,
            true,
        ];
        yield 'has file test bundle file accessor manifest true' => [
            'TestBundle',
            FileAccessor::MANIFEST,
            true,
        ];
        yield 'has file invalid file accessor manifest false' => [
            'invalid',
            FileAccessor::MANIFEST,
            false,
        ];
        yield 'has file invalid file accessor entrypoints false' => [
            'invalid',
            FileAccessor::ENTRYPOINTS,
            false,
        ];
        yield 'has file invalid false' => [
            'invalid',
            '',
            false,
        ];
    }

    /**
     * @return iterable<string, array{bool, string, string, string}>
     */
    public static function getDataProvider(): iterable
    {
        yield 'provider false default administration https shopware com bundles administration' => [
            false,
            '_default',
            'administration',
            'https:://shopware.com/bundles/administration/administration/assets/app.js',
        ];
        yield 'provider true default administration https shopware com bundles administration' => [
            true,
            '_default',
            'administration',
            'https:://shopware.com/bundles/administration/administration/assets/app.js',
        ];
        yield 'provider false test bundle test bundle https shopware com bundles test' => [
            false,
            'TestBundle',
            'test-bundle',
            'https:://shopware.com/bundles/test/administration/assets/app.js',
        ];
        yield 'provider true test bundle test bundle https shopware com bundles test' => [
            true,
            'TestBundle',
            'test-bundle',
            'https:://shopware.com/bundles/test/administration/assets/app.js',
        ];
    }

    public function testGetBundleDataReturnsEntrypoints(): void
    {
        $bundle = new BundleFixture('Administration', '/Administration');

        $result = $this->decorator->getBundleData($bundle);

        static::assertArrayHasKey('entryPoints', $result);
    }

    public function testGetDataReturnsEmptyArrayForPlainSymfonyBundle(): void
    {
        // plain Symfony bundle (not ShopwareBundle) always returns []
        $kernel = new StubKernel([
            new BundleFixture('Administration', '/Administration'),
            new PlainSymfonyBundle('PlainBundle', '/Administration'),
        ]);

        $decorator = new ViteFileAccessorDecorator(
            $this->configs,
            $this->packageMock,
            $kernel,
            $this->localFilesystem(),
            new FlysystemFilesystem(new InMemoryFilesystemAdapter()),
            new TagAwareAdapter(new ArrayAdapter()),
        );

        static::assertSame([], $decorator->getData('PlainBundle', ViteFileAccessorDecorator::ENTRYPOINTS));
    }

    public function testGetDataReturnsEmptyArrayWhenViteFileIsMissing(): void
    {
        // ShopwareBundle with no vite file returns []
        $kernel = new StubKernel([
            new BundleFixture('NoViteBundle', '/NoViteBundle'),
        ]);

        $decorator = new ViteFileAccessorDecorator(
            $this->configs,
            $this->packageMock,
            $kernel,
            $this->localFilesystem(),
            new FlysystemFilesystem(new InMemoryFilesystemAdapter()),
            new TagAwareAdapter(new ArrayAdapter()),
        );

        static::assertSame([], $decorator->getData('NoViteBundle', ViteFileAccessorDecorator::ENTRYPOINTS));
    }

    public function testReadsManifestFromAssetFilesystemWhenLocalFileIsMissing(): void
    {
        $assetFilesystem = $this->remoteFilesystem('bundles/administration/administration/.vite/entrypoints.json');
        $decorator = $this->createDecorator($assetFilesystem, new BundleFixture('Administration', '/NoLocal'));

        static::assertTrue($decorator->hasFile('_default', FileAccessor::ENTRYPOINTS));
        static::assertSame(
            'https:://shopware.com/bundles/administration/administration/assets/app.js',
            $decorator->getData('_default', FileAccessor::ENTRYPOINTS)['entryPoints']['administration']['js'][0]
        );
    }

    public function testBundleSuffixIsStrippedInRemoteKey(): void
    {
        $assetFilesystem = $this->remoteFilesystem('bundles/test/administration/.vite/entrypoints.json');
        $decorator = $this->createDecorator($assetFilesystem, new BundleFixture('TestBundle', '/NoLocal'));

        static::assertTrue($decorator->hasFile('TestBundle', FileAccessor::ENTRYPOINTS));
    }

    public function testLocalFileWinsOverRemote(): void
    {
        $assetFilesystem = new FlysystemFilesystem(new InMemoryFilesystemAdapter());
        $assetFilesystem->write('bundles/administration/administration/.vite/entrypoints.json', '{"entryPoints":{"administration":{"js":["/remote.js"]}}}');
        $decorator = $this->createDecorator($assetFilesystem, new BundleFixture('Administration', '/Administration'));

        static::assertSame(
            'https:://shopware.com/bundles/administration/administration/assets/app.js',
            $decorator->getData('_default', FileAccessor::ENTRYPOINTS)['entryPoints']['administration']['js'][0]
        );
    }

    public function testNeitherLocalNorRemoteFileExists(): void
    {
        $decorator = $this->createDecorator(
            new FlysystemFilesystem(new InMemoryFilesystemAdapter()),
            new BundleFixture('Administration', '/NoLocal')
        );

        static::assertFalse($decorator->hasFile('_default', FileAccessor::ENTRYPOINTS));
        static::assertSame([], $decorator->getData('_default', FileAccessor::ENTRYPOINTS));
    }

    public function testFilesystemExceptionIsHandled(): void
    {
        $assetFilesystem = static::createStub(FilesystemOperator::class);
        $assetFilesystem->method('fileExists')->willThrowException(new class('storage down') extends \RuntimeException implements FilesystemException {
        });
        $decorator = $this->createDecorator($assetFilesystem, new BundleFixture('Administration', '/NoLocal'));

        static::assertFalse($decorator->hasFile('_default', FileAccessor::ENTRYPOINTS));
        static::assertSame([], $decorator->getData('_default', FileAccessor::ENTRYPOINTS));
    }

    public function testRemoteFallbackIgnoresManifestFileType(): void
    {
        $assetFilesystem = $this->createMock(FilesystemOperator::class);
        $assetFilesystem->expects($this->never())->method('fileExists');
        $assetFilesystem->expects($this->never())->method('read');
        $decorator = $this->createDecorator($assetFilesystem, new BundleFixture('Administration', '/NoLocal'));

        static::assertFalse($decorator->hasFile('_default', FileAccessor::MANIFEST));
        static::assertSame([], $decorator->getData('_default', FileAccessor::MANIFEST));
    }

    public function testManifestIsReadOnlyOncePerBundleAndFileType(): void
    {
        $assetFilesystem = $this->createMock(FilesystemOperator::class);
        $assetFilesystem->expects($this->once())->method('fileExists')->willReturn(false);
        $decorator = $this->createDecorator($assetFilesystem, new BundleFixture('Administration', '/NoLocal'));

        static::assertFalse($decorator->hasFile('_default', FileAccessor::ENTRYPOINTS));
        static::assertFalse($decorator->hasFile('_default', FileAccessor::ENTRYPOINTS));
        static::assertSame([], $decorator->getData('_default', FileAccessor::ENTRYPOINTS));
    }

    public function testRemoteManifestIsServedFromCacheForNextInstance(): void
    {
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $bundle = new BundleFixture('Administration', '/NoLocal');
        $this->createDecorator($this->remoteFilesystem('bundles/administration/administration/.vite/entrypoints.json'), $bundle, $cache)
            ->getData('_default', FileAccessor::ENTRYPOINTS);

        $assetFilesystem = $this->createMock(FilesystemOperator::class);
        $assetFilesystem->expects($this->never())->method('fileExists');
        $assetFilesystem->expects($this->never())->method('read');

        $data = $this->createDecorator($assetFilesystem, $bundle, $cache)->getData('_default', FileAccessor::ENTRYPOINTS);

        static::assertArrayHasKey('entryPoints', $data);
    }

    public function testMissingRemoteManifestIsServedFromCacheForNextInstance(): void
    {
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $bundle = new BundleFixture('Administration', '/NoLocal');
        $this->createDecorator(new FlysystemFilesystem(new InMemoryFilesystemAdapter()), $bundle, $cache)
            ->hasFile('_default', FileAccessor::ENTRYPOINTS);

        $assetFilesystem = $this->createMock(FilesystemOperator::class);
        $assetFilesystem->expects($this->never())->method('fileExists');

        static::assertFalse($this->createDecorator($assetFilesystem, $bundle, $cache)->hasFile('_default', FileAccessor::ENTRYPOINTS));
    }

    public function testAssetMetaDataTagInvalidationReadsRemoteAgain(): void
    {
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $bundle = new BundleFixture('Administration', '/NoLocal');
        $empty = new FlysystemFilesystem(new InMemoryFilesystemAdapter());
        static::assertFalse($this->createDecorator($empty, $bundle, $cache)->hasFile('_default', FileAccessor::ENTRYPOINTS));

        $filled = $this->remoteFilesystem('bundles/administration/administration/.vite/entrypoints.json');
        static::assertFalse($this->createDecorator($filled, $bundle, $cache)->hasFile('_default', FileAccessor::ENTRYPOINTS));

        $cache->invalidateTags(['asset-metaData']);

        static::assertTrue($this->createDecorator($filled, $bundle, $cache)->hasFile('_default', FileAccessor::ENTRYPOINTS));
    }

    public function testDifferentAssetUrlReadsRemoteAgain(): void
    {
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $bundle = new BundleFixture('Administration', '/NoLocal');
        $this->createDecorator(new FlysystemFilesystem(new InMemoryFilesystemAdapter()), $bundle, $cache)
            ->hasFile('_default', FileAccessor::ENTRYPOINTS);

        $otherPackage = static::createStub(UrlPackage::class);
        $otherPackage->method('getUrl')->willReturn('https:://other.example');
        $assetFilesystem = $this->createMock(FilesystemOperator::class);
        $assetFilesystem->expects($this->once())->method('fileExists')->willReturn(false);

        $this->createDecorator($assetFilesystem, $bundle, $cache, $otherPackage)->hasFile('_default', FileAccessor::ENTRYPOINTS);
    }

    public function testFilesystemExceptionIsNotCached(): void
    {
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $bundle = new BundleFixture('Administration', '/NoLocal');
        $failing = static::createStub(FilesystemOperator::class);
        $failing->method('fileExists')->willThrowException(new class('storage down') extends \RuntimeException implements FilesystemException {
        });
        static::assertFalse($this->createDecorator($failing, $bundle, $cache)->hasFile('_default', FileAccessor::ENTRYPOINTS));

        $filled = $this->remoteFilesystem('bundles/administration/administration/.vite/entrypoints.json');

        static::assertTrue($this->createDecorator($filled, $bundle, $cache)->hasFile('_default', FileAccessor::ENTRYPOINTS));
    }

    public function testResetLooksUpAMissingRemoteManifestAgain(): void
    {
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $assetFilesystem = new FlysystemFilesystem(new InMemoryFilesystemAdapter());
        $decorator = $this->createDecorator($assetFilesystem, new BundleFixture('Administration', '/NoLocal'), $cache);
        static::assertFalse($decorator->hasFile('_default', FileAccessor::ENTRYPOINTS));

        $assetFilesystem->write('bundles/administration/administration/.vite/entrypoints.json', self::ADMINISTRATION_ENTRYPOINTS);
        $cache->invalidateTags(['asset-metaData']);
        static::assertFalse(
            $decorator->hasFile('_default', FileAccessor::ENTRYPOINTS),
            'Within one request the decorator keeps its first answer.'
        );
        static::assertSame([], $decorator->getData('_default', FileAccessor::ENTRYPOINTS));

        $decorator->reset();

        static::assertTrue(
            $decorator->hasFile('_default', FileAccessor::ENTRYPOINTS),
            'After the request boundary a long-running worker must see the published manifest.'
        );
        static::assertSame(
            'https:://shopware.com/bundles/administration/administration/assets/app.js',
            $decorator->getData('_default', FileAccessor::ENTRYPOINTS)['entryPoints']['administration']['js'][0]
        );
    }

    public function testFilesystemExceptionDoesNotOutliveTheRequest(): void
    {
        $storage = new \stdClass();
        $storage->isDown = true;
        $assetFilesystem = static::createStub(FilesystemOperator::class);
        $assetFilesystem->method('fileExists')->willReturnCallback(static function () use ($storage): bool {
            if ($storage->isDown) {
                throw new class('storage down') extends \RuntimeException implements FilesystemException {
                };
            }

            return true;
        });
        $assetFilesystem->method('read')->willReturn(self::ADMINISTRATION_ENTRYPOINTS);
        $decorator = $this->createDecorator($assetFilesystem, new BundleFixture('Administration', '/NoLocal'));
        static::assertFalse($decorator->hasFile('_default', FileAccessor::ENTRYPOINTS));

        $storage->isDown = false;
        $decorator->reset();

        static::assertTrue($decorator->hasFile('_default', FileAccessor::ENTRYPOINTS));
    }

    public function testRemoteLookupIsStoredBeforeAConcurrentAssetInvalidation(): void
    {
        $sharedPool = new ArrayAdapter();
        $requestCache = new TagAwareAdapter($sharedPool);
        $bundle = new BundleFixture('Administration', '/NoLocal');
        $assetFilesystem = new FlysystemFilesystem(new InMemoryFilesystemAdapter());
        static::assertFalse($this->createDecorator($assetFilesystem, $bundle, $requestCache)->hasFile('_default', FileAccessor::ENTRYPOINTS));

        // assets:install in another process publishes the manifest and invalidates the tag while the request still runs
        $assetFilesystem->write('bundles/administration/administration/.vite/entrypoints.json', self::ADMINISTRATION_ENTRYPOINTS);
        (new TagAwareAdapter($sharedPool))->invalidateTags(['asset-metaData']);
        $requestCache->commit();

        static::assertTrue(
            $this->createDecorator($assetFilesystem, $bundle, new TagAwareAdapter($sharedPool))->hasFile('_default', FileAccessor::ENTRYPOINTS),
            'A miss committed at the end of the request would carry the new tag version and hide the published manifest.'
        );
    }

    public function testCachedRemoteLookupExpires(): void
    {
        $clock = new MockClock();
        $cache = new TagAwareAdapter(new ArrayAdapter(clock: $clock));
        $bundle = new BundleFixture('Administration', '/NoLocal');
        $assetFilesystem = new FlysystemFilesystem(new InMemoryFilesystemAdapter());
        static::assertFalse($this->createDecorator($assetFilesystem, $bundle, $cache)->hasFile('_default', FileAccessor::ENTRYPOINTS));

        $assetFilesystem->write('bundles/administration/administration/.vite/entrypoints.json', self::ADMINISTRATION_ENTRYPOINTS);
        static::assertFalse(
            $this->createDecorator($assetFilesystem, $bundle, $cache)->hasFile('_default', FileAccessor::ENTRYPOINTS),
            'Within the lifetime the cached miss is served without a storage call.'
        );

        $clock->sleep(3601);

        static::assertTrue($this->createDecorator($assetFilesystem, $bundle, $cache)->hasFile('_default', FileAccessor::ENTRYPOINTS));
    }

    private function remoteFilesystem(string $path): FilesystemOperator
    {
        $filesystem = new FlysystemFilesystem(new InMemoryFilesystemAdapter());
        $filesystem->write($path, self::ADMINISTRATION_ENTRYPOINTS);

        return $filesystem;
    }

    private function localFilesystem(): Filesystem
    {
        $files = [
            '/Administration/Resources/public/administration/.vite/entrypoints.json' => self::ADMINISTRATION_ENTRYPOINTS,
            '/Administration/Resources/public/administration/.vite/manifest.json' => '{}',
            '/TestBundle/Resources/public/administration/.vite/entrypoints.json' => '{"entryPoints":{"test-bundle":{"js":["/bundles/test/administration/assets/app.js"]}}}',
            '/TestBundle/Resources/public/administration/.vite/manifest.json' => '{}',
        ];

        $filesystem = static::createStub(Filesystem::class);
        $filesystem->method('exists')->willReturnCallback(static fn (string $path): bool => isset($files[$path]));
        $filesystem->method('readFile')->willReturnCallback(static fn (string $path): string => $files[$path]);

        return $filesystem;
    }

    private function createDecorator(
        FilesystemOperator $assetFilesystem,
        BundleFixture $bundle,
        ?TagAwareAdapter $cache = null,
        ?AssetPackage $package = null,
    ): ViteFileAccessorDecorator {
        return new ViteFileAccessorDecorator(
            $this->configs,
            $package ?? $this->packageMock,
            new StubKernel([$bundle]),
            $this->localFilesystem(),
            $assetFilesystem,
            $cache ?? new TagAwareAdapter(new ArrayAdapter()),
        );
    }
}

/**
 * @internal
 */
class PlainSymfonyBundle extends SymfonyBundle
{
    public function __construct(string $name, string $path)
    {
        $this->name = $name;
        $this->path = $path;
    }
}
