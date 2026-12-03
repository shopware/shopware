<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\Snippet\Service;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use League\Flysystem\Filesystem as FlySystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Locale\LocaleCollection;
use Shopware\Core\System\Snippet\Aggregate\SnippetSet\SnippetSetCollection;
use Shopware\Core\System\Snippet\DataTransfer\Language\Language;
use Shopware\Core\System\Snippet\DataTransfer\Language\LanguageCollection as LanguageDtoCollection;
use Shopware\Core\System\Snippet\DataTransfer\PluginMapping\PluginMapping;
use Shopware\Core\System\Snippet\DataTransfer\PluginMapping\PluginMappingCollection;
use Shopware\Core\System\Snippet\Event\TranslationLoadedEvent;
use Shopware\Core\System\Snippet\Service\TranslationLoader;
use Shopware\Core\System\Snippet\Service\TranslationSourceResolver;
use Shopware\Core\System\Snippet\SnippetException;
use Shopware\Core\System\Snippet\Struct\TranslationConfig;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\Tests\Unit\Core\System\Snippet\Mock\TestPlugin;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Path;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(TranslationLoader::class)]
class TranslationLoaderTest extends TestCase
{
    /**
     * @var \Closure(RequestInterface): (ResponseInterface|PromiseInterface)
     */
    private \Closure $respond;

    /**
     * @var list<string>
     */
    private array $requestedUrls = [];

    private FlySystem $flysystem;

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

    private IdsCollection $ids;

    private Context $context;

    private TranslationConfig $config;

    private EventDispatcher $eventDispatcher;

    private string $shopwareVersion = '6.7.9999999.9999999-dev';

    protected function setUp(): void
    {
        $this->respond = static fn (): ResponseInterface => new Response(200, [], '["es-ES"]');
        $this->flysystem = new FlySystem(new InMemoryFilesystemAdapter(), ['public_url' => 'http://localhost:8000']);
        $this->context = Context::createDefaultContext();
        $this->eventDispatcher = new EventDispatcher();
        $this->ids = new IdsCollection();
        $this->languageRepository = StaticEntityRepository::of(LanguageCollection::class, [$this->getSearchResult('language')]);
        $this->localeRepository = StaticEntityRepository::of(LocaleCollection::class, [$this->getSearchResult('locale')]);
        $this->snippetSetRepository = StaticEntityRepository::of(SnippetSetCollection::class, [$this->getSearchResult('snippet-set')]);
        $this->config = new TranslationConfig(
            new Uri('http://localhost:8000'),
            ['es-ES'],
            ['SwagPublisher'],
            new LanguageDtoCollection([new Language('es-ES', 'Español')]),
            new PluginMappingCollection(),
            new Uri('http://localhost:8000/metadata.json'),
            ['it-IT'],
        );
    }

    public function testLoadThrowsExceptionIfLanguageDoesNotExist(): void
    {
        $loader = $this->getTranslationLoader();

        static::expectException(SnippetException::class);
        $loader->load('non-existent-language', $this->context);
    }

    public function testLoadThrowsExceptionIfProvidedLocaleDoesNotExist(): void
    {
        $this->localeRepository = StaticEntityRepository::of(LocaleCollection::class, [$this->getEmptySearchResult()]);

        $loader = $this->getTranslationLoader();

        $this->expectExceptionObject(SnippetException::localeDoesNotExist('es-ES'));
        $loader->load('es-ES', $this->context);
    }

    public function testLoadThrowsExceptionIfRemoteServerReturnsNon404(): void
    {
        $this->respond = static fn (): ResponseInterface => new Response(500);

        $loader = $this->getTranslationLoader();

        static::expectException(GuzzleException::class);
        static::expectExceptionCode(500);
        $loader->load('es-ES', $this->context);
    }

