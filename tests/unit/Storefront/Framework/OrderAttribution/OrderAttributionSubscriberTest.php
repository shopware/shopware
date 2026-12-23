<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Framework\OrderAttribution;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Order\CartConvertedEvent;
use Shopware\Core\Checkout\Cart\Order\OrderConversionContext;
use Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent;
use Shopware\Core\Content\Cookie\Service\CookieProvider;
use Shopware\Core\Content\Cookie\Struct\CookieGroup;
use Shopware\Core\Content\Cookie\Struct\CookieGroupCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\CustomField\CustomFieldService;
use Shopware\Core\System\CustomField\CustomFieldTypes;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\Storefront\Framework\OrderAttribution\OrderAttributionSubscriber;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(OrderAttributionSubscriber::class)]
class OrderAttributionSubscriberTest extends TestCase
{
    private const COOKIES = ['order-attribution-enabled' => '1', 'order-attribution' => '{"utm_campaign":"summer"}'];

    private SalesChannelContext $context;

    private RequestStack $requestStack;

    protected function setUp(): void
    {
        $this->context = Generator::generateSalesChannelContext();
        $this->requestStack = new RequestStack();
    }

    public function testCookieIsNotOfferedWhenDisabled(): void
    {
        $cookieGroup = new CookieGroup(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_STATISTICAL);

        $this->collectCookies($cookieGroup, false);

        static::assertNull($cookieGroup->getEntries());
    }

    public function testMissingStatisticalGroupIsNotCreated(): void
    {
        static::assertCount(1, $this->collectCookies(new CookieGroup('test')));
    }

    public function testCookieIsOfferedInTheStatisticalGroup(): void
    {
        $cookieGroup = new CookieGroup(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_STATISTICAL);

        $this->collectCookies($cookieGroup);

        static::assertSame('1', $cookieGroup->getEntries()?->get('order-attribution-enabled')?->value);
    }

    /**
     * @param array<string, mixed> $attribution
     * @param array<string, string> $expected
     */
    #[DataProvider('attributionProvider')]
    public function testMapsTheCookieToCustomFields(array $attribution, array $expected): void
    {
        $this->pushRequest([
            'order-attribution-enabled' => '1',
            'order-attribution' => json_encode($attribution, \JSON_THROW_ON_ERROR),
        ]);

        static::assertSame($expected, $this->convertCart()['customFields'] ?? []);
    }

    public static function attributionProvider(): \Generator
    {
        yield 'campaign with all parameters and the referrer' => [
            [
                'utm_source' => 'google',
                'utm_medium' => 'cpc',
                'utm_campaign' => 'summer',
                'utm_term' => 'running shoes',
                'utm_content' => 'banner-a',
                'referrer' => 'www.google.com',
            ],
            [
                'sw_referral_source' => 'google',
                'sw_utm_source' => 'google',
                'sw_utm_medium' => 'cpc',
                'sw_utm_campaign' => 'summer',
                'sw_utm_term' => 'running shoes',
                'sw_utm_content' => 'banner-a',
                'sw_referrer' => 'www.google.com',
            ],
        ];

        yield 'AI assistant that tags its links' => [
            ['utm_source' => 'chatgpt.com'],
            ['sw_referral_source' => 'chatgpt', 'sw_utm_source' => 'chatgpt.com'],
        ];

        yield 'AI assistant that is only visible in the referrer' => [
            ['referrer' => 'www.perplexity.ai'],
            ['sw_referral_source' => 'perplexity', 'sw_referrer' => 'www.perplexity.ai'],
        ];

        yield 'host that only looks like an AI assistant' => [
            ['referrer' => 'chatgpt.com.example.org'],
            ['sw_referral_source' => 'chatgpt.com.example.org', 'sw_referrer' => 'chatgpt.com.example.org'],
        ];

        yield 'campaign source takes precedence over the referrer' => [
            ['utm_source' => 'Newsletter', 'referrer' => 'chatgpt.com'],
            ['sw_referral_source' => 'newsletter', 'sw_utm_source' => 'Newsletter', 'sw_referrer' => 'chatgpt.com'],
        ];

        yield 'campaign without source and referrer' => [
            ['utm_campaign' => 'summer'],
            ['sw_utm_campaign' => 'summer'],
        ];

        yield 'surrounding whitespace is removed and non-ASCII text is kept' => [
            ['utm_campaign' => '  Frühjahr 🌷 '],
            ['sw_utm_campaign' => 'Frühjahr 🌷'],
        ];

        yield 'longest accepted value' => [
            ['utm_campaign' => str_repeat('ü', 255)],
            ['sw_utm_campaign' => str_repeat('ü', 255)],
        ];

        yield 'only unusable values are dropped' => [
            [
                'utm_source' => 'google',
                'utm_medium' => ['cpc'],
                'utm_campaign' => str_repeat('a', 256),
                'utm_term' => "running\nshoes",
                'utm_content' => '  ',
                'utm_unknown' => 'x',
            ],
            ['sw_referral_source' => 'google', 'sw_utm_source' => 'google'],
        ];

        yield 'referrer with path and query' => [['referrer' => 'https://mail.example.com/inbox?user=jane'], []];
        yield 'referrer that is not a host name' => [['referrer' => 'jane doe'], []];
    }

    /**
     * @param array<string, mixed> $cookies
     */
    #[DataProvider('ignoredCookiesProvider')]
    public function testIgnoresTheCookie(array $cookies, bool $enabled = true): void
    {
        $this->pushRequest($cookies);

        static::assertSame([], $this->convertCart(enabled: $enabled));
    }

