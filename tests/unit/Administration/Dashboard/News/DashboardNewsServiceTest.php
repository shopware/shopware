<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Administration\Dashboard\News;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Administration\Dashboard\News\DashboardNewsFeedClient;
use Shopware\Administration\Dashboard\News\DashboardNewsItemFilter;
use Shopware\Administration\Dashboard\News\DashboardNewsService;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\App\ActiveAppsLoader;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Store\Authentication\LocaleProvider;
use Shopware\Core\Framework\Util\HtmlSanitizer;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(DashboardNewsService::class)]
class DashboardNewsServiceTest extends TestCase
{
    private const NOW = '2026-12-15T12:00:00+00:00';

    #[DisabledFeatures(['DASHBOARD_NEWS'])]
    public function testFlagOffReturnsNothingAndReadsNeitherTheFeedNorTheUser(): void
    {
        static::assertSame([], $this->createServiceThatReadsNothing(enabled: true)->getItems($this->createContext()));
    }

    public function testSettingOffReturnsNothingAndReadsNeitherTheFeedNorTheUser(): void
    {
        static::assertSame([], $this->createServiceThatReadsNothing(enabled: false)->getItems($this->createContext()));
    }

    public function testUserIsNotReadWhenThereIsNothingToShow(): void
    {
        static::assertSame([], $this->createService($this->createClient([]), $this->createUnusedLocaleProvider())->getItems($this->createContext()));
    }

    public function testResponseInTheLanguageOfTheUserWithEnglishAsFallback(): void
    {
        $context = $this->createContext();
        $localeProvider = $this->createMock(LocaleProvider::class);
        $localeProvider->expects($this->once())->method('getLocaleFromContext')->with($context)->willReturn('de-AT');

        $items = $this->createService($this->createClient($this->loadFixtureItems()), $localeProvider)->getItems($context);

        static::assertSame([
            [
                'id' => 'release-6-7-18',
                'type' => 'highlight',
                'startDate' => '2026-12-10T08:00:00Z',
                'action' => ['url' => 'https://www.shopware.com/en/news/release-6-7-18/'],
                'imageUrl' => 'https://cdn.example.com/news/release-6-7-18.png',
                'category' => 'release',
                'source' => 'Shopware',
                'title' => 'Shopware 6.7.18 ist da',
                'text' => 'Das ist neu in diesem Release. Viel Spaß beim Ausprobieren.',
                'ctaLabel' => 'Mehr erfahren',
                'imageAlt' => 'Release-Banner für Shopware 6.7.18',
            ],
            [
                'id' => 'paypal-checkout-tips',
                'type' => 'row',
                'startDate' => '2026-12-05T08:00:00Z',
                'action' => ['route' => 'sw.extension.config', 'params' => ['namespace' => 'SwagPayPal']],
                'imageUrl' => 'https://cdn.example.com/news/paypal-checkout-tips.png',
                'category' => 'product',
                'source' => 'PayPal',
                'title' => 'Get more from PayPal',
                'text' => 'Check the settings of your PayPal extension.',
                'ctaLabel' => 'Open the settings',
                'imageAlt' => '',
            ],
            [
                'id' => 'store-tips',
                'type' => 'row',
                'startDate' => '2026-12-01T08:00:00Z',
                'action' => ['route' => 'sw.extension.store.landing-page'],
                'title' => 'Find extensions in the Store',
                'text' => 'Add new features to your shop.',
            ],
            [
                'id' => 'unknown-keys',
                'type' => 'row',
                'startDate' => '2026-12-01T08:00:00Z',
                'action' => ['url' => 'https://www.shopware.com/en/news/'],
                'title' => 'Keys from a later version',
                'text' => 'The item shows without its category, its source and the unknown keys.',
            ],
        ], $items);
    }

    /**
     * @param array<string, string> $titles
     * @param list<string> $expectedTitles
     */
    #[DataProvider('translationProvider')]
    public function testTranslationOfTheLocaleThenOfItsLanguageThenEnglish(string $locale, array $titles, array $expectedTitles): void
    {
        $item = $this->createItem('a', '2026-12-01T00:00:00Z');
        $item['translations'] = array_map(static fn (string $title): array => ['title' => $title, 'text' => 'Text'], $titles);

        $items = $this->createService($this->createClient([$item]), $this->createLocaleProvider($locale))->getItems($this->createContext());

        static::assertSame($expectedTitles, array_column($items, 'title'));
    }

