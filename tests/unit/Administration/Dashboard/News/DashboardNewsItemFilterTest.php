<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Administration\Dashboard\News;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Administration\Dashboard\News\DashboardNewsItemFilter;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\HtmlSanitizer;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 *
 * @phpstan-import-type Item from DashboardNewsItemFilter
 */
#[Package('after-sales')]
#[CoversClass(DashboardNewsItemFilter::class)]
class DashboardNewsItemFilterTest extends TestCase
{
    private const NOW = '2026-12-15T12:00:00+00:00';

    private const PLUGINS = [
        ['name' => 'SwagPayPal', 'version' => '10.1.0', 'active' => true],
        ['name' => 'SwagWithoutVersion', 'version' => null, 'active' => true],
        ['name' => 'SwagOddVersion', 'version' => 'latest', 'active' => true],
        ['name' => 'SwagInactive', 'version' => '1.0.0', 'active' => false],
        ['name' => 'SwagMovedToApp', 'version' => '1.0.0', 'active' => false],
    ];

    public function testFixtureShowsExactlyTheValidItems(): void
    {
        $feed = json_decode((string) file_get_contents(__DIR__ . '/_fixtures/news-feed.json'), true, 512, \JSON_THROW_ON_ERROR);

        $items = $this->createFilter()->filter($feed['items'], new \DateTimeImmutable(self::NOW));

        static::assertSame(
            ['release-6-7-18', 'paypal-checkout-tips', 'store-tips', 'example-app-tips', 'unknown-keys'],
            array_column($items, 'id'),
        );
    }

