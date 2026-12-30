<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\Snippet\Files;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryException;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Uri;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\ActiveAppsLoader;
use Shopware\Core\Framework\App\Lifecycle\AppLoader;
use Shopware\Core\Framework\Bundle;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\KernelPluginCollection;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\KernelPluginLoader;
use Shopware\Core\Kernel;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\LanguageDefinition;
use Shopware\Core\System\Locale\LocaleCollection;
use Shopware\Core\System\Locale\LocaleDefinition;
use Shopware\Core\System\Snippet\Aggregate\SnippetSet\SnippetSetCollection;
use Shopware\Core\System\Snippet\DataTransfer\Language\Language as LanguageDto;
use Shopware\Core\System\Snippet\DataTransfer\Language\LanguageCollection as LanguageDtoCollection;
use Shopware\Core\System\Snippet\DataTransfer\PluginMapping\PluginMappingCollection;
use Shopware\Core\System\Snippet\Files\AppSnippetFileLoader;
use Shopware\Core\System\Snippet\Files\FilesystemSnippetFile;
use Shopware\Core\System\Snippet\Files\FilesystemStorefrontSnippets;
use Shopware\Core\System\Snippet\Files\GenericSnippetFile;
use Shopware\Core\System\Snippet\Files\RemoteSnippetFile;
use Shopware\Core\System\Snippet\Files\SnippetFileCollection;
use Shopware\Core\System\Snippet\Files\SnippetFileLoader;
use Shopware\Core\System\Snippet\Files\StorefrontSnippetStorage;
use Shopware\Core\System\Snippet\Service\TranslationLoader;
use Shopware\Core\System\Snippet\Service\TranslationSourceResolver;
use Shopware\Core\System\Snippet\SnippetDefinition;
use Shopware\Core\System\Snippet\Struct\TranslationConfig;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Tests\Unit\Administration\Snippet\SnippetFixture;
use Shopware\Tests\Unit\Core\System\Snippet\Files\_fixtures\BaseSnippetSet\BaseSnippetSet;
use Shopware\Tests\Unit\Core\System\Snippet\Files\_fixtures\ShopwareBundleWithSnippets\ShopwareBundleWithSnippets;
use Shopware\Tests\Unit\Core\System\Snippet\Files\_fixtures\SnippetSet\SnippetSet;
use Shopware\Tests\Unit\Core\System\Snippet\Mock\TestPlugin;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Path;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(SnippetFileLoader::class)]
class SnippetFileLoaderTest extends TestCase
{
    private TranslationConfig $config;

    private Filesystem $filesystem;

    private StorefrontSnippetStorage $storage;

    private Filesystem $privateFilesystem;

    /**
     * @var StaticEntityRepository<LanguageCollection>
     */
    private StaticEntityRepository $languageRepository;

    /**
     * @var StaticEntityRepository<LocaleCollection>
     */
    private StaticEntityRepository $localeRepository;