    /**
     * @return iterable<string, array{string, array<string, string>, list<string>}>
     */
    public static function translationProvider(): iterable
    {
        yield 'full locale before its language' => ['de-CH', ['en' => 'Hello', 'de' => 'Hallo', 'de-CH' => 'Grüezi'], ['Grüezi']];
        yield 'language when the full locale is missing' => ['de-AT', ['en' => 'Hello', 'de' => 'Hallo', 'de-CH' => 'Grüezi'], ['Hallo']];
        yield 'full locale without its language' => ['de-AT', ['en' => 'Hello', 'de-AT' => 'Servus'], ['Servus']];
        yield 'English when the language is missing' => ['fr-FR', ['en' => 'Hello', 'de' => 'Hallo'], ['Hello']];
        yield 'English for another English locale' => ['en-US', ['en' => 'Color', 'en-GB' => 'Colour'], ['Color']];
        yield 'full locale of another language is no fallback' => ['fr-FR', ['en-GB' => 'Hello', 'de-DE' => 'Hallo'], []];
    }

    public function testItemWithoutTheLocaleAndWithoutEnglishIsDropped(): void
    {
        $item = $this->createItem('a', '2026-12-01T00:00:00Z');
        $item['translations'] = ['de' => ['title' => 'Hallo', 'text' => 'Welt']];
        $other = $this->createItem('b', '2026-12-01T00:00:00Z');

        $localeProvider = $this->createLocaleProvider('fr-FR');

        static::assertSame([], $this->createService($this->createClient([$item]), $localeProvider)->getItems($this->createContext()));
        static::assertSame(['b'], array_column($this->createService($this->createClient([$item, $other]), $localeProvider)->getItems($this->createContext()), 'id'));
    }

    public function testNewestItemComesFirstAndEqualDatesKeepTheFeedOrder(): void
    {
        $items = $this->createService($this->createClient([
            $this->createItem('old', '2026-12-01T00:00:00Z'),
            $this->createItem('tie-first', '2026-12-10T00:00:00Z'),
            $this->createItem('new', '2026-12-14T10:00:00+01:00'),
            $this->createItem('tie-second', '2026-12-10T00:00:00Z'),
            $this->createItem('tie-third', '2026-12-10T02:00:00+02:00'),
        ]))->getItems($this->createContext());

        static::assertSame(['new', 'tie-first', 'tie-second', 'tie-third', 'old'], array_column($items, 'id'));
    }

    public function testDateWindowIsCheckedWithTheClock(): void
    {
        $ended = $this->createItem('ended', '2020-01-01T00:00:00Z');
        $ended['endDate'] = '2020-01-02T00:00:00Z';
        $service = $this->createService($this->createClient([$ended]), now: '2020-01-01T12:00:00+00:00');

        static::assertSame(['ended'], array_column($service->getItems($this->createContext()), 'id'));
    }

    /**
     * @return list<mixed>
     */
    private function loadFixtureItems(): array
    {
        $feed = json_decode((string) file_get_contents(__DIR__ . '/_fixtures/news-feed.json'), true, 512, \JSON_THROW_ON_ERROR);

        return $feed['items'];
    }

    /**
     * @param list<mixed> $rawItems
     */
    private function createClient(array $rawItems): DashboardNewsFeedClient
    {
        $client = static::createStub(DashboardNewsFeedClient::class);
        $client->method('getItems')->willReturn($rawItems);

        return $client;
    }

    private function createContext(): Context
    {
        return new Context(new AdminApiSource('user-id'));
    }

    private function createLocaleProvider(string $locale): LocaleProvider
    {
        $localeProvider = static::createStub(LocaleProvider::class);
        $localeProvider->method('getLocaleFromContext')->willReturn($locale);

        return $localeProvider;
    }

    private function createUnusedLocaleProvider(): LocaleProvider
    {
        $localeProvider = $this->createMock(LocaleProvider::class);
        $localeProvider->expects($this->never())->method('getLocaleFromContext');

        return $localeProvider;
    }

    private function createServiceThatReadsNothing(bool $enabled): DashboardNewsService
    {
        $client = $this->createMock(DashboardNewsFeedClient::class);
        $client->expects($this->never())->method('getItems');

        return $this->createService($client, $this->createUnusedLocaleProvider(), $enabled);
    }

    private function createService(
        DashboardNewsFeedClient $client,
        ?LocaleProvider $localeProvider = null,
        bool $enabled = true,
        string $now = self::NOW,
    ): DashboardNewsService {
        $filter = new DashboardNewsItemFilter(
            '6.7.18.0',
            [['name' => 'SwagPayPal', 'version' => '10.0.0', 'active' => true]],
            static::createStub(ActiveAppsLoader::class),
            new HtmlSanitizer(),
        );

        return new DashboardNewsService($enabled, $client, $filter, $localeProvider ?? $this->createLocaleProvider('en-GB'), new MockClock($now));
    }

    /**
     * @return array<string, mixed>
     */
    private function createItem(string $id, string $startDate): array
    {
        return [
            'id' => $id,
            'type' => 'row',
            'startDate' => $startDate,
            'action' => ['url' => 'https://www.shopware.com/en/news/'],
            'audiences' => [['shopwareVersion' => '*']],
            'translations' => ['en' => ['title' => 'Title ' . $id, 'text' => 'Text']],
        ];
    }
}