    #[DataProvider('audiencesProvider')]
    public function testOneMatchingAudienceShowsTheItem(mixed $audiences, bool $shows): void
    {
        static::assertSame($shows, $this->filterItem(self::createItem(['audiences' => $audiences])) !== null);
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function audiencesProvider(): iterable
    {
        yield 'one audience for all shops' => [[['shopwareVersion' => '*']], true];
        yield 'only the second audience matches' => [[['shopwareVersion' => '>=6.8'], ['shopwareVersion' => '>=6.7']], true];
        yield 'no audience matches' => [[['shopwareVersion' => '>=6.8'], ['shopwareVersion' => '<6.7']], false];
        yield 'all filters of the audience match' => [[['shopwareVersion' => '>=6.7', 'extensions' => [['name' => 'SwagPayPal']]]], true];
        yield 'one filter of the audience does not match' => [[['shopwareVersion' => '>=6.8', 'extensions' => [['name' => 'SwagPayPal']]]], false];
        yield 'unknown filter next to a matching one' => [[['shopwareVersion' => '*', 'countryCode' => ['DE']]], false];
        yield 'broken audiences before a matching one' => [[['countryCode' => ['DE']], [], 'all', ['shopwareVersion' => '*']], true];
        yield 'empty list' => [[], false];
        yield 'audience without filters' => [[[]], false];
        yield 'audience is a text' => [['shopwareVersion'], false];
        yield 'object instead of a list' => [['shopwareVersion' => '*'], false];
        yield 'text instead of a list' => ['*', false];
        yield 'null instead of a list' => [null, false];
    }

    #[DataProvider('shopwareVersionProvider')]
    public function testShopwareVersionFilter(string $shopwareVersion, mixed $constraint, bool $shows): void
    {
        $item = self::createItem(['audiences' => [['shopwareVersion' => $constraint]]]);

        static::assertSame($shows, $this->filterItem($item, $this->createFilter($shopwareVersion)) !== null);
    }

    /**
     * @return iterable<string, array{string, mixed, bool}>
     */
    public static function shopwareVersionProvider(): iterable
    {
        yield 'first version of the range' => ['6.7.18.0', '>=6.7.18 <6.8', true];
        yield 'last version before the range' => ['6.7.17.9', '>=6.7.18 <6.8', false];
        yield 'first version after the range' => ['6.8.0.0', '>=6.7.18 <6.8', false];
        yield 'development version inside the range' => ['6.7.9999999-dev', '>=6.7.18 <6.8', true];
        yield 'development version for all shops' => ['6.7.9999999-dev', '*', true];
        yield 'constraint does not parse' => ['6.7.18.0', '>=>6.7', false];
        yield 'empty constraint' => ['6.7.18.0', '', false];
        yield 'constraint is a number' => ['6.7.18.0', 6.7, false];
    }

    #[DataProvider('extensionsProvider')]
    public function testExtensionsFilter(mixed $extensions, bool $shows): void
    {
        static::assertSame($shows, $this->filterItem(self::createItem(['audiences' => [['extensions' => $extensions]]])) !== null);
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function extensionsProvider(): iterable
    {
        yield 'active plugin' => [[['name' => 'SwagPayPal']], true];
        yield 'active plugin in a fitting version' => [[['name' => 'SwagPayPal', 'constraint' => '>=10.1']], true];
        yield 'active plugin in a lower version' => [[['name' => 'SwagPayPal', 'constraint' => '>=10.2']], false];
        yield 'active plugin without a version' => [[['name' => 'SwagWithoutVersion']], true];
        yield 'active plugin without a version and a constraint' => [[['name' => 'SwagWithoutVersion', 'constraint' => '*']], false];
        yield 'active plugin with a version that does not parse' => [[['name' => 'SwagOddVersion', 'constraint' => '*']], false];
        yield 'inactive plugin' => [[['name' => 'SwagInactive']], false];
        yield 'active app' => [[['name' => 'SwagExampleApp']], true];
        yield 'active app in a fitting version' => [[['name' => 'SwagExampleApp', 'constraint' => '>=2.0']], true];
        yield 'active app in a lower version' => [[['name' => 'SwagExampleApp', 'constraint' => '>=2.1']], false];
        yield 'active app and an inactive plugin with the same name' => [[['name' => 'SwagMovedToApp', 'constraint' => '>=3.0']], true];
        yield 'not installed' => [[['name' => 'SwagOther']], false];
        yield 'name in other case' => [[['name' => 'swagpaypal']], false];
        yield 'only the second extension is active' => [[['name' => 'SwagOther'], ['name' => 'SwagPayPal']], true];
        yield 'broken extensions before an active one' => [[['name' => 'SwagPayPal', 'constraint' => '>=>1'], [], 'SwagPayPal', ['name' => 'SwagExampleApp']], true];
        yield 'unknown key next to the name' => [[['name' => 'SwagPayPal', 'minVersion' => '10.0']], false];
        yield 'constraint is null' => [[['name' => 'SwagPayPal', 'constraint' => null]], false];
        yield 'empty constraint' => [[['name' => 'SwagPayPal', 'constraint' => '']], false];
        yield 'no name' => [[['constraint' => '>=10.1']], false];
        yield 'name is a list' => [[['name' => ['SwagPayPal']]], false];
        yield 'empty list' => [[], false];
        yield 'object instead of a list' => [['name' => 'SwagPayPal'], false];
        yield 'text instead of a list' => ['SwagPayPal', false];
    }

    #[DataProvider('excludedExtensionsProvider')]
    public function testExcludedExtensionsFilter(mixed $names, bool $shows): void
    {
        static::assertSame($shows, $this->filterItem(self::createItem(['audiences' => [['excludedExtensions' => $names]]])) !== null);
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function excludedExtensionsProvider(): iterable
    {
        yield 'not installed' => [['SwagOther'], true];
        yield 'inactive plugin' => [['SwagInactive'], true];
        yield 'active plugin' => [['SwagPayPal'], false];
        yield 'active plugin without a version' => [['SwagWithoutVersion'], false];
        yield 'active app' => [['SwagExampleApp'], false];
        yield 'active app and an inactive plugin with the same name' => [['SwagMovedToApp'], false];
        yield 'only the second extension is active' => [['SwagOther', 'SwagExampleApp'], false];
        yield 'empty list' => [[], false];
        yield 'empty name' => [[''], false];
        yield 'object instead of a name' => [[['name' => 'SwagOther']], false];
        yield 'object instead of a list' => [['name' => 'SwagOther'], false];
        yield 'text instead of a list' => ['SwagOther', false];
    }

    public function testActiveAppsAreLoadedOnceAndOnlyWhenNoPluginMatches(): void
    {
        $apps = new StaticEntityRepository([new AppCollection([$this->createApp('SwagExampleApp', '2.0.0')])]);
        $filter = $this->createFilter(apps: $apps);

        $this->filterItem(self::createItem(['audiences' => [['shopwareVersion' => '*', 'extensions' => [['name' => 'SwagPayPal']]]]]), $filter);

        static::assertCount(0, $apps->searchedCriteria);

        $audiences = [['extensions' => [['name' => 'SwagExampleApp']]]];
        $items = $filter->filter([
            self::createItem(['id' => 'first', 'audiences' => $audiences]),
            self::createItem(['id' => 'second', 'audiences' => $audiences]),
        ], new \DateTimeImmutable(self::NOW));

        static::assertSame(['first', 'second'], array_column($items, 'id'));
        static::assertCount(1, $apps->searchedCriteria);
        static::assertEquals([new EqualsFilter('active', true)], $apps->searchedCriteria[0]->getFilters());
    }

    #[DataProvider('invalidItemProvider')]
    public function testInvalidItemIsHidden(mixed $item): void
    {
        static::assertNull($this->filterItem($item));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidItemProvider(): iterable
    {
        yield 'item is a text' => ['item'];
        yield 'no id' => [self::createItem(['id' => null])];
        yield 'empty id' => [self::createItem(['id' => ''])];
        yield 'id with 65 characters' => [self::createItem(['id' => str_repeat('a', 65)])];
        yield 'id with a line break at the end' => [self::createItem(['id' => "news-item\n"])];
        yield 'type is not a text' => [self::createItem(['type' => ['row']])];
        yield 'no start date' => [self::createItem(['startDate' => null])];
        yield 'date without time zone' => [self::createItem(['startDate' => '2026-12-01T00:00:00'])];
        yield 'date without time' => [self::createItem(['startDate' => '2026-12-01'])];
        yield 'date with a space instead of T' => [self::createItem(['startDate' => '2026-12-01 00:00:00Z'])];
        yield 'date with a two-digit year' => [self::createItem(['startDate' => '26-12-01T00:00:00Z'])];
        yield 'date with a named time zone' => [self::createItem(['startDate' => '2026-12-01T00:00:00CET'])];
        yield 'date with a null byte' => [self::createItem(['startDate' => "2026-12-01T00:00:00Z\0"])];
        yield 'date that rolls over into the next month' => [self::createItem(['startDate' => '2026-11-31T00:00:00Z'])];
        yield 'date with month 13' => [self::createItem(['startDate' => '2025-13-01T00:00:00Z'])];
        yield 'date with hour 25' => [self::createItem(['startDate' => '2026-12-01T25:00:00Z'])];
        yield 'end date is null' => [self::createItem(['endDate' => null])];
        yield 'image is null' => [self::createItem(['imageUrl' => null])];
        yield 'image is a list' => [self::createItem(['imageUrl' => ['https://cdn.example.com/a.png']])];
        yield 'image without host' => [self::createItem(['imageUrl' => 'https:/a.png'])];
        yield 'image that is no url' => [self::createItem(['imageUrl' => 'https://'])];
        yield 'image with javascript' => [self::createItem(['imageUrl' => 'javascript:alert(1)'])];
        yield 'no action' => [self::createItem(['action' => null])];
        yield 'empty action' => [self::createItem(['action' => []])];
        yield 'unknown action' => [self::createItem(['action' => ['modal' => 'copilot']])];
        yield 'url is a number' => [self::createItem(['action' => ['url' => 1]])];
        yield 'unknown key next to the url' => [self::createItem(['action' => ['url' => 'https://www.shopware.com/', 'target' => '_blank']])];
        yield 'empty route' => [self::createItem(['action' => ['route' => '']])];
        yield 'route is a list' => [self::createItem(['action' => ['route' => ['sw.dashboard.index']]])];
        yield 'unknown key next to the route' => [self::createItem(['action' => ['route' => 'sw.dashboard.index', 'query' => ['page' => '2']]])];
        yield 'params without a route' => [self::createItem(['action' => ['params' => ['appName' => 'SwagExampleApp']]])];
        yield 'params are a list' => [self::createItem(['action' => ['route' => 'sw.extension.module', 'params' => ['SwagExampleApp']]])];
        yield 'params are null' => [self::createItem(['action' => ['route' => 'sw.extension.module', 'params' => null]])];
        yield 'param is a number' => [self::createItem(['action' => ['route' => 'sw.extension.module', 'params' => ['appName' => 1]]])];
        yield 'no translations' => [self::createItem(['translations' => null])];
        yield 'empty translations' => [self::createItem(['translations' => []])];
        yield 'html in title' => [self::createItem(['translations' => ['en-GB' => ['title' => '<b>Hi</b>', 'text' => 'Text']]])];
        yield 'html in cta label' => [self::createItem(['translations' => ['en-GB' => ['title' => 'Hi', 'text' => 'Text', 'ctaLabel' => '<i>Go</i>']]])];
        yield 'empty text' => [self::createItem(['translations' => ['en-GB' => ['title' => 'Hi', 'text' => '']]])];
        yield 'title with only spaces' => [self::createItem(['translations' => ['en-GB' => ['title' => '   ', 'text' => 'Text']]])];
        yield 'title is a number' => [self::createItem(['translations' => ['en-GB' => ['title' => 1, 'text' => 'Text']]])];
    }

    public function testEveryFieldIsPassedOnWithoutTheAudiences(): void
    {
        $item = [
            'id' => 'payments-offer',
            'type' => 'row',
            'startDate' => '2026-12-01T00:00:00Z',
            'action' => ['route' => 'sw.extension.module', 'params' => ['appName' => 'SwagExampleApp']],
            'translations' => ['en-GB' => ['title' => 'Title', 'text' => 'Text', 'ctaLabel' => 'Open', 'imageAlt' => 'Logo']],
            'endDate' => '2027-03-31T22:00:00Z',
            'imageUrl' => 'https://cdn.example.com/news/payments.png',
            'category' => 'product',
            'source' => 'Shopware Payments',
        ];

        static::assertSame($item, $this->filterItem([...$item, 'audiences' => [['shopwareVersion' => '*']]]));
    }

    public function testOptionalAndUnknownFieldsAreLeftOut(): void
    {
        $item = $this->filterItem(self::createItem(['pinned' => true]));

        static::assertSame(['id', 'type', 'startDate', 'action', 'translations'], array_keys($item ?? []));
    }

    public function testIdWith64AllowedCharactersIsAccepted(): void
    {
        $id = 'Release_6.7.18-' . str_repeat('a', 49);

        static::assertSame($id, $this->filterItem(self::createItem(['id' => $id]))['id'] ?? null);
    }

    public function testEmptyParamsAreLeftOut(): void
    {
        $item = $this->filterItem(self::createItem(['action' => ['route' => 'sw.dashboard.index', 'params' => []]]));

        static::assertSame(['route' => 'sw.dashboard.index'], $item['action'] ?? null);
    }

    #[DataProvider('categoryProvider')]
    public function testKnownCategoryIsKept(string $category): void
    {
        static::assertSame($category, $this->filterItem(self::createItem(['category' => $category]))['category'] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function categoryProvider(): iterable
    {
        yield 'release' => ['release'];
        yield 'product' => ['product'];
        yield 'ai' => ['ai'];
        yield 'event' => ['event'];
    }

    #[DataProvider('brokenLabelProvider')]
    public function testBrokenCategoryOrSourceIsLeftOutAndTheItemStays(string $field, mixed $value): void
    {
        $item = $this->filterItem(self::createItem([$field => $value]));

        static::assertNotNull($item);
        static::assertArrayNotHasKey($field, $item);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function brokenLabelProvider(): iterable
    {
        yield 'unknown category' => ['category', 'video'];
        yield 'category is a list' => ['category', ['ai']];
        yield 'source with html' => ['source', '<b>Shopware AI</b>'];
        yield 'source with only spaces' => ['source', '  '];
        yield 'source is a number' => ['source', 1];
    }

    #[DataProvider('acceptedDateProvider')]
    public function testAcceptedDateFormat(string $startDate): void
    {
        static::assertSame($startDate, $this->filterItem(self::createItem(['startDate' => $startDate]))['startDate'] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedDateProvider(): iterable
    {
        yield 'seconds and Z' => ['2026-12-01T00:00:00Z'];
        yield 'seconds and offset' => ['2026-12-01T01:00:00+01:00'];
        yield 'offset without colon' => ['2026-12-01T01:00:00+0100'];
        yield 'minutes only' => ['2026-12-01T01:00+01:00'];
        yield 'milliseconds' => ['2026-12-01T00:00:00.000Z'];
        yield 'microseconds' => ['2026-12-01T00:00:00.123456+00:00'];
    }

    public function testBothSidesOfTheDateWindowAreIncluded(): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        $item = self::createItem(['startDate' => self::NOW, 'endDate' => '2026-12-16T12:00:00+00:00']);

        static::assertCount(0, $this->createFilter()->filter([$item], $now->modify('-1 second')));
        static::assertCount(1, $this->createFilter()->filter([$item], $now));
        static::assertCount(1, $this->createFilter()->filter([$item], $now->modify('+1 day')));
        static::assertCount(0, $this->createFilter()->filter([$item], $now->modify('+1 day +1 second')));
    }

    public function testItemWithoutEndDateDoesNotEnd(): void
    {
        static::assertCount(1, $this->createFilter()->filter([self::createItem()], new \DateTimeImmutable('2036-12-15T12:00:00+00:00')));
    }

    public function testDateWithOffsetIsComparedAsAnInstant(): void
    {
        $item = self::createItem(['startDate' => '2026-12-15T13:00:00+02:00']);

        static::assertCount(0, $this->createFilter()->filter([$item], new \DateTimeImmutable('2026-12-15T10:59:59+00:00')));
        static::assertCount(1, $this->createFilter()->filter([$item], new \DateTimeImmutable('2026-12-15T11:00:00+00:00')));
    }

    public function testInvalidTranslationIsRemovedAndTheOthersStay(): void
    {
        $item = $this->filterItem(self::createItem(['translations' => [
            'en-GB' => ['title' => 'Hello', 'text' => 'World', 'ctaLabel' => 'Go', 'imageAlt' => ''],
            'de-DE' => ['title' => '<b>Hallo</b>', 'text' => 'Welt'],
            'fr-FR' => ['text' => 'Monde'],
            0 => ['title' => 'No locale', 'text' => 'Dropped'],
        ]]));

        static::assertSame(['en-GB' => ['title' => 'Hello', 'text' => 'World', 'ctaLabel' => 'Go', 'imageAlt' => '']], $item['translations'] ?? null);
    }

    #[DataProvider('emptyCtaLabelProvider')]
    public function testEmptyCtaLabelIsLeftOut(?string $ctaLabel): void
    {
        $item = $this->filterItem(self::createItem(['translations' => ['en-GB' => ['title' => 'Hi', 'text' => 'Text', 'ctaLabel' => $ctaLabel]]]));

        static::assertSame(['en-GB' => ['title' => 'Hi', 'text' => 'Text']], $item['translations'] ?? null);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function emptyCtaLabelProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'only spaces' => ['  '];
        yield 'null' => [null];
    }

    public function testPlainTextWithSpecialCharactersIsKept(): void
    {
        $item = $this->filterItem(self::createItem(['translations' => ['en-GB' => ['title' => 'Fish & chips', 'text' => 'a < b']]]));

        static::assertSame(['en-GB' => ['title' => 'Fish & chips', 'text' => 'a < b']], $item['translations'] ?? null);
    }

    public function testDuplicateIdKeepsTheFirstItem(): void
    {
        $items = $this->createFilter()->filter([
            self::createItem(['translations' => ['en-GB' => ['title' => 'First', 'text' => 'One']]]),
            self::createItem(['translations' => ['en-GB' => ['title' => 'Second', 'text' => 'Two']]]),
        ], new \DateTimeImmutable(self::NOW));

        static::assertCount(1, $items);
        static::assertSame('First', $items[0]['translations']['en-GB']['title']);
    }

    /**
     * @return Item|null
     */
    private function filterItem(mixed $item, ?DashboardNewsItemFilter $filter = null): ?array
    {
        return ($filter ?? $this->createFilter())->filter([$item], new \DateTimeImmutable(self::NOW))[0] ?? null;
    }

    /**
     * @param StaticEntityRepository<AppCollection>|null $apps
     */
    private function createFilter(string $shopwareVersion = '6.7.18.0', ?StaticEntityRepository $apps = null): DashboardNewsItemFilter
    {
        $apps ??= new StaticEntityRepository([new AppCollection([
            $this->createApp('SwagExampleApp', '2.0.0'),
            $this->createApp('SwagMovedToApp', '3.0.0'),
        ])]);

        return new DashboardNewsItemFilter($shopwareVersion, self::PLUGINS, $apps, new HtmlSanitizer());
    }

    private function createApp(string $name, string $version): AppEntity
    {
        $app = new AppEntity();
        $app->setUniqueIdentifier($name);
        $app->setName($name);
        $app->setVersion($version);

        return $app;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function createItem(array $overrides = []): array
    {
        return array_merge([
            'id' => 'news-item',
            'type' => 'row',
            'startDate' => '2026-12-01T00:00:00Z',
            'action' => ['url' => 'https://www.shopware.com/en/news/'],
            'audiences' => [['shopwareVersion' => '*']],
            'translations' => ['en-GB' => ['title' => 'Title', 'text' => 'Text']],
        ], $overrides);
    }
}