    public function testLoadSkips404RemoteFiles(): void
    {
        $this->respond = static function (RequestInterface $request): ResponseInterface {
            if (str_ends_with($request->getUri()->getPath(), 'administration.json')) {
                return new Response(404);
            }

            return new Response(200, [], '["es-ES"]');
        };

        $loader = $this->getTranslationLoader();
        $loader->load('es-ES', $this->context);

        $writtenFiles = $this->flysystem->listContents(TranslationLoader::TRANSLATION_DIR, true)
            ->filter(static fn ($item) => $item->isFile())
            ->map(static fn ($item) => $item->path())
            ->toArray();

        static::assertCount(3, $writtenFiles);
        foreach ($writtenFiles as $file) {
            static::assertStringNotContainsString('administration.json', $file);
        }
    }

    public function testLoadFetchesCoreAndPluginSnippets(): void
    {
        $loader = $this->getTranslationLoader();
        $loader->load('es-ES', $this->context);

        $writtenFiles = $this->flysystem->listContents(TranslationLoader::TRANSLATION_DIR, true)
            ->filter(static fn ($item) => $item->isFile())
            ->map(static fn ($item) => $item->path())
            ->toArray();

        static::assertCount(5, $writtenFiles);

        $shopwarePath = Path::join(TranslationLoader::TRANSLATION_DIR, TranslationLoader::TRANSLATION_LOCALE_SUB_DIR, 'es-ES', 'Platform');
        $shopwarePath = mb_ltrim($shopwarePath, '/\\');
        $pluginPath = Path::join(TranslationLoader::TRANSLATION_DIR, TranslationLoader::TRANSLATION_LOCALE_SUB_DIR, 'es-ES', 'Plugins', 'SwagPublisher');
        $pluginPath = mb_ltrim($pluginPath, '/\\');

        $expectedFiles = [
            $shopwarePath . '/administration.json',
            $shopwarePath . '/messages.es-ES.base.json',
            $shopwarePath . '/storefront.json',
            $pluginPath . '/storefront.json',
            $pluginPath . '/administration.json',
        ];
        sort($writtenFiles);
        sort($expectedFiles);

        static::assertSame($expectedFiles, $writtenFiles);
    }

    public function testDownloadRequestsTheFilesOfThePackageTheInstallationReadsFrom(): void
    {
        $this->shopwareVersion = '6.7.16.2';
        $this->config = new TranslationConfig(
            new Uri('http://localhost:8000'),
            ['es-ES'],
            [],
            new LanguageDtoCollection([new Language('es-ES', 'Español')]),
            new PluginMappingCollection(),
            new Uri('http://localhost:8000/metadata.json'),
            [],
            packageFilesUrl: new Uri('http://localhost:8000/packages'),
        );

        $this->getTranslationLoader()->download('es-ES');

        $requestedUrls = $this->requestedUrls;
        sort($requestedUrls);

        static::assertSame([
            'http://localhost:8000/packages/v6.7.16.2/translations/es-ES/Platform/Administration/administration.json',
            'http://localhost:8000/packages/v6.7.16.2/translations/es-ES/Platform/Core/messages.json',
            'http://localhost:8000/packages/v6.7.16.2/translations/es-ES/Platform/Storefront/storefront.json',
        ], $requestedUrls);
    }

    public function testDownloadRequestsEachFileFromItsPathInTheRepository(): void
    {
        $this->getTranslationLoader()->download('es-ES');

        $expectedUrls = [
            'http://localhost:8000/es-ES/Platform/Administration/administration.json',
            'http://localhost:8000/es-ES/Platform/Core/messages.json',
            'http://localhost:8000/es-ES/Platform/Storefront/storefront.json',
            'http://localhost:8000/es-ES/Plugins/SwagPublisher/Administration/administration.json',
            'http://localhost:8000/es-ES/Plugins/SwagPublisher/Storefront/storefront.json',
        ];
        $requestedUrls = $this->requestedUrls;
        sort($requestedUrls);

        static::assertSame($expectedUrls, $requestedUrls);
    }

