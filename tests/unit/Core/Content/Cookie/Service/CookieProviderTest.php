<?php

declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cookie\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent;
use Shopware\Core\Content\Cookie\Hook\CookieGroupCollectHook;
use Shopware\Core\Content\Cookie\Service\CookieProvider;
use Shopware\Core\Content\Cookie\Struct\CookieEntry;
use Shopware\Core\Content\Cookie\Struct\CookieEntryCollection;
use Shopware\Core\Content\Cookie\Struct\CookieGroup;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Script\Execution\Hook;
use Shopware\Core\Framework\Script\Execution\ScriptExecutor;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\EventDispatcher\CollectingEventDispatcher;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CookieProvider::class)]
class CookieProviderTest extends TestCase
{
    public function testGetCookieGroups(): void
    {
        $eventDispatcher = new CollectingEventDispatcher();
        $translator = static::createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $executedHooks = [];
        $scriptExecutor = $this->createMock(ScriptExecutor::class);
        $scriptExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(static function (Hook $hook) use (&$executedHooks): void {
                $executedHooks[] = $hook;
            });

        $cookieGroups = (new CookieProvider(
            $eventDispatcher,
            $translator,
            $scriptExecutor,
            new StaticSystemConfigService(),
            ['name' => 'test-session-name-']
        )
        )->getCookieGroups(new Request(), Generator::generateSalesChannelContext());

        $events = $eventDispatcher->getEvents();
        static::assertCount(1, $events);
        $collectEvent = $events[0];
        static::assertInstanceOf(CookieGroupCollectEvent::class, $collectEvent);
        static::assertSame($cookieGroups, $collectEvent->cookieGroupCollection);

        static::assertCount(1, $executedHooks);
        $hook = $executedHooks[0];
        static::assertInstanceOf(CookieGroupCollectHook::class, $hook);
        static::assertSame($cookieGroups, $hook->getCookieGroups());

        static::assertCount(2, $cookieGroups);

        $requiredGroup = $cookieGroups->get(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_REQUIRED);
        static::assertInstanceOf(CookieGroup::class, $requiredGroup);
        static::assertNotNull($requiredGroup->getEntries());
        static::assertCount(4, $requiredGroup->getEntries());

        $sessionCookie = $requiredGroup->getEntries()->get('test-session-name-');
        static::assertNotNull($sessionCookie);

        $cookiePreferenceCookie = $requiredGroup->getEntries()->get('cookie-preference');
        static::assertNotNull($cookiePreferenceCookie);
        static::assertTrue($cookiePreferenceCookie->hidden);

        $comfortFeaturesGroup = $cookieGroups->get(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_COMFORT_FEATURES);
        static::assertInstanceOf(CookieGroup::class, $comfortFeaturesGroup);
        static::assertNotNull($comfortFeaturesGroup->getEntries());
        static::assertCount(2, $comfortFeaturesGroup->getEntries());

        $youtubeCookie = $comfortFeaturesGroup->getEntries()->get('youtube-video');
        static::assertNotNull($youtubeCookie);

        $vimeoCookie = $comfortFeaturesGroup->getEntries()->get('vimeo-video');
        static::assertNotNull($vimeoCookie);
    }

    public function testGetCookieGroupsWithTranslation(): void
    {
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(CookieGroupCollectEvent::class, static function (CookieGroupCollectEvent $event): void {
            $cookieGroupEntry = new CookieEntry('test-cookie');
            $cookieGroupEntry->name = 'cookie.entry.test';
            $cookieGroupEntry->description = 'cookie.entry.test.description';

            $newGroup = new CookieGroup('cookie.group.test');
            $newGroup->description = 'cookie.group.test.description';
            $newGroup->setEntries(new CookieEntryCollection([$cookieGroupEntry]));
            $event->cookieGroupCollection->add($newGroup);
        });

        $translator = static::createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn ($key): string => 'Translated: ' . $key);
        $cookieGroups = (new CookieProvider(
            $eventDispatcher,
            $translator,
            static::createStub(ScriptExecutor::class),
            new StaticSystemConfigService(),
            ['name' => 'test-session-name-']
        )
        )->getCookieGroups(new Request(), Generator::generateSalesChannelContext());