    /**
     * @var StaticEntityRepository<SnippetSetCollection>
     */
    private StaticEntityRepository $snippetSetRepository;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $this->storage = static::createStub(StorefrontSnippetStorage::class);
        $this->privateFilesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $this->languageRepository = new StaticEntityRepository([], new LanguageDefinition());
        $this->localeRepository = new StaticEntityRepository([], new LocaleDefinition());
        $this->snippetSetRepository = new StaticEntityRepository([], new SnippetDefinition());
        $this->config = new TranslationConfig(
            new Uri('http://localhost:8000'),
            ['es-ES'],
            ['activePlugin'],
            new LanguageDtoCollection([new LanguageDto('es-ES', 'Español')]),
            new PluginMappingCollection(),
            new Uri('http://localhost:8000/metadata.json'),
            ['it-IT'],
        );
    }

    public function testLoadSnippetsFromShopwareBundle(): void
    {
        $kernel = $this->getKernel([
            'ShopwareBundleWithSnippets' => new ShopwareBundleWithSnippets(),
        ]);

        $collection = new SnippetFileCollection();

        $snippetFileLoader = new SnippetFileLoader(
            $kernel,
            static::createStub(Connection::class),
            static::createStub(AppSnippetFileLoader::class),
            new ActiveAppsLoader(
                static::createStub(Connection::class),
                static::createStub(AppLoader::class),
                '/'
            ),
            $this->config,
            $this->getTranslationLoader(),
            $this->filesystem,
            $this->storage,
            $this->privateFilesystem,
        );

        $snippetFileLoader->loadSnippetFilesIntoCollection($collection);

        static::assertCount(2, $collection);

        $snippetFile = $collection->getSnippetFilesByIso('de')[0];
        static::assertSame('storefront.de', $snippetFile->getName());
        static::assertSame(
            __DIR__ . '/_fixtures/ShopwareBundleWithSnippets/Resources/snippet/storefront.de.json',
            $snippetFile->getPath()
        );
        static::assertSame('de', $snippetFile->getIso());
        static::assertSame('Shopware', $snippetFile->getAuthor());
        static::assertFalse($snippetFile->isBase());

        $snippetFile = $collection->getSnippetFilesByIso('en')[0];
        static::assertSame('storefront.en', $snippetFile->getName());
        static::assertSame(
            __DIR__ . '/_fixtures/ShopwareBundleWithSnippets/Resources/snippet/storefront.en.json',
            $snippetFile->getPath()
        );
        static::assertSame('en', $snippetFile->getIso());
        static::assertSame('Shopware', $snippetFile->getAuthor());
        static::assertSame('ShopwareBundleWithSnippets', $snippetFile->getTechnicalName());
        static::assertFalse($snippetFile->isBase());
    }

    public function testLoadSnippetFilesIntoCollectionDoesNotOverwriteFiles(): void
    {
        $kernel = $this->getKernel([
            'ShopwareBundleWithSnippets' => new ShopwareBundleWithSnippets(),
        ]);

        $collection = new SnippetFileCollection([
            new GenericSnippetFile(
                'test',
                __DIR__ . '/_fixtures/ShopwareBundleWithSnippets/Resources/snippet/storefront.de.json',
                'xx-XX',
                'test Author',
                true,
                'ShopwareBundleWithSnippets',
            ),
            new GenericSnippetFile(
                'test',
                __DIR__ . '/_fixtures/ShopwareBundleWithSnippets/Resources/snippet/storefront.en.json',
                'yy-YY',
                'test Author',
                true,
                'ShopwareBundleWithSnippets',
            ),
        ]);

        $snippetFileLoader = new SnippetFileLoader(
            $kernel,
            static::createStub(Connection::class),
            static::createStub(AppSnippetFileLoader::class),
            new ActiveAppsLoader(
                static::createStub(Connection::class),
                static::createStub(AppLoader::class),
                '/'
            ),
            $this->config,
            $this->getTranslationLoader(),
            $this->filesystem,
            $this->storage,
            $this->privateFilesystem,
        );

        $snippetFileLoader->loadSnippetFilesIntoCollection($collection);

        static::assertCount(2, $collection);

        $snippetFile = $collection->getSnippetFilesByIso('xx-XX')[0];
        static::assertSame('test', $snippetFile->getName());
        static::assertSame(
            __DIR__ . '/_fixtures/ShopwareBundleWithSnippets/Resources/snippet/storefront.de.json',
            $snippetFile->getPath()
        );
        static::assertSame('xx-XX', $snippetFile->getIso());
        static::assertSame('test Author', $snippetFile->getAuthor());
        static::assertTrue($snippetFile->isBase());

        $snippetFile = $collection->getSnippetFilesByIso('yy-YY')[0];
        static::assertSame('test', $snippetFile->getName());
        static::assertSame(
            __DIR__ . '/_fixtures/ShopwareBundleWithSnippets/Resources/snippet/storefront.en.json',
            $snippetFile->getPath()
        );
        static::assertSame('yy-YY', $snippetFile->getIso());
        static::assertSame('test Author', $snippetFile->getAuthor());
        static::assertSame('ShopwareBundleWithSnippets', $snippetFile->getTechnicalName());
        static::assertTrue($snippetFile->isBase());
    }

    public function testLoadSnippetsFromPlugin(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchAllKeyValue')->willReturn([
            SnippetSet::class => 'Plugin Manufacturer',
        ]);

        $kernel = $this->getKernel([
            'SnippetSet' => new SnippetSet(true, __DIR__),
        ]);

        $collection = new SnippetFileCollection();

        $snippetFileLoader = new SnippetFileLoader(
            $kernel,
            $connection,
            static::createStub(AppSnippetFileLoader::class),
            new ActiveAppsLoader(
                static::createStub(Connection::class),
                static::createStub(AppLoader::class),
                '/'
            ),
            $this->config,
            $this->getTranslationLoader(),
            $this->filesystem,
            $this->storage,
            $this->privateFilesystem,
        );

        $snippetFileLoader->loadSnippetFilesIntoCollection($collection);

        static::assertCount(2, $collection);

        $snippetFile = $collection->getSnippetFilesByIso('de')[0];
        static::assertSame('storefront.de', $snippetFile->getName());
        static::assertSame(
            __DIR__ . '/_fixtures/SnippetSet/Resources/snippet/storefront.de.json',
            $snippetFile->getPath()
        );
        static::assertSame('de', $snippetFile->getIso());
        static::assertSame('Plugin Manufacturer', $snippetFile->getAuthor());
        static::assertFalse($snippetFile->isBase());

        $snippetFile = $collection->getSnippetFilesByIso('en')[0];
        static::assertSame('storefront.en', $snippetFile->getName());
        static::assertSame(
            __DIR__ . '/_fixtures/SnippetSet/Resources/snippet/storefront.en.json',
            $snippetFile->getPath()
        );
        static::assertSame('en', $snippetFile->getIso());
        static::assertSame('Plugin Manufacturer', $snippetFile->getAuthor());
        static::assertSame('SnippetSet', $snippetFile->getTechnicalName());
        static::assertFalse($snippetFile->isBase());
    }

    public function testLoadAppSnippetsPreservesMetadata(): void
    {
        $storage = $this->createMock(StorefrontSnippetStorage::class);
        $storage->expects($this->once())->method('directory')
            ->with('TestApp', '1.0.0')
            ->willReturn(__DIR__ . '/_fixtures/AppWithStorefrontSnippets');

        $collection = new SnippetFileCollection();
        $this->createAppSnippetLoader($storage)->loadSnippetFilesIntoCollection($collection);

        static::assertCount(2, $collection);
        $file = $collection->getSnippetFilesByIso('en')[0];
        static::assertInstanceOf(GenericSnippetFile::class, $file);
        static::assertSame('TestApp', $file->getTechnicalName());
        static::assertSame('Test Author', $file->getAuthor());
        static::assertSame('storefront.en', $file->getName());
        static::assertTrue($file->isBase());
        static::assertFalse($collection->getSnippetFilesByIso('de')[0]->isBase());
    }

    public function testLoadAppSnippetsSkipsUnavailableApp(): void
    {
        $storage = static::createStub(StorefrontSnippetStorage::class);
        $storage->method('directory')->willReturn(null);

        $collection = new SnippetFileCollection();
        $this->createAppSnippetLoader($storage)->loadSnippetFilesIntoCollection($collection);

        static::assertCount(0, $collection);
    }

    public function testLoadAppSnippetsDoesNotResolveInactiveApps(): void
    {
        $storage = $this->createMock(StorefrontSnippetStorage::class);
        $storage->expects($this->never())->method('directory');

        $collection = new SnippetFileCollection();
        $this->createAppSnippetLoader($storage, active: false)->loadSnippetFilesIntoCollection($collection);

        static::assertCount(0, $collection);
    }

    public function testLoadBaseSnippetsFromPlugin(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchAllKeyValue')->willReturn([
            BaseSnippetSet::class => 'Plugin Manufacturer',
        ]);

        $kernel = $this->getKernel([
            'BaseSnippetSet' => new BaseSnippetSet(true, __DIR__),
        ]);

        $collection = new SnippetFileCollection();

        $snippetFileLoader = new SnippetFileLoader(
            $kernel,
            $connection,
            static::createStub(AppSnippetFileLoader::class),
            new ActiveAppsLoader(
                static::createStub(Connection::class),
                static::createStub(AppLoader::class),
                '/'
            ),
            $this->config,
            $this->getTranslationLoader(),
            $this->filesystem,
            $this->storage,
            $this->privateFilesystem,
        );

        $snippetFileLoader->loadSnippetFilesIntoCollection($collection);

        static::assertCount(2, $collection);

        $snippetFile = $collection->getSnippetFilesByIso('de')[0];
        static::assertSame('storefront.de', $snippetFile->getName());
        static::assertSame(
            __DIR__ . '/_fixtures/BaseSnippetSet/Resources/snippet/storefront.de.base.json',
            $snippetFile->getPath()
        );
        static::assertSame('de', $snippetFile->getIso());
        static::assertSame('Plugin Manufacturer', $snippetFile->getAuthor());
        static::assertSame('BaseSnippetSet', $snippetFile->getTechnicalName());
        static::assertTrue($snippetFile->isBase());

        $snippetFile = $collection->getSnippetFilesByIso('en')[0];
        static::assertSame('storefront.en', $snippetFile->getName());
        static::assertSame(
            __DIR__ . '/_fixtures/BaseSnippetSet/Resources/snippet/storefront.en.base.json',
            $snippetFile->getPath()
        );
        static::assertSame('en', $snippetFile->getIso());
        static::assertSame('Plugin Manufacturer', $snippetFile->getAuthor());
        static::assertTrue($snippetFile->isBase());
    }

    public function testLoadInstalledCoreAndPluginSnippets(): void
    {
        $loader = $this->getTranslationLoader();
        SnippetFixture::createSnippetFixtures($this->filesystem, $loader);

        $path = __DIR__ . '/_fixtures/activePlugin';

        $plugin = new TestPlugin(true, $path);
        $plugin->setName('activePlugin');
        $plugin->setPath($path);

        $kernel = $this->getKernel([], $plugin);
        $this->config = new TranslationConfig(
            new Uri('http://localhost:8000'),
            ['es-ES'],
            ['activePlugin', 'inactivePlugin'],
            new LanguageDtoCollection([new LanguageDto('es-ES', 'Español')]),
            new PluginMappingCollection(),
            new Uri('http://localhost:8000/metadata.json'),
            ['it-IT'],
        );

        $collection = new SnippetFileCollection();

        $snippetFileLoader = new SnippetFileLoader(
            $kernel,
            static::createStub(Connection::class),
            static::createStub(AppSnippetFileLoader::class),
            new ActiveAppsLoader(
                static::createStub(Connection::class),
                static::createStub(AppLoader::class),
                '/',
            ),
            $this->config,
            $loader,
            $this->filesystem,
            $this->storage,
            $this->privateFilesystem,
        );

        $snippetFileLoader->loadSnippetFilesIntoCollection($collection);
        static::assertCount(6, $collection);

        $files = $collection->getElements();
        static::assertContainsOnlyInstancesOf(RemoteSnippetFile::class, $files);

        $platformPath = Path::join($loader->getLocalePath('es-ES'), 'Platform');
        $platformPath = mb_ltrim($platformPath, '/\\');
        $activePluginPath = Path::join($loader->getLocalePath('es-ES'), 'Plugins', 'activePlugin');
        $activePluginPath = mb_ltrim($activePluginPath, '/\\');
        $actualPaths = array_map(static fn (RemoteSnippetFile $file): string => $file->getPath(), $files);

        $expectedPaths = [
            Path::join($platformPath, 'storefront.json'),
            Path::join($platformPath, 'messages.es-ES.base.json'),
            Path::join($platformPath, 'administration.json'),
            Path::join($activePluginPath, 'storefront.json'),
            Path::join($activePluginPath, 'messages.es-ES.base.json'),
            Path::join($activePluginPath, 'administration.json'),
        ];

        sort($actualPaths);
        sort($expectedPaths);

        static::assertSame($expectedPaths, $actualPaths);
    }

    public function testLoadLegacySnippetsHandlesDatabaseException(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willThrowException(new QueryException('Query failed'));

        $kernel = $this->getKernel([
            'ShopwareBundleWithSnippets' => new ShopwareBundleWithSnippets(),
        ]);

        $collection = new SnippetFileCollection();

        $snippetFileLoader = new SnippetFileLoader(
            $kernel,
            $connection,
            static::createStub(AppSnippetFileLoader::class),
            new ActiveAppsLoader(
                static::createStub(Connection::class),
                static::createStub(AppLoader::class),
                '/'
            ),
            $this->config,
            $this->getTranslationLoader(),
            $this->filesystem,
            $this->storage,
            $this->privateFilesystem,
        );

        $snippetFileLoader->loadSnippetFilesIntoCollection($collection);

        static::assertCount(2, $collection);

        // Verify author falls back to 'Shopware' for bundles when DB fails
        $snippetFile = $collection->getSnippetFilesByIso('de')[0];
        static::assertSame('Shopware', $snippetFile->getAuthor());
    }

    public function testLoadLegacySnippetsSkipsNonBundleObjects(): void
    {
        $kernel = static::createStub(Kernel::class);
        $kernel->method('getBundles')->willReturn([
            'NonBundle' => new \stdClass(),
        ]);

        $collection = new SnippetFileCollection();

        $snippetFileLoader = new SnippetFileLoader(
            $kernel,
            static::createStub(Connection::class),
            static::createStub(AppSnippetFileLoader::class),
            new ActiveAppsLoader(
                static::createStub(Connection::class),
                static::createStub(AppLoader::class),
                '/'
            ),
            $this->config,
            $this->getTranslationLoader(),
            $this->filesystem,
            $this->storage,
            $this->privateFilesystem,
        );

        $snippetFileLoader->loadSnippetFilesIntoCollection($collection);

        static::assertCount(0, $collection);
    }

    public function testLoadLegacySnippetsSkipsAdministrationBundle(): void
    {
        $plugin = new TestPlugin(true, '');
        $plugin->setPath('/fake/admin/path');
        $plugin->setName('TestPlugin');

        $loader = $this->getTranslationLoader();

        $pluginPath = Path::join($loader->getLocalePath('es-ES'), 'Plugins', $plugin->getName());
        $this->filesystem->createDirectory($pluginPath);

        $kernel = static::createStub(Kernel::class);
        $kernel->method('getBundles')->willReturn([
            $plugin->getName() => $plugin,
        ]);

        $collection = new SnippetFileCollection();

        $snippetFileLoader = new SnippetFileLoader(
            $kernel,
            static::createStub(Connection::class),
            static::createStub(AppSnippetFileLoader::class),
            new ActiveAppsLoader(
                static::createStub(Connection::class),
                static::createStub(AppLoader::class),
                '/'
            ),
            $this->config,
            $loader,
            $this->filesystem,
            $this->storage,
            $this->privateFilesystem,
        );

        $snippetFileLoader->loadSnippetFilesIntoCollection($collection);

        static::assertCount(0, $collection);
    }

    public function testLoadSkipsExcludedLocales(): void
    {
        $loader = $this->getTranslationLoader();
        SnippetFixture::createSnippetFixtures($this->filesystem, $loader);

        $path = __DIR__ . '/_fixtures/activePlugin';

        $plugin = new TestPlugin(true, $path);
        $plugin->setName('activePlugin');
        $plugin->setPath($path);

        $kernel = $this->getKernel([], $plugin);
        $this->config = new TranslationConfig(
            new Uri('http://localhost:8000'),
            ['es-ES'],
            ['activePlugin', 'inactivePlugin'],
            new LanguageDtoCollection([new LanguageDto('es-ES', 'Español')]),
            new PluginMappingCollection(),
            new Uri('http://localhost:8000/metadata.json'),
            ['es-ES'],
        );

        $collection = new SnippetFileCollection();

        $snippetFileLoader = new SnippetFileLoader(
            $kernel,
            static::createStub(Connection::class),
            static::createStub(AppSnippetFileLoader::class),
            new ActiveAppsLoader(
                static::createStub(Connection::class),
                static::createStub(AppLoader::class),
                '/',
            ),
            $this->config,
            $loader,
            $this->filesystem,
            $this->storage,
            $this->privateFilesystem,
        );

        $snippetFileLoader->loadSnippetFilesIntoCollection($collection);

        $files = $collection->getElements();
        static::assertCount(0, $files);
    }

    public function testLoadShippedSnippetsSkipsLocalFileOnlyForLocaleWithCoreTranslation(): void
    {
        $loader = $this->getTranslationLoader();

        // Simulate a core translation installed only for locale 'de' (not 'en')
        $this->filesystem->createDirectory($loader->getLocalePath('de') . '/Plugins/SnippetSet');

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchAllKeyValue')->willReturn([
            SnippetSet::class => 'Plugin Manufacturer',
        ]);

        $kernel = $this->getKernel([
            'SnippetSet' => new SnippetSet(true, __DIR__),
        ]);

        $collection = new SnippetFileCollection();

        $snippetFileLoader = new SnippetFileLoader(
            $kernel,
            $connection,
            static::createStub(AppSnippetFileLoader::class),
            new ActiveAppsLoader(
                static::createStub(Connection::class),
                static::createStub(AppLoader::class),
                '/'
            ),
            $this->config,
            $loader,
            $this->filesystem,
            $this->storage,
            $this->privateFilesystem,
        );

        $snippetFileLoader->loadSnippetFilesIntoCollection($collection);

        // Only the 'en' file should be loaded; 'de' is skipped because a core translation exists for that locale
        static::assertCount(1, $collection);
        $snippetFile = $collection->getSnippetFilesByIso('en')[0];
        static::assertSame('storefront.en', $snippetFile->getName());
        static::assertSame('en', $snippetFile->getIso());
    }

    public function testLoadCoreSnippetsSkipsInvalidPathStructure(): void
    {
        $this->filesystem->write('locales/invalid-path/file.json', '{}');

        $translationLoader = static::createStub(TranslationLoader::class);
        $translationLoader->method('getLocalesBasePath')->willReturn('locales');

        $collection = new SnippetFileCollection();

        $snippetFileLoader = new SnippetFileLoader(
            static::createStub(Kernel::class),
            static::createStub(Connection::class),
            static::createStub(AppSnippetFileLoader::class),
            new ActiveAppsLoader(
                static::createStub(Connection::class),
                static::createStub(AppLoader::class),
                '/'
            ),
            $this->config,
            $translationLoader,
            $this->filesystem,
            $this->storage,
            $this->privateFilesystem,
        );

        $snippetFileLoader->loadSnippetFilesIntoCollection($collection);

        // Should be empty because the invalid path structure was skipped
        static::assertCount(0, $collection);
    }

    public function testLoadSnippetsPlacedInThePrivateFilesystem(): void
    {
        $this->privateFilesystem->write('snippets/storefront/MyIntegration/storefront.de.json', '{}');
        $this->privateFilesystem->write('snippets/storefront/MyIntegration/storefront.de.base.json', '{}');
        $this->privateFilesystem->write('snippets/storefront/MyIntegration/notes.json', '{}');
        $this->privateFilesystem->write('snippets/storefront/MyIntegration/readme.txt', 'ignored');
        $this->privateFilesystem->write('snippets/storefront/my-integration.en.json', '{}');
        $this->privateFilesystem->write('snippets/storefront/notes.json', '{}');

        $collection = new SnippetFileCollection();
        $this->createSnippetFileLoader($this->getKernel([]))->loadSnippetFilesIntoCollection($collection);

        static::assertCount(3, $collection);

        $files = $collection->getSnippetFilesByIso('de');
        static::assertCount(2, $files);
        foreach ($files as $file) {
            static::assertInstanceOf(FilesystemSnippetFile::class, $file);
            static::assertSame('storefront.de', $file->getName());
            static::assertSame('de', $file->getIso());
            static::assertSame('MyIntegration', $file->getAuthor());
            static::assertSame('MyIntegration', $file->getTechnicalName());
        }

        $rootFiles = $collection->getSnippetFilesByIso('en');
        static::assertCount(1, $rootFiles);
        static::assertInstanceOf(FilesystemSnippetFile::class, $rootFiles[0]);
        static::assertSame('my-integration.en', $rootFiles[0]->getName());
        static::assertSame(FilesystemStorefrontSnippets::ROOT_AUTHOR, $rootFiles[0]->getAuthor());
        static::assertSame('my-integration', $rootFiles[0]->getTechnicalName());

        $paths = array_column($collection->toArray(), 'path');
        sort($paths);
        static::assertSame(
            [
                'snippets/storefront/MyIntegration/storefront.de.base.json',
                'snippets/storefront/MyIntegration/storefront.de.json',
                'snippets/storefront/my-integration.en.json',
            ],
            $paths,
        );
        static::assertTrue($collection->getBaseFileByIso('de')->isBase());
    }

    public function testSnippetsFromThePrivateFilesystemLoseAgainstShippedSnippets(): void
    {
        $this->privateFilesystem->write('snippets/storefront/MyIntegration/storefront.de.json', '{}');

        $collection = new SnippetFileCollection();
        $this->createSnippetFileLoader($this->getKernel([
            'ShopwareBundleWithSnippets' => new ShopwareBundleWithSnippets(),
        ]))->loadSnippetFilesIntoCollection($collection);

        $files = $collection->getSnippetFilesByIso('de');

        static::assertCount(2, $files);
        static::assertInstanceOf(FilesystemSnippetFile::class, $files[0]);
        static::assertInstanceOf(GenericSnippetFile::class, $files[1]);
    }

    private function createSnippetFileLoader(Kernel $kernel): SnippetFileLoader
    {
        return new SnippetFileLoader(
            $kernel,
            static::createStub(Connection::class),
            static::createStub(AppSnippetFileLoader::class),
            new ActiveAppsLoader(
                static::createStub(Connection::class),
                static::createStub(AppLoader::class),
                '/'
            ),
            $this->config,
            $this->getTranslationLoader(),
            $this->filesystem,
            $this->storage,
            $this->privateFilesystem,
        );
    }

    /**
     * @param array<string, Bundle> $bundles
     */
    private function getKernel(array $bundles, ?Plugin $plugin = null): MockedKernel
    {
        $pluginCollection = new KernelPluginCollection();

        if ($plugin) {
            $pluginCollection->add($plugin);
        }

        $pluginLoader = static::createStub(KernelPluginLoader::class);
        $pluginLoader->method('getPluginInstances')->willReturn($pluginCollection);

        return new MockedKernel($bundles, $pluginLoader);
    }

    private function createAppSnippetLoader(StorefrontSnippetStorage $storage, bool $active = true): SnippetFileLoader
    {
        $activeApps = static::createStub(ActiveAppsLoader::class);
        $activeApps->method('getActiveApps')->willReturn($active ? [
            ['name' => 'TestApp', 'author' => 'Test Author', 'path' => 'https://test-app.example.com', 'selfManaged' => true, 'version' => '1.0.0'],
        ] : []);

        return new SnippetFileLoader(
            $this->getKernel([]),
            static::createStub(Connection::class),
            new AppSnippetFileLoader(__DIR__),
            $activeApps,
            $this->config,
            $this->getTranslationLoader(),
            $this->filesystem,
            $storage,
            $this->privateFilesystem,
        );
    }

    private function getTranslationLoader(): TranslationLoader
    {
        return new TranslationLoader(
            translationWriter: $this->filesystem,
            languageRepository: $this->languageRepository,
            localeRepository: $this->localeRepository,
            snippetSetRepository: $this->snippetSetRepository,
            client: static::createStub(ClientInterface::class),
            config: $this->config,
            eventDispatcher: new EventDispatcher(),
            sourceResolver: static::createStub(TranslationSourceResolver::class),
        );
    }
}