    public function testDownloadKeepsAtMostTenRequestsInFlight(): void
    {
        $this->config = new TranslationConfig(
            new Uri('http://localhost:8000'),
            ['es-ES'],
            ['PluginA', 'PluginB', 'PluginC', 'PluginD', 'PluginE', 'PluginF'],
            new LanguageDtoCollection([new Language('es-ES', 'Español')]),
            new PluginMappingCollection(),
            new Uri('http://localhost:8000/metadata.json'),
            ['it-IT'],
        );

        $inFlight = 0;
        $maxInFlight = 0;

        $this->respond = static function () use (&$inFlight, &$maxInFlight): PromiseInterface {
            ++$inFlight;
            $maxInFlight = max($maxInFlight, $inFlight);

            $pendingResponse = new Promise(static function () use (&$pendingResponse, &$inFlight): void {
                --$inFlight;
                static::assertInstanceOf(Promise::class, $pendingResponse);
                $pendingResponse->resolve(new Response(200, [], '{}'));
            });

            return $pendingResponse;
        };

        $this->getTranslationLoader()->download('es-ES');

        static::assertSame(10, $maxInFlight);
        static::assertCount(15, $this->requestedUrls);
    }

    public function testDownloadWritesTheOtherFilesWhenOneRequestFails(): void
    {
        $this->respond = static function (RequestInterface $request): ResponseInterface {
            if (str_ends_with($request->getUri()->getPath(), 'Core/messages.json')) {
                return new Response(500);
            }

            return new Response(200, [], '{}');
        };

        $loader = $this->getTranslationLoader();

        try {
            $loader->download('es-ES');
            static::fail('A failed request must be thrown');
        } catch (GuzzleException $e) {
            static::assertSame(500, $e->getCode());
        }

        static::assertCount(5, $this->requestedUrls);
        static::assertTrue($this->flysystem->fileExists(Path::join($loader->getLocalePath('es-ES'), 'Platform', 'storefront.json')));
        static::assertFalse($this->flysystem->fileExists(Path::join($loader->getLocalePath('es-ES'), 'Platform', 'messages.es-ES.base.json')));
    }

    public function testLoadCreatesLanguageAndSnippetSet(): void
    {
        $this->languageRepository = StaticEntityRepository::of(LanguageCollection::class, [$this->getEmptySearchResult()]);
        $this->snippetSetRepository = StaticEntityRepository::of(SnippetSetCollection::class, [$this->getEmptySearchResult()]);

        $loader = $this->getTranslationLoader();
        $loader->load('es-ES', $this->context);

        $createdLanguages = array_shift($this->languageRepository->creates);
        static::assertIsArray($createdLanguages);
        static::assertCount(1, $createdLanguages);

        $language = array_shift($createdLanguages);
        static::assertIsArray($language);
        static::assertSame('Español', $language['name']);
        static::assertSame($this->ids->get('locale'), $language['localeId']);
        static::assertTrue($language['active']);

        $createdSnippetSets = array_shift($this->snippetSetRepository->creates);
        static::assertIsArray($createdSnippetSets);
        static::assertCount(1, $createdSnippetSets);

        $snippetSet = array_shift($createdSnippetSets);
        static::assertIsArray($snippetSet);
        static::assertSame('BASE es-ES', $snippetSet['name']);
        static::assertSame('es-ES', $snippetSet['iso']);
        static::assertSame('messages.es-ES', $snippetSet['baseFile']);
    }

    public function testTranslationDirectoryIsCreatedIfNotExists(): void
    {
        $loader = $this->getTranslationLoader();

        static::assertFalse($this->flysystem->directoryExists(TranslationLoader::TRANSLATION_DIR));
        $loader->load('es-ES', $this->context);

        $expectedDirectories = [
            'translation/locale/es-ES/Platform',
            'translation/locale/es-ES/Plugins/SwagPublisher',
        ];

        foreach ($expectedDirectories as $directory) {
            static::assertTrue($this->flysystem->directoryExists($directory));
        }
    }

    public function testGetLocalePath(): void
    {
        $loader = $this->getTranslationLoader();
        static::assertSame('', $loader->getLocalePath('_not-a-locale_'));
        static::assertSame('/translation/locale/de-DE', $loader->getLocalePath('de-DE'));
    }

