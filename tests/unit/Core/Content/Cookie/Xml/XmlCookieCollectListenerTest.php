<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cookie\Xml;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent;
use Shopware\Core\Content\Cookie\Service\CookieDefinitionMerger;
use Shopware\Core\Content\Cookie\Struct\CookieGroupCollection;
use Shopware\Core\Content\Cookie\Xml\XmlCookieCollectListener;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(XmlCookieCollectListener::class)]
class XmlCookieCollectListenerTest extends TestCase
{
    public function testAddsTheCookiesMatchingTheCurrentSalesChannel(): void
    {
        $merger = new CookieDefinitionMerger(new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => ['MyPlugin.config.enabled' => true],
        ]));
        $listener = new XmlCookieCollectListener($merger, [
            ['snippet_name' => 'my.enabled', 'cookie' => 'my-enabled', 'when_config' => 'MyPlugin.config.enabled'],
            ['snippet_name' => 'my.disabled', 'cookie' => 'my-disabled', 'when_config' => 'MyPlugin.config.disabled'],
        ]);
        $event = new CookieGroupCollectEvent(
            new CookieGroupCollection(),
            new Request(),
            Generator::generateSalesChannelContext(),
        );

        $listener($event);

        static::assertSame(['my.enabled'], $event->cookieGroupCollection->getKeys());
    }
}
