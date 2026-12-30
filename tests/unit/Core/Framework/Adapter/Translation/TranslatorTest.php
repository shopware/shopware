<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Translation;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Adapter\Translation\Translator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;
use Shopware\Core\System\Snippet\SnippetService;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\Formatter\MessageFormatter;
use Symfony\Component\Translation\Formatter\MessageFormatterInterface;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\Translator as SymfonyTranslator;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Translator::class)]
class TranslatorTest extends TestCase
{
    #[DataProvider('getCatalogueRequestProvider')]
    public function testGetCatalogueIsCachedCorrectly(?string $snippetSetId, ?Request $request, ?string $expectedCacheKey, ?string $injectSalesChannelId = null): void
    {
        $decorated = static::createStub(SymfonyTranslator::class);
        $originCatalogue = new MessageCatalogue('en-GB', [
            'messages' => [
                'global.title' => 'This is a title',
                'global.summary' => 'This is a summary',
            ],
        ]);

        $decorated->method('getCatalogue')->willReturn($originCatalogue);
        $decorated->method('getLocale')->willReturn('en-GB');

        $requestStack = new RequestStack();

        if ($request instanceof Request) {
            $requestStack->push($request);
        }

        $cache = $this->createMock(CacheInterface::class);

        $snippetServiceMock = $this->createMock(SnippetService::class);

        if ($expectedCacheKey !== null) {
            $snippetServiceMock->expects($this->once())->method('getStorefrontSnippets')->willReturn([
                'global.title' => 'This is overrided title',
                'global.description' => 'Description',
            ]);
        } else {
            $snippetServiceMock->expects($this->never())->method('getStorefrontSnippets');
        }

        $localeCodeProvider = static::createStub(LanguageLocaleCodeProvider::class);
        $localeCodeProvider->method('getLocaleForLanguageId')->willReturn('en-GB');

        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([$snippetSetId]);

        $translator = new Translator(
            $decorated,
            $requestStack,
            $cache,
            static::createStub(MessageFormatterInterface::class),
            'prod',
            $connection,
            $localeCodeProvider,
            $snippetServiceMock,
            static::createStub(CacheTagCollector::class),
        );

        // Items handed out by a tag-aware pool accept tags, which the catalogue loader adds
        $item = (new TagAwareAdapter(new ArrayAdapter()))->getItem('translation');

        $cache->expects($expectedCacheKey ? $this->once() : $this->never())->method('get')->willReturnCallback(static function (string $key, callable $callback) use ($expectedCacheKey, $item) {
            static::assertSame($expectedCacheKey, $key);

            return $callback($item);
        });

        if ($injectSalesChannelId) {
            $translator->injectSettings($injectSalesChannelId, Uuid::randomHex(), 'en-GB', Context::createDefaultContext());
        }

        // No snippet is added
        if ($expectedCacheKey === null) {
            $catalogue = $translator->getCatalogue('en-GB');

            static::assertSame($originCatalogue, $catalogue);

            return;
        }

        $catalogue = $translator->getCatalogue('en-GB');

        static::assertNotSame($originCatalogue, $catalogue);
        static::assertSame([
            'global.title' => 'This is overrided title',
            'global.summary' => 'This is a summary',
            'global.description' => 'Description',
        ], $catalogue->all('messages'));
    }

    /**
     * @param string[] $dbSnippetSetIds
     */
    #[DataProvider('getSnippetSetIdRequestProvider')]
    public function testGetSnippetId(array $dbSnippetSetIds, ?string $expectedSnippetSetId, ?string $locale, ?string $requestSnippetSetId): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(self::createRequest(null, $requestSnippetSetId));

        $connection = $this->createMock(Connection::class);
        $connection->expects($locale ? $this->once() : $this->never())->method('fetchFirstColumn')->willReturn($dbSnippetSetIds);

        $translator = new Translator(
            static::createStub(SymfonyTranslator::class),
            $requestStack,
            static::createStub(CacheInterface::class),
            static::createStub(MessageFormatterInterface::class),
            'prod',
            $connection,
            static::createStub(LanguageLocaleCodeProvider::class),
            static::createStub(SnippetService::class),
            static::createStub(CacheTagCollector::class),
        );

