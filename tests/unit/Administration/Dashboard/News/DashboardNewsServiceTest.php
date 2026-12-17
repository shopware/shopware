<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Administration\Dashboard\News;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Administration\Dashboard\News\DashboardNewsFeedClient;
use Shopware\Administration\Dashboard\News\DashboardNewsItemFilter;
use Shopware\Administration\Dashboard\News\DashboardNewsService;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\HtmlSanitizer;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(DashboardNewsService::class)]
class DashboardNewsServiceTest extends TestCase
{
    private const NOW = '2026-12-15T12:00:00+00:00';

    public function testFlagOffReturnsNothingAndDoesNotCallTheFeed(): void
    {
        $client = $this->createMock(DashboardNewsFeedClient::class);
        $client->expects($this->never())->method('getItems');

        static::assertSame([], Feature::withFeatureDisabled('DASHBOARD_NEWS', fn (): array => $this->createService($client)->getItems('en-GB')));
    }

    public function testSettingOffReturnsNothingAndDoesNotCallTheFeed(): void
    {
        $client = $this->createMock(DashboardNewsFeedClient::class);
        $client->expects($this->never())->method('getItems');

        static::assertSame([], $this->createService($client, enabled: false)->getItems('en-GB'));
    }

    public function testResponseInTheLocaleOfTheUserWithEnglishAsFallback(): void
    {
        $items = $this->createService($this->createClient($this->loadFixtureItems()))->getItems('de-DE');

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
                'text' => 'Das ist neu in diesem Release.',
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

    public function testItemWithoutTheLocaleAndWithoutEnglishIsDropped(): void
    {
        $item = $this->createItem('a', '2026-12-01T00:00:00Z');
        $item['translations'] = ['de-DE' => ['title' => 'Hallo', 'text' => 'Welt']];

        static::assertSame([], $this->createService($this->createClient([$item]))->getItems('fr-FR'));
    }

    public function testNewestItemComesFirstAndEqualDatesKeepTheFeedOrder(): void
    {
        $items = $this->createService($this->createClient([
            $this->createItem('old', '2026-12-01T00:00:00Z'),
            $this->createItem('tie-first', '2026-12-10T00:00:00Z'),
            $this->createItem('new', '2026-12-14T10:00:00+01:00'),
            $this->createItem('tie-second', '2026-12-10T00:00:00Z'),
            $this->createItem('tie-third', '2026-12-10T02:00:00+02:00'),
        ]))->getItems('en-GB');

        static::assertSame(['new', 'tie-first', 'tie-second', 'tie-third', 'old'], array_column($items, 'id'));
    }

    public function testDatesInEveryAcceptedFormatAreSortedAndADateThatRollsOverIsDropped(): void
    {
        $items = $this->createService($this->createClient([
            $this->createItem('minutes', '2026-12-10T10:00+01:00'),
            $this->createItem('rolls-over', '2025-13-01T00:00:00+00:00'),
            $this->createItem('microseconds', '2026-12-12T00:00:00.123456Z'),
            $this->createItem('milliseconds', '2026-12-11T00:00:00.000Z'),
        ]))->getItems('en-GB');

        static::assertSame(['microseconds', 'milliseconds', 'minutes'], array_column($items, 'id'));
    }

    public function testItemsOutsideTheDateWindowAreDroppedWithTheClock(): void
    {
        $service = $this->createService($this->createClient([$this->createItem('a', '2026-12-20T00:00:00Z')]));

        static::assertSame([], $service->getItems('en-GB'));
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

    private function createService(DashboardNewsFeedClient $client, bool $enabled = true): DashboardNewsService
    {
        $filter = new DashboardNewsItemFilter(
            '6.7.18.0',
            [['name' => 'SwagPayPal', 'version' => '10.0.0', 'active' => true]],
            new StaticEntityRepository([new AppCollection()]),
            new HtmlSanitizer(),
        );

        return new DashboardNewsService($enabled, $client, $filter, new MockClock(self::NOW));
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
            'translations' => ['en-GB' => ['title' => 'Title ' . $id, 'text' => 'Text']],
        ];
    }
}