    public static function ignoredCookiesProvider(): \Generator
    {
        $attribution = '{"utm_source":"google"}';

        yield 'consent missing' => [['order-attribution' => $attribution]];
        yield 'consent declined' => [['order-attribution-enabled' => '0', 'order-attribution' => $attribution]];
        yield 'disabled for the sales channel, but enabled for another one on the same host' => [
            ['order-attribution-enabled' => '1', 'order-attribution' => $attribution],
            false,
        ];
        yield 'direct visit' => [['order-attribution-enabled' => '1']];
        yield 'not JSON' => [['order-attribution-enabled' => '1', 'order-attribution' => '{']];
        yield 'JSON without fields' => [['order-attribution-enabled' => '1', 'order-attribution' => '1']];
        yield 'cookie array' => [['order-attribution-enabled' => '1', 'order-attribution' => ['utm_source' => 'google']]];
    }

    /**
     * @param array<string, string> $unusableTypes
     */
    #[DataProvider('unusableCustomFieldTypesProvider')]
    public function testSkipsCustomFieldsThatCannotStoreText(array $unusableTypes): void
    {
        $this->pushRequest([
            'order-attribution-enabled' => '1',
            'order-attribution' => '{"utm_source":"google","utm_medium":"cpc"}',
        ]);

        static::assertSame(
            ['customFields' => ['sw_utm_source' => 'google']],
            $this->convertCart(customFieldTypes: ['sw_utm_source' => CustomFieldTypes::TEXT, ...$unusableTypes])
        );
    }

    public static function unusableCustomFieldTypesProvider(): \Generator
    {
        yield 'deleted or inactive' => [[]];

        foreach ([
            CustomFieldTypes::INT,
            CustomFieldTypes::FLOAT,
            CustomFieldTypes::BOOL,
            CustomFieldTypes::DATETIME,
            CustomFieldTypes::PRICE,
            CustomFieldTypes::JSON,
            CustomFieldTypes::SELECT,
        ] as $type) {
            yield $type => [['sw_utm_medium' => $type]];
        }
    }

    public function testKeepsCustomFieldsOfOtherListeners(): void
    {
        $this->pushRequest(self::COOKIES);

        static::assertSame(
            ['customFields' => ['delivery_note' => 'Ring twice', 'sw_utm_campaign' => 'summer']],
            $this->convertCart(['customFields' => ['delivery_note' => 'Ring twice']])
        );
        static::assertSame(
            ['customFields' => ['sw_utm_campaign' => 'winter']],
            $this->convertCart(['customFields' => ['sw_utm_campaign' => 'winter']])
        );
    }

    #[DataProvider('otherRouteProvider')]
    public function testIgnoresOrdersOfOtherRequests(string $route): void
    {
        $this->pushRequest(self::COOKIES, $route);

        static::assertSame([], $this->convertCart());
    }

    public static function otherRouteProvider(): \Generator
    {
        yield 'Store API order' => ['store-api.checkout.cart.order'];
        yield 'Administration order' => ['api.proxy-order.create'];
        yield 'order edit in the Administration' => ['api.action.order.recalculate'];
    }

    public function testIgnoresOrdersWithoutARequest(): void
    {
        static::assertSame([], $this->convertCart());
    }

    public function testIgnoresARecalculationDuringTheCheckoutRequest(): void
    {
        $this->pushRequest(self::COOKIES);

        static::assertSame([], $this->convertCart(conversionContext: (new OrderConversionContext())->setIncludePersistentData(false)));
    }

    /**
     * @param array<string, mixed> $cookies
     */
    private function pushRequest(array $cookies, string $route = 'frontend.checkout.finish.order'): void
    {
        $this->requestStack->push(new Request(attributes: ['_route' => $route], cookies: $cookies));
    }

    private function collectCookies(CookieGroup $cookieGroup, bool $enabled = true): CookieGroupCollection
    {
        $event = new CookieGroupCollectEvent(new CookieGroupCollection([$cookieGroup]), new Request(), $this->context);
        $this->createSubscriber($enabled)->offerCookie($event);

        return $event->cookieGroupCollection;
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, string>|null $customFieldTypes
     *
     * @return array<mixed>
     */
    private function convertCart(
        array $order = [],
        bool $enabled = true,
        ?array $customFieldTypes = null,
        OrderConversionContext $conversionContext = new OrderConversionContext(),
    ): array {
        $event = new CartConvertedEvent(new Cart('token'), $order, $this->context, $conversionContext);
        $this->createSubscriber($enabled, $customFieldTypes)->addCustomFields($event);

        return $event->getConvertedCart();
    }

    /**
     * @param array<string, string>|null $customFieldTypes
     */
    private function createSubscriber(bool $enabled, ?array $customFieldTypes = null): OrderAttributionSubscriber
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn($customFieldTypes ?? array_fill_keys([
            'sw_referral_source',
            'sw_utm_source',
            'sw_utm_medium',
            'sw_utm_campaign',
            'sw_utm_term',
            'sw_utm_content',
            'sw_referrer',
        ], CustomFieldTypes::TEXT));

        return new OrderAttributionSubscriber(
            $this->requestStack,
            new StaticSystemConfigService([$this->context->getSalesChannelId() => ['core.cart.orderAttributionEnabled' => $enabled]]),
            new CustomFieldService($connection),
        );
    }
}
