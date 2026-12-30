<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cookie\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cookie\Service\CookieDefinitionMerger;
use Shopware\Core\Content\Cookie\Struct\CookieEntry;
use Shopware\Core\Content\Cookie\Struct\CookieEntryCollection;
use Shopware\Core\Content\Cookie\Struct\CookieGroup;
use Shopware\Core\Content\Cookie\Struct\CookieGroupCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 *
 * @phpstan-import-type CookieDefinition from CookieDefinitionMerger
 */
#[Package('discovery')]
#[CoversClass(CookieDefinitionMerger::class)]
class CookieDefinitionMergerTest extends TestCase
{
    public function testAddsAStandaloneCookie(): void
    {
        $groups = new CookieGroupCollection();

        (new CookieDefinitionMerger(new StaticSystemConfigService()))->merge($groups, [[
            'snippet_name' => 'my.cookie',
            'snippet_description' => 'my.cookie.description',
            'cookie' => 'my-cookie',
            'value' => '1',
            'expiration' => '30',
        ]], TestDefaults::SALES_CHANNEL);

        $group = $groups->get('my.cookie');
        static::assertNotNull($group);
        static::assertSame('my.cookie.description', $group->description);
        static::assertSame('my-cookie', $group->getCookie());
        static::assertSame('1', $group->value);
        static::assertSame(30, $group->expiration);
        static::assertNull($group->getEntries());
    }

    public function testAddsEntriesToAnExistingGroup(): void
    {
        $group = new CookieGroup('my.group');
        $group->setEntries(new CookieEntryCollection([new CookieEntry('existing')]));
        $groups = new CookieGroupCollection([$group]);

        (new CookieDefinitionMerger(new StaticSystemConfigService()))->merge($groups, [[
            'snippet_name' => 'my.group',
            'entries' => [[
                'snippet_name' => 'my.entry',
                'snippet_description' => 'my.entry.description',
                'cookie' => 'my-entry',
                'value' => '1',
                'expiration' => '30',
            ]],
        ]], TestDefaults::SALES_CHANNEL);

        static::assertCount(1, $groups);
        static::assertSame(['existing', 'my-entry'], $group->getEntries()?->getKeys());

        $entry = $group->getEntries()->get('my-entry');
        static::assertNotNull($entry);
        static::assertSame('my.entry', $entry->name);
        static::assertSame('my.entry.description', $entry->description);
        static::assertSame('1', $entry->value);
        static::assertSame(30, $entry->expiration);
    }

    #[DataProvider('provideWhenConfigValues')]
    public function testWhenConfigRequiresATruthyValue(mixed $value, bool $expected): void
    {
        $groups = $this->collectCookieGroups(
            [['snippet_name' => 'my.cookie', 'cookie' => 'my-cookie', 'when_config' => 'MyPlugin.config.enabled']],
            ['MyPlugin.config.enabled' => $value],
        );

        static::assertSame($expected, $groups->has('my.cookie'));
    }

    public static function provideWhenConfigValues(): \Generator
    {
        yield 'enabled switch registers the cookie' => [true, true];
        yield 'disabled switch skips the cookie' => [false, false];
        yield 'missing value skips the cookie' => [null, false];
    }

    #[DataProvider('provideWhenNotEmptyValues')]
    public function testWhenNotEmptyRequiresAValue(mixed $value, bool $expected): void
    {
        $groups = $this->collectCookieGroups(
            [['snippet_name' => 'my.cookie', 'cookie' => 'my-cookie', 'when_not_empty' => 'MyPlugin.config.trackingId']],
            ['MyPlugin.config.trackingId' => $value],
        );

        static::assertSame($expected, $groups->has('my.cookie'));
    }

    public static function provideWhenNotEmptyValues(): \Generator
    {
        yield 'text registers the cookie' => ['G-123', true];
        yield 'zero is a value' => ['0', true];
        yield 'filled list registers the cookie' => [['a'], true];
        yield 'blank text skips the cookie' => ['  ', false];
        yield 'empty list skips the cookie' => [[], false];
        yield 'missing value skips the cookie' => [null, false];
    }

    #[DataProvider('provideCombinedConditionValues')]
    public function testBothConditionsHaveToMatch(bool $enabled, string $trackingId, bool $expected): void
    {
        $groups = $this->collectCookieGroups(
            [[
                'snippet_name' => 'my.cookie',
                'cookie' => 'my-cookie',
                'when_config' => 'MyPlugin.config.enabled',
                'when_not_empty' => 'MyPlugin.config.trackingId',
            ]],
            ['MyPlugin.config.enabled' => $enabled, 'MyPlugin.config.trackingId' => $trackingId],
        );

        static::assertSame($expected, $groups->has('my.cookie'));
    }

    public static function provideCombinedConditionValues(): \Generator
    {
        yield 'enabled with a tracking id' => [true, 'G-123', true];
        yield 'enabled without a tracking id' => [true, '', false];
        yield 'disabled with a tracking id' => [false, 'G-123', false];
    }

    public function testUsesTheConfigOfTheCurrentSalesChannel(): void
    {
        $groups = $this->collectCookieGroups(
            [['snippet_name' => 'my.cookie', 'cookie' => 'my-cookie', 'when_config' => 'MyPlugin.config.enabled']],
            [
                'MyPlugin.config.enabled' => false,
                TestDefaults::SALES_CHANNEL => ['MyPlugin.config.enabled' => true],
            ],
        );

        static::assertTrue($groups->has('my.cookie'));
    }

    public function testSkipsOnlyTheEntriesWhoseConditionFails(): void
    {
        $groups = $this->collectCookieGroups([[
            'snippet_name' => 'my.group',
            'entries' => [
                ['snippet_name' => 'my.conditional', 'cookie' => 'my-conditional', 'when_config' => 'MyPlugin.config.enabled'],
                ['snippet_name' => 'my.always', 'cookie' => 'my-always'],
            ],
        ]], []);

        static::assertSame(['my-always'], $groups->get('my.group')?->getEntries()?->getKeys());
    }

    public function testDoesNotAddAGroupWithoutMatchingEntries(): void
    {
        $groups = $this->collectCookieGroups([[
            'snippet_name' => 'my.group',
            'entries' => [
                ['snippet_name' => 'my.conditional', 'cookie' => 'my-conditional', 'when_config' => 'MyPlugin.config.enabled'],
            ],
        ]], []);

        static::assertCount(0, $groups);
    }

    /**
     * @param list<CookieDefinition> $definitions
     * @param array<string, mixed> $config
     */
    private function collectCookieGroups(array $definitions, array $config): CookieGroupCollection
    {
        $groups = new CookieGroupCollection();

        (new CookieDefinitionMerger(new StaticSystemConfigService($config)))->merge($groups, $definitions, TestDefaults::SALES_CHANNEL);

        return $groups;
    }
}