        static::assertCount(3, $cookieGroups);
        $group = $cookieGroups->get('cookie.group.test');
        static::assertInstanceOf(CookieGroup::class, $group);
        static::assertSame('Translated: cookie.group.test', $group->name);
        static::assertSame('Translated: cookie.group.test.description', $group->description);
        $entries = $group->getEntries();
        static::assertNotNull($entries);
        static::assertCount(1, $entries);
        $entry = $entries->get('test-cookie');
        static::assertNotNull($entry);
        static::assertSame('Translated: cookie.entry.test', $entry->name);
        static::assertSame('Translated: cookie.entry.test.description', $entry->description);
        static::assertSame('test-cookie', $entry->cookie);
    }

    public function testNewCookieAddedViaEvent(): void
    {
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(CookieGroupCollectEvent::class, static function (CookieGroupCollectEvent $event): void {
            $newGroup = new CookieGroup('test');
            $newGroup->setCookie('test-cookie');
            $event->cookieGroupCollection->add($newGroup);
        });

        $translator = static::createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $cookieGroups = (new CookieProvider(
            $eventDispatcher,
            $translator,
            static::createStub(ScriptExecutor::class),
            new StaticSystemConfigService(),
            ['name' => 'test-session-name-']
        )
        )->getCookieGroups(new Request(), Generator::generateSalesChannelContext());
        static::assertCount(3, $cookieGroups);

        $testGroup = $cookieGroups->get('test');
        static::assertInstanceOf(CookieGroup::class, $testGroup);
    }

    public function testDefaultCookieGroupOrder(): void
    {
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(CookieGroupCollectEvent::class, static function (CookieGroupCollectEvent $event): void {
            $event->cookieGroupCollection
                ->get(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_STATISTICAL)
                ?->getEntries()
                ?->add(new CookieEntry('statistical-cookie'));
            $event->cookieGroupCollection
                ->get(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_MARKETING)
                ?->getEntries()
                ?->add(new CookieEntry('marketing-cookie'));
        });

        $translator = static::createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $cookieGroups = (new CookieProvider(
            $eventDispatcher,
            $translator,
            static::createStub(ScriptExecutor::class),
            new StaticSystemConfigService(),
        ))->getCookieGroups(new Request(), Generator::generateSalesChannelContext());

        static::assertSame([
            CookieProvider::SNIPPET_NAME_COOKIE_GROUP_REQUIRED,
            CookieProvider::SNIPPET_NAME_COOKIE_GROUP_STATISTICAL,
            CookieProvider::SNIPPET_NAME_COOKIE_GROUP_MARKETING,
            CookieProvider::SNIPPET_NAME_COOKIE_GROUP_COMFORT_FEATURES,
        ], array_keys($cookieGroups->getElements()));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('videoEntryProvider')]
    public function testHiddenVideoEntriesAreRemoved(bool $hideYoutube, bool $hideVimeo, array $expected): void
    {
        $translator = static::createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(CookieGroupCollectEvent::class, static function (CookieGroupCollectEvent $event): void {
            $event->cookieGroupCollection->get(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_COMFORT_FEATURES)?->getEntries()?->add(new CookieEntry('other'));
        });
        $context = Generator::generateSalesChannelContext();
        $config = new StaticSystemConfigService([
            $context->getSalesChannelId() => [
                'core.basicInformation.hideYoutubeVideoCookieEntry' => $hideYoutube,
                'core.basicInformation.hideVimeoVideoCookieEntry' => $hideVimeo,
            ],
        ]);

        $groups = (new CookieProvider($dispatcher, $translator, static::createStub(ScriptExecutor::class), $config))
            ->getCookieGroups(new Request(), $context);

        $entries = $groups->get(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_COMFORT_FEATURES)?->getEntries();
        static::assertNotNull($entries);
        static::assertSame($expected, array_values(array_map(static fn (CookieEntry $e): string => $e->cookie, $entries->getElements())));
    }

    /**
     * @return iterable<string, array{bool, bool, list<string>}>
     */
    public static function videoEntryProvider(): iterable
    {
        yield 'none hidden' => [false, false, ['youtube-video', 'vimeo-video', 'other']];
        yield 'youtube hidden' => [true, false, ['vimeo-video', 'other']];
        yield 'vimeo hidden' => [false, true, ['youtube-video', 'other']];
        yield 'both hidden' => [true, true, ['other']];
    }

    public function testComfortGroupIsDroppedWhenAllEntriesAreHidden(): void
    {
        $translator = static::createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $context = Generator::generateSalesChannelContext();
        $config = new StaticSystemConfigService([
            $context->getSalesChannelId() => [
                'core.basicInformation.hideYoutubeVideoCookieEntry' => true,
                'core.basicInformation.hideVimeoVideoCookieEntry' => true,
            ],
        ]);

        $groups = (new CookieProvider(new EventDispatcher(), $translator, static::createStub(ScriptExecutor::class), $config))
            ->getCookieGroups(new Request(), $context);

        static::assertNull($groups->get(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_COMFORT_FEATURES));
    }
}