        $snippetSetId = $translator->getSnippetSetId($locale);

        static::assertSame($expectedSnippetSetId, $snippetSetId);

        // double call to make sure caching works
        $snippetSetId = $translator->getSnippetSetId($locale);

        static::assertSame($expectedSnippetSetId, $snippetSetId);
    }

    public function testGetSnippetIdUsingInjectSetting(): void
    {
        $requestStack = new RequestStack();
        $domainSnippetSetId = Uuid::randomHex();
        $injectSnippetSetId = Uuid::randomHex();

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly(3))->method('fetchFirstColumn')->willReturn([$injectSnippetSetId, $domainSnippetSetId]);

        $key1 = \sprintf('translation.catalog.%s.%s', TestDefaults::SALES_CHANNEL, $injectSnippetSetId);
        $key2 = \sprintf('translation.catalog.%s.%s', TestDefaults::SALES_CHANNEL, $domainSnippetSetId);
        $snippetService = $this->createMock(SnippetService::class);
        $snippetService->expects($this->once())->method('findSnippetSetId')->with(TestDefaults::SALES_CHANNEL, Defaults::LANGUAGE_SYSTEM, 'en-GB')->willReturn($injectSnippetSetId);

        $translator = new Translator(
            static::createStub(SymfonyTranslator::class),
            $requestStack,
            new ArrayCache([
                $key1 => [],
                $key2 => [],
            ]),
            static::createStub(MessageFormatterInterface::class),
            'prod',
            $connection,
            static::createStub(LanguageLocaleCodeProvider::class),
            $snippetService,
            static::createStub(CacheTagCollector::class),
        );

        $translator->injectSettings(TestDefaults::SALES_CHANNEL, Defaults::LANGUAGE_SYSTEM, 'en-GB', Context::createDefaultContext());

        static::assertSame($injectSnippetSetId, $translator->getSnippetSetId('en-GB'));

        // prioritize snippet from sales channel domain if set
        $requestStack->push(self::createRequest(TestDefaults::SALES_CHANNEL, $domainSnippetSetId));
        $translator->reset();
        static::assertSame($domainSnippetSetId, $translator->getSnippetSetId('en-GB'));
    }

    public function testTranslationWithoutInjectionDoesNotLookLikeInjectedSettings(): void
    {
        $resolvedSnippetSetId = Uuid::randomHex();
        $injectedSnippetSetId = Uuid::randomHex();

        $decorated = static::createStub(SymfonyTranslator::class);
        $decorated->method('getCatalogue')->willReturn(new MessageCatalogue('en-GB', [
            'messages' => ['document.date' => 'Date %date%'],
        ]));
        $decorated->method('getLocale')->willReturn('en-GB');

        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([$resolvedSnippetSetId]);

        $snippetService = static::createStub(SnippetService::class);
        $snippetService->method('findSnippetSetId')->willReturn($injectedSnippetSetId);
        $snippetService->method('getStorefrontSnippets')->willReturn([]);

        $cacheTagCollector = $this->createMock(CacheTagCollector::class);
        $cacheTagCollector->expects($this->once())
            ->method('addTag')
            ->with(Translator::tag($resolvedSnippetSetId));

        $translator = new Translator(
            $decorated,
            new RequestStack(),
            new TagAwareAdapter(new ArrayAdapter()),
            new MessageFormatter(),
            'prod',
            $connection,
            static::createStub(LanguageLocaleCodeProvider::class),
            $snippetService,
            $cacheTagCollector,
        );

        // A plain translation, e.g. by an extension in CLI context, resolves the snippet set of the current locale
        static::assertSame('Date 2000-01-01', $translator->trans('document.date', ['%date%' => '2000-01-01']));
        static::assertNull($translator->getSnippetSetId(), 'A resolved snippet set must not be reported as injected setting');

        $translator->injectSettings(TestDefaults::SALES_CHANNEL, Defaults::LANGUAGE_SYSTEM, 'de-DE', Context::createDefaultContext());
        static::assertSame($injectedSnippetSetId, $translator->getSnippetSetId());

        $translator->resetInjection();
        static::assertNull($translator->getSnippetSetId());
    }

    public function testInjectedSnippetSetIsUsedAfterSameLocaleWasResolvedWithoutInjection(): void
    {
        $defaultSnippetSetId = Uuid::randomHex();
        $injectedSnippetSetId = Uuid::randomHex();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([$defaultSnippetSetId, $injectedSnippetSetId]);

        $snippetService = static::createStub(SnippetService::class);
        $snippetService->method('findSnippetSetId')->willReturn($injectedSnippetSetId);
        $snippetService->method('getStorefrontSnippets')->willReturn([]);

        $translator = new Translator(
            static::createStub(SymfonyTranslator::class),
            new RequestStack(),
            new TagAwareAdapter(new ArrayAdapter()),
            static::createStub(MessageFormatterInterface::class),
            'prod',
            $connection,
            static::createStub(LanguageLocaleCodeProvider::class),
            $snippetService,
            static::createStub(CacheTagCollector::class),
        );

        // A plain translation resolves the first snippet set of the locale
        static::assertSame($defaultSnippetSetId, $translator->getSnippetSetId('en-GB'));

        $translator->injectSettings(TestDefaults::SALES_CHANNEL, Defaults::LANGUAGE_SYSTEM, 'en-GB', Context::createDefaultContext());
        static::assertSame($injectedSnippetSetId, $translator->getSnippetSetId('en-GB'));

        $translator->resetInjection();
        static::assertSame($defaultSnippetSetId, $translator->getSnippetSetId('en-GB'));
    }

    public function testResetRestoresConfiguredFallbackLocalesAndLocale(): void
    {
        $decorated = $this->createMock(SymfonyTranslator::class);
        $decorated->method('getLocale')->willReturn('en_GB');
        $decorated->method('getFallbackLocales')->willReturn(['de-DE', 'en-GB', 'en']);

        $fallbackLocales = [];
        $decorated->expects($this->exactly(2))
            ->method('setFallbackLocales')
            ->willReturnCallback(static function (array $locales) use (&$fallbackLocales): void {
                $fallbackLocales[] = $locales;
            });

        $decorated->expects($this->once())
            ->method('setLocale')
            ->with('en_GB');

        $translator = new Translator(
            $decorated,
            new RequestStack(),
            static::createStub(CacheInterface::class),
            static::createStub(MessageFormatterInterface::class),
            'prod',
            static::createStub(Connection::class),
            static::createStub(LanguageLocaleCodeProvider::class),
            static::createStub(SnippetService::class),
            static::createStub(CacheTagCollector::class),
        );

        $translator->reset();

        static::assertSame([[], ['de_DE', 'en_GB', 'en']], $fallbackLocales);
    }

    public function testInjectedSalesChannelsWithTheSameSnippetSetGetTheirOwnThemeSnippets(): void
    {
        $snippetSetId = Uuid::randomHex();
        $salesChannelA = Uuid::randomHex();
        $salesChannelB = Uuid::randomHex();
        $snippetLoads = [];
        $translator = $this->createTranslatorWithSnippetsPerSalesChannel(
            $snippetSetId,
            [$salesChannelA => 'Label of theme A', $salesChannelB => 'Label of theme B'],
            $snippetLoads,
        );

        $translator->injectSettings($salesChannelA, Defaults::LANGUAGE_SYSTEM, 'en-GB', Context::createDefaultContext());
        static::assertSame('Label of theme A', $translator->trans('theme.label'));
        $translator->resetInjection();

        $translator->injectSettings($salesChannelB, Defaults::LANGUAGE_SYSTEM, 'en-GB', Context::createDefaultContext());
        static::assertSame('Label of theme B', $translator->trans('theme.label'));
        $translator->resetInjection();

        static::assertSame([$salesChannelA, $salesChannelB], $snippetLoads);
    }

    public function testRepeatedInjectionOfTheSameSalesChannelReusesTheMergedCatalogue(): void
    {
        $snippetSetId = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();
        $snippetLoads = [];
        $translator = $this->createTranslatorWithSnippetsPerSalesChannel(
            $snippetSetId,
            [$salesChannelId => 'Label of the theme'],
            $snippetLoads,
        );

        for ($i = 0; $i < 3; ++$i) {
            $translator->injectSettings($salesChannelId, Defaults::LANGUAGE_SYSTEM, 'en-GB', Context::createDefaultContext());
            static::assertSame('Label of the theme', $translator->trans('theme.label'));
            $translator->resetInjection();
        }

        static::assertSame([$salesChannelId], $snippetLoads);
    }

    /**
     * @return iterable<string, array<int, string|Request|null>>
     */
    public static function getCatalogueRequestProvider(): iterable
    {
        $snippetSetId = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();

        yield 'without request' => [
            $snippetSetId,
            null,
            \sprintf('translation.catalog.%s.%s-en-GB', 'DEFAULT', $snippetSetId),
        ];
        yield 'without snippetSetId' => [
            null,
            self::createRequest($salesChannelId, null),
            null,
        ];

        yield 'without salesChannelId' => [
            $snippetSetId,
            self::createRequest(null, $snippetSetId),
            \sprintf('translation.catalog.%s.%s-en-GB', 'DEFAULT', $snippetSetId),
        ];

        yield 'with injectSettings' => [
            $snippetSetId,
            null,
            \sprintf('translation.catalog.%s.%s-en-GB', $salesChannelId, $snippetSetId),
            $salesChannelId, // Inject salesChannelId using injectSettings method
        ];
    }

    /**
     * @return iterable<string, array<string, string|string[]|null>>
     */
    public static function getSnippetSetIdRequestProvider(): iterable
    {
        $expectedSnippetSetId = Uuid::randomHex();
        $foundSnippetSetId = Uuid::randomHex();

        yield 'without locale and request snippet set id' => [
            'dbSnippetSetIds' => [],
            'expectedSnippetSetId' => null,
            'locale' => null,
            'requestSnippetSetId' => null,
        ];

        yield 'without locale but request snippet set id is set' => [
            'dbSnippetSetIds' => [],
            'expectedSnippetSetId' => $expectedSnippetSetId,
            'locale' => null,
            'requestSnippetSetId' => $expectedSnippetSetId,
        ];

        yield 'with locale and request snippet set id but no matched db record' => [
            'dbSnippetSetIds' => [],
            'expectedSnippetSetId' => $expectedSnippetSetId,
            'locale' => 'de-DE',
            'requestSnippetSetId' => $expectedSnippetSetId,
        ];

        yield 'with locale and there is one set matched' => [
            'dbSnippetSetIds' => [
                $foundSnippetSetId,
            ],
            'expectedSnippetSetId' => $foundSnippetSetId,
            'locale' => 'de-DE',
            'requestSnippetSetId' => $expectedSnippetSetId,
        ];

        yield 'with locale and multiple sets matched, take the first match' => [
            'dbSnippetSetIds' => [
                $foundSnippetSetId,
                Uuid::randomHex(),
            ],
            'expectedSnippetSetId' => $foundSnippetSetId,
            'locale' => 'de-DE',
            'requestSnippetSetId' => $expectedSnippetSetId,
        ];

        yield 'with locale and multiple sets matched, prioritize set from request' => [
            'dbSnippetSetIds' => [
                $foundSnippetSetId,
                $expectedSnippetSetId,
                Uuid::randomHex(),
            ],
            'expectedSnippetSetId' => $expectedSnippetSetId,
            'locale' => 'de-DE',
            'requestSnippetSetId' => $expectedSnippetSetId,
        ];
    }

    /**
     * @param class-string<SymfonyTranslator> $symfonyTranslatorClass
     */
    #[DataProvider('symfonyTranslatorProvider')]
    public function testResetDropsTheSnippetsMergedForASalesChannel(string $symfonyTranslatorClass): void
    {
        $decorated = new $symfonyTranslatorClass('en-GB');
        $decorated->addLoader('array', new ArrayLoader());
        $decorated->addResource('array', ['theme.label' => 'core'], 'en_GB');
        $decorated->setFallbackLocales(['en_GB', 'en']);

        $salesChannelId = Uuid::randomHex();
        $snippetService = static::createStub(SnippetService::class);
        $snippetService->method('findSnippetSetId')->willReturn(Uuid::randomHex());
        $snippetService->method('getStorefrontSnippets')->willReturnCallback(
            static fn (MessageCatalogue $catalogue, string $snippetSetId, ?string $locale, ?string $requestedSalesChannelId): array => $requestedSalesChannelId === $salesChannelId
                ? ['theme.only' => 'Only in the theme']
                : []
        );

        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([]);

        $translator = new Translator(
            $decorated,
            new RequestStack(),
            new TagAwareAdapter(new ArrayAdapter()),
            new MessageFormatter(),
            'prod',
            $connection,
            static::createStub(LanguageLocaleCodeProvider::class),
            $snippetService,
            static::createStub(CacheTagCollector::class),
        );

        $translator->injectSettings($salesChannelId, Defaults::LANGUAGE_SYSTEM, 'en-GB', Context::createDefaultContext());
        static::assertSame('Only in the theme', $translator->trans('theme.only'));

        $translator->reset();

        static::assertSame('theme.only', $translator->trans('theme.only'));
    }

    public static function symfonyTranslatorProvider(): \Generator
    {
        yield 'Symfony translator' => [SymfonyTranslator::class];
        yield 'Symfony translator that keeps its catalogues for unchanged fallback locales' => [CatalogueKeepingSymfonyTranslator::class];
    }

    /**
     * @param array<string, string> $labelBySalesChannel
     * @param list<string> $snippetLoads
     */
    private function createTranslatorWithSnippetsPerSalesChannel(string $snippetSetId, array $labelBySalesChannel, array &$snippetLoads): Translator
    {
        $decorated = static::createStub(SymfonyTranslator::class);
        $decorated->method('getCatalogue')->willReturnCallback(
            static fn (): MessageCatalogue => new MessageCatalogue('en-GB', ['messages' => ['theme.label' => 'core']])
        );
        $decorated->method('getLocale')->willReturn('en-GB');

        $snippetService = static::createStub(SnippetService::class);
        $snippetService->method('findSnippetSetId')->willReturn($snippetSetId);
        $snippetService->method('getStorefrontSnippets')->willReturnCallback(
            static function (MessageCatalogue $catalogue, string $setId, ?string $locale, string $salesChannelId) use ($labelBySalesChannel, &$snippetLoads): array {
                $snippetLoads[] = $salesChannelId;

                return ['theme.label' => $labelBySalesChannel[$salesChannelId] ?? 'unknown'];
            }
        );

        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([$snippetSetId]);

        return new Translator(
            $decorated,
            new RequestStack(),
            new TagAwareAdapter(new ArrayAdapter()),
            new MessageFormatter(),
            'prod',
            $connection,
            static::createStub(LanguageLocaleCodeProvider::class),
            $snippetService,
            static::createStub(CacheTagCollector::class),
        );
    }

    private static function createRequest(?string $salesChannelId, ?string $snippetSetId): Request
    {
        return new Request(
            [],
            [],
            array_filter([
                SalesChannelRequest::ATTRIBUTE_DOMAIN_SNIPPET_SET_ID => $snippetSetId,
                PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID => $salesChannelId,
            ]),
        );
    }
}

/**
 * @internal
 */
class ArrayCache implements CacheInterface
{
    /**
     * @param array<string, array{}> $cacheItems
     */
    public function __construct(private readonly array $cacheItems)
    {
    }

    /**
     * @param array<string, mixed>|null $metadata
     *
     * @return array{}
     */
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): array
    {
        return $this->cacheItems[$key];
    }

    public function delete(string $key): bool
    {
        // Not needed in this test
        return true;
    }
}

/**
 * @internal
 */
class CatalogueKeepingSymfonyTranslator extends SymfonyTranslator
{
    public function setFallbackLocales(array $locales): void
    {
        if ($this->getFallbackLocales() === $locales) {
            return;
        }

        parent::setFallbackLocales($locales);
    }
}