    /**
     * @deprecated tag:v6.8.0 - will be removed with tested method
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testPluginTranslationExists(): void
    {
        $loader = $this->getTranslationLoader();

        $existingPlugin = new TestPlugin(true, '');
        $existingPlugin->setName('SwagPublisher');
        $this->flysystem->createDirectory($loader->getLocalePath('de-DE') . '/Plugins/SwagPublisher');

        $noLocaleBasePathPlugin = new TestPlugin(true, '');
        $noLocaleBasePathPlugin->setName('NoLocaleBasePathExists');

        static::assertTrue($loader->pluginTranslationExists($existingPlugin));
        static::assertFalse($loader->pluginTranslationExists($noLocaleBasePathPlugin));
    }

    public function testPluginTranslationExistsForLocale(): void
    {
        $loader = $this->getTranslationLoader();

        $existingPlugin = new TestPlugin(true, '');
        $existingPlugin->setName('SwagPublisher');
        $this->flysystem->createDirectory($loader->getLocalePath('de-DE') . '/Plugins/SwagPublisher');

        static::assertTrue($loader->pluginTranslationExistsForLocale($existingPlugin, 'de-DE'));
        static::assertFalse($loader->pluginTranslationExistsForLocale($existingPlugin, 'en-GB'));
    }

    public function testGetLocalePathBypassesValidatorForAllowedPseudoLocale(): void
    {
        $loader = $this->getTranslationLoader();
        static::assertSame('/translation/locale/ach-UG', $loader->getLocalePath('ach-UG'));
    }

    public function testLoadCreatesPseudoLocaleEntryWhenMissing(): void
    {
        $this->config = new TranslationConfig(
            new Uri('http://localhost:8000'),
            ['ach-UG'],
            [],
            new LanguageDtoCollection([new Language('ach-UG', 'Acholi (Pseudo Language)')]),
            new PluginMappingCollection(),
            new Uri('http://localhost:8000/metadata.json'),
            [],
        );
        $this->localeRepository = StaticEntityRepository::of(LocaleCollection::class, [
            $this->getEmptySearchResult(),
            $this->getSearchResult('locale'),
        ]);
        $this->languageRepository = StaticEntityRepository::of(LanguageCollection::class, [$this->getEmptySearchResult()]);
        $this->snippetSetRepository = StaticEntityRepository::of(SnippetSetCollection::class, [$this->getEmptySearchResult()]);

        $loader = $this->getTranslationLoader();
        $loader->load('ach-UG', $this->context);

        static::assertCount(1, $this->localeRepository->creates);
        $createdLocales = $this->localeRepository->creates[0];
        static::assertIsArray($createdLocales);
        static::assertCount(1, $createdLocales);

        $locale = $createdLocales[0];
        static::assertIsArray($locale);
        static::assertSame('ach-UG', $locale['code']);
        static::assertArrayHasKey('translations', $locale);
        $translation = $locale['translations'][Defaults::LANGUAGE_SYSTEM];
        static::assertSame('Acholi', $translation['name']);
        static::assertSame('Pseudo Language', $translation['territory']);
    }

    public function testLoadStillThrowsForUnknownNonPseudoLocale(): void
    {
        $this->localeRepository = StaticEntityRepository::of(LocaleCollection::class, [$this->getEmptySearchResult()]);

        $loader = $this->getTranslationLoader();

        $this->expectExceptionObject(SnippetException::localeDoesNotExist('es-ES'));
        $loader->load('es-ES', $this->context);
    }

    public function testPluginTranslationExistsWorksWithMappedPlugin(): void
    {
        $pluginMapping = new PluginMappingCollection();
        $pluginMapping->add(new PluginMapping('SwagPaypal', 'MappedName'));
        $this->config = new TranslationConfig(
            new Uri('http://localhost:8000'),
            ['es-ES'],
            ['SwagPaypal'],
            new LanguageDtoCollection([new Language('es-ES', 'Español')]),
            $pluginMapping,
            new Uri('http://localhost:8000/metadata.json'),
            ['it-IT'],
        );
        $loader = $this->getTranslationLoader();

        $mappedNamePlugin = new TestPlugin(true, '');
        $mappedNamePlugin->setName('SwagPaypal');

        $this->flysystem->createDirectory($loader->getLocalePath('de-DE') . '/Plugins/SwagPaypal');
        static::assertFalse($loader->pluginTranslationExistsForLocale($mappedNamePlugin, 'de-DE'));

        // the negative result is memoized, so the loader must be reset to observe the newly installed translation
        $this->flysystem->createDirectory($loader->getLocalePath('de-DE') . '/Plugins/MappedName');
        $loader->reset();
        static::assertTrue($loader->pluginTranslationExistsForLocale($mappedNamePlugin, 'de-DE'));
    }

    public function testPluginTranslationExistsForLocaleMemoizesPositiveResult(): void
    {
        $loader = $this->getTranslationLoader();

        $existingPlugin = new TestPlugin(true, '');
        $existingPlugin->setName('SwagPublisher');

        $pluginPath = $loader->getLocalePath('de-DE') . '/Plugins/SwagPublisher';
        $this->flysystem->createDirectory($pluginPath);

        static::assertTrue($loader->pluginTranslationExistsForLocale($existingPlugin, 'de-DE'));

        // the directory is removed on the filesystem, but the memoized result must be reused without a new remote check
        $this->flysystem->deleteDirectory($pluginPath);
        static::assertTrue($loader->pluginTranslationExistsForLocale($existingPlugin, 'de-DE'));

        // reset() drops the memoized lookup so the next call reflects the current filesystem state again
        $loader->reset();
        static::assertFalse($loader->pluginTranslationExistsForLocale($existingPlugin, 'de-DE'));
    }

    public function testPluginTranslationExistsForLocaleMemoizesNegativeResult(): void
    {
        $loader = $this->getTranslationLoader();

        $existingPlugin = new TestPlugin(true, '');
        $existingPlugin->setName('SwagPublisher');

        $pluginPath = $loader->getLocalePath('de-DE') . '/Plugins/SwagPublisher';

        static::assertFalse($loader->pluginTranslationExistsForLocale($existingPlugin, 'de-DE'));

        // the directory is created on the filesystem, but the memoized negative result must be reused without a new check
        $this->flysystem->createDirectory($pluginPath);
        static::assertFalse($loader->pluginTranslationExistsForLocale($existingPlugin, 'de-DE'));

        // reset() drops the memoized lookup so the next call reflects the current filesystem state again
        $loader->reset();
        static::assertTrue($loader->pluginTranslationExistsForLocale($existingPlugin, 'de-DE'));
    }

    public function testLoadCreatesLanguageWithActiveFalseWhenSkipped(): void
    {
        $this->languageRepository = StaticEntityRepository::of(LanguageCollection::class, [$this->getEmptySearchResult()]);
        $this->snippetSetRepository = StaticEntityRepository::of(SnippetSetCollection::class, [$this->getEmptySearchResult()]);

        $loader = $this->getTranslationLoader();
        $loader->load('es-ES', $this->context, false); // activate = false

        $createdLanguages = array_shift($this->languageRepository->creates);
        static::assertIsArray($createdLanguages);
        static::assertCount(1, $createdLanguages);

        $language = array_shift($createdLanguages);
        static::assertIsArray($language);
        static::assertSame('Español', $language['name']);
        static::assertSame($this->ids->get('locale'), $language['localeId']);
        static::assertFalse($language['active']);
    }

    public function testSnippetSetOnlyCreatedOnce(): void
    {
        $this->localeRepository = StaticEntityRepository::of(LocaleCollection::class, [
            $this->getSearchResult('locale'),
            $this->getSearchResult('locale'),
        ]);

        $this->languageRepository = StaticEntityRepository::of(LanguageCollection::class, [
            $this->getSearchResult('language'),
            $this->getSearchResult('language'),
        ]);

        $this->snippetSetRepository = StaticEntityRepository::of(SnippetSetCollection::class, [
            $this->getEmptySearchResult(),
            $this->getSearchResult('snippet-set'),
        ]);

        $loader = $this->getTranslationLoader();

        $loader->load('es-ES', $this->context);

        static::assertCount(1, $this->snippetSetRepository->creates);
        $createdSnippetSets = $this->snippetSetRepository->creates[0];
        static::assertIsArray($createdSnippetSets);
        static::assertCount(1, $createdSnippetSets);

        $loader->load('es-ES', $this->context);
        static::assertCount(1, $this->snippetSetRepository->creates);
    }

    public function testGetDecoratedThrowsException(): void
    {
        static::expectException(DecorationPatternException::class);
        $this->getTranslationLoader()->getDecorated();
    }

    public function testLoadDispatchesEvent(): void
    {
        $dispatched = null;
        $this->eventDispatcher->addListener(
            TranslationLoadedEvent::class,
            static function (TranslationLoadedEvent $event) use (&$dispatched): void {
                $dispatched = $event;
            }
        );

        $this->getTranslationLoader()->load('es-ES', $this->context);

        static::assertInstanceOf(TranslationLoadedEvent::class, $dispatched);
        static::assertSame('es-ES', $dispatched->getLocale());
        static::assertSame($this->context, $dispatched->getContext());
    }

    public function testLinkCreatesLanguageAndSnippetSetWithoutDownloading(): void
    {
        $this->languageRepository = StaticEntityRepository::of(LanguageCollection::class, [$this->getEmptySearchResult()]);
        $this->snippetSetRepository = StaticEntityRepository::of(SnippetSetCollection::class, [$this->getEmptySearchResult()]);

        $loader = $this->getTranslationLoader();
        $this->flysystem->write(Path::join($loader->getLocalePath('es-ES'), 'Platform', 'storefront.json'), '{}');

        $loader->link('es-ES', $this->context);

        $createdLanguages = array_shift($this->languageRepository->creates);
        static::assertIsArray($createdLanguages);
        static::assertCount(1, $createdLanguages);

        $language = array_shift($createdLanguages);
        static::assertIsArray($language);
        static::assertSame('Español', $language['name']);
        static::assertSame($this->ids->get('locale'), $language['localeId']);
        static::assertTrue($language['active']);

        $createdSnippetSets = array_shift($this->snippetSetRepository->creates);
        static::assertIsArray($createdSnippetSets);
        static::assertCount(1, $createdSnippetSets);

        $snippetSet = array_shift($createdSnippetSets);
        static::assertIsArray($snippetSet);
        static::assertSame('BASE es-ES', $snippetSet['name']);
        static::assertSame('messages.es-ES', $snippetSet['baseFile']);

        $files = $this->flysystem->listContents(TranslationLoader::TRANSLATION_DIR, true)
            ->filter(static fn ($item) => $item->isFile())
            ->toArray();
        static::assertCount(1, $files, 'link() must not write any translation file');
        static::assertSame([], $this->requestedUrls, 'link() must not contact the translation repository');
    }

    public function testLinkCreatesLanguageWithActiveFalseWhenSkipped(): void
    {
        $this->languageRepository = StaticEntityRepository::of(LanguageCollection::class, [$this->getEmptySearchResult()]);
        $this->snippetSetRepository = StaticEntityRepository::of(SnippetSetCollection::class, [$this->getEmptySearchResult()]);

        $loader = $this->getTranslationLoader();
        $this->flysystem->write(Path::join($loader->getLocalePath('es-ES'), 'Platform', 'storefront.json'), '{}');

        $loader->link('es-ES', $this->context, activate: false);

        $createdLanguages = array_shift($this->languageRepository->creates);
        static::assertIsArray($createdLanguages);

        $language = array_shift($createdLanguages);
        static::assertIsArray($language);
        static::assertFalse($language['active']);
    }

    public function testLinkDispatchesEvent(): void
    {
        $dispatched = null;
        $this->eventDispatcher->addListener(
            TranslationLoadedEvent::class,
            static function (TranslationLoadedEvent $event) use (&$dispatched): void {
                $dispatched = $event;
            }
        );

        $loader = $this->getTranslationLoader();
        $this->flysystem->write(Path::join($loader->getLocalePath('es-ES'), 'Platform', 'storefront.json'), '{}');

        $loader->link('es-ES', $this->context);

        static::assertInstanceOf(TranslationLoadedEvent::class, $dispatched);
        static::assertSame('es-ES', $dispatched->getLocale());
        static::assertSame($this->context, $dispatched->getContext());
    }

    public function testLinkThrowsExceptionIfLanguageDoesNotExist(): void
    {
        $this->expectExceptionObject(SnippetException::languageDoesNotExist('non-existent-language'));
        $this->getTranslationLoader()->link('non-existent-language', $this->context);
    }

    public function testLinkThrowsExceptionIfNoTranslationFilesExist(): void
    {
        $this->expectExceptionObject(SnippetException::translationsUnavailable(['es-ES']));
        $this->getTranslationLoader()->link('es-ES', $this->context);
    }

    public function testLinkThrowsExceptionIfTheLocaleDirectoryHoldsNoFile(): void
    {
        $loader = $this->getTranslationLoader();

        $this->flysystem->createDirectory(Path::join($loader->getLocalePath('es-ES'), 'Platform'));

        $this->expectExceptionObject(SnippetException::translationsUnavailable(['es-ES']));
        $loader->link('es-ES', $this->context);
    }

    public function testHasTranslationFilesRequiresAtLeastOneFile(): void
    {
        $loader = $this->getTranslationLoader();

        static::assertFalse($loader->hasTranslationFiles('es-ES'));

        $this->flysystem->createDirectory(Path::join($loader->getLocalePath('es-ES'), 'Platform'));
        static::assertFalse($loader->hasTranslationFiles('es-ES'), 'An empty directory must not count as present translations');

        $this->flysystem->write(Path::join($loader->getLocalePath('es-ES'), 'Platform', 'storefront.json'), '{}');
        static::assertTrue($loader->hasTranslationFiles('es-ES'));
    }

    public function testHasTranslationFilesReturnsFalseForMalformedLocale(): void
    {
        $loader = $this->getTranslationLoader();
        $this->flysystem->write(Path::join($loader->getLocalePath('es-ES'), 'Platform', 'storefront.json'), '{}');

        // getLocalePath() yields '' here, which must not be read as "every file on the filesystem"
        static::assertFalse($loader->hasTranslationFiles('_not-a-locale_'));
    }

    private function getTranslationLoader(): TranslationLoader
    {
        return new TranslationLoader(
            translationWriter: $this->flysystem,
            languageRepository: $this->languageRepository,
            localeRepository: $this->localeRepository,
            snippetSetRepository: $this->snippetSetRepository,
            client: new Client(['handler' => HandlerStack::create(function (RequestInterface $request): PromiseInterface {
                $this->requestedUrls[] = (string) $request->getUri();
                $stubbedResponse = ($this->respond)($request);

                return $stubbedResponse instanceof PromiseInterface ? $stubbedResponse : Create::promiseFor($stubbedResponse);
            })]),
            config: $this->config,
            eventDispatcher: $this->eventDispatcher,
            sourceResolver: new TranslationSourceResolver(
                $this->config,
                static::createStub(ClientInterface::class),
                new ArrayAdapter(),
                shopwareVersion: $this->shopwareVersion,
                releasePackageEnforced: true,
                systemConfigService: new StaticSystemConfigService(),
                filesystem: $this->flysystem,
            ),
        );
    }

    private function getSearchResult(string $entity): IdSearchResult
    {
        $id = $this->ids->get($entity);

        return new IdSearchResult(
            1,
            [$id => [
                'data' => [],
                'primaryKey' => $id,
            ]],
            new Criteria(),
            $this->context
        );
    }

    private function getEmptySearchResult(): IdSearchResult
    {
        return new IdSearchResult(
            0,
            [],
            new Criteria(),
            $this->context
        );
    }
}
