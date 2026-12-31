<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Cache\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\ProspectiveAddress;
use Shopware\Core\Checkout\Customer\ProspectiveCustomer;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Cache\Event\HttpCacheCookieEvent;
use Shopware\Core\Framework\Adapter\Cache\Http\CacheHeadersService;
use Shopware\Core\Framework\Adapter\Cache\Http\CacheRelevantRulesResolver;
use Shopware\Core\Framework\Adapter\Cache\Http\Extension\ResolveHttpCacheVariantHeadersExtension;
use Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheKeyGenerator;
use Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheVariantHeaders;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\RuleAreas;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\Framework\Test\TestCaseBase\EventDispatcherBehaviour;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\Country\Aggregate\CountryState\CountryStateEntity;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\Tax\TaxCollection;
use Shopware\Core\System\Tax\TaxEntity;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CacheHeadersService::class)]
class CacheHeadersServiceTest extends TestCase
{
    use EventDispatcherBehaviour;

    private const TAX_ID = '0191b0e4b7a97243b0f2fca1f9b0d2a1';

    /**
     * @var array<string, string>
     */
    private static array $hashes = [];

    private CacheHeadersService $cacheHeadersService;

    private EventDispatcher $eventDispatcher;

    protected function setUp(): void
    {
        $this->eventDispatcher = new EventDispatcher();
        $extensionDispatcher = new ExtensionDispatcher($this->eventDispatcher);

        $this->cacheHeadersService = new CacheHeadersService(
            $extensionDispatcher,
            new CacheRelevantRulesResolver($extensionDispatcher),
            [],
            $this->eventDispatcher,
            new HttpCacheVariantHeaders($extensionDispatcher),
        );
    }

    #[DataProvider('cashHashProvider')]
    public function testGenerateCashHashWithItemsInCart(?CustomerEntity $customer, Cart $cart, bool $hasCookie, ?string $hashName = null): void
    {
        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext->expects($this->atLeastOnce())->method('getCustomer')->willReturn($customer);
        if ($customer !== null) {
            $salesChannelContext->expects($this->once())
                ->method('getRuleIdsByAreas')
                ->with([RuleAreas::PRODUCT_AREA])
                ->willReturn(['matched-rule']);
        }

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $salesChannelContext);

        if ($hasCookie === false) {
            $request->cookies->set(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE, 'foo');
        }

        $response = new Response();

        $this->cacheHeadersService->applyCacheHash($request, $salesChannelContext, $cart, $response);

        if ($hasCookie) {
            static::assertTrue($response->headers->has('set-cookie'));

            $cookies = array_filter($response->headers->getCookies(), static fn (Cookie $cookie): bool => $cookie->getName() === HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE);

            static::assertCount(1, $cookies);
            $cookie = array_shift($cookies);

            static::assertNotNull($cookie->getValue());
            if ($hashName) {
                self::$hashes[$hashName] ??= $cookie->getValue();

                foreach (self::$hashes as $name => $value) {
                    if ($hashName === $name) {
                        static::assertSame(
                            $value,
                            $cookie->getValue(),
                            \sprintf('Hashes for state "%s" did not match, got "%s", but expected "%s"', $hashName, $cookie->getValue(), $value)
                        );
                    } else {
                        static::assertNotSame(
                            $value,
                            $cookie->getValue(),
                            \sprintf('Hashes for state "%s" and state "%s" should not match, but did match.', $hashName, $name)
                        );
                    }
                }
            }

            static::assertSame($cookie->getValue(), $response->headers->get(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE));
        } else {
            $cookies = $response->headers->getCookies();
            static::assertNotCount(0, $cookies, 'the client cookie should be cleared');

            foreach ($cookies as $cookie) {
                static::assertSame(1, $cookie->getExpiresTime(), 'cookie should expire');
            }

            static::assertNull($response->headers->get(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE));
        }
    }

    /**
     * @return iterable<string, array<int, CustomerEntity|Cart|bool|string|null>>
     */
    public static function cashHashProvider(): iterable
    {
        $emptyCart = new Cart('empty');
        $customer = new CustomerEntity();
        $customer->setGuest(false);

        $guest = new CustomerEntity();
        $guest->setGuest(true);

        $filledCart = new Cart('filled');
        $filledCart->add(new LineItem('test', 'test', 'test'));

        yield 'Test with no logged in customer' => [null, $emptyCart, false];
        yield 'Test with filled cart' => [null, $filledCart, true, 'not-logged-in'];
        // all logged in customer should share the same cache hash if no rules match
        yield 'Test with logged in customer' => [$customer, $emptyCart, true, 'logged-in'];
        yield 'Test with filled cart and logged in customer' => [$customer, $filledCart, true, 'logged-in'];
        yield 'Test with guest customer' => [$guest, $emptyCart, true, 'guest'];
    }

    #[DataProvider('clearedCookieSecureProvider')]
    public function testClearedCacheHashCookieUsesRequestScheme(string $uri, bool $expectedSecure): void
    {
        $request = Request::create($uri);
        $request->cookies->set(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE, 'foo');

        $response = new Response();

        $this->cacheHeadersService->applyCacheHash(
            $request,
            $this->createCacheHashContext(Defaults::LANGUAGE_SYSTEM),
            new Cart('empty'),
            $response,
        );

        $cookies = array_values(array_filter(
            $response->headers->getCookies(),
            static fn (Cookie $cookie): bool => $cookie->getName() === HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE,
        ));

        static::assertCount(1, $cookies);
        static::assertSame($expectedSecure, $cookies[0]->isSecure());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function clearedCookieSecureProvider(): iterable
    {
        yield 'HTTP request clears an insecure cookie' => ['http://localhost', false];
        yield 'HTTPS request clears a secure cookie' => ['https://localhost', true];
    }

    public function testTheSameContextHashesTheSameInEveryScope(): void
    {
        $storefront = $this->cacheHeadersService->applyCacheHash(
            new Request(attributes: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]]),
            $this->createCacheHashContext('language-a'),
            $this->createFilledCart(),
            new Response()
        );

        $storeApi = $this->cacheHeadersService->applyCacheHash(
            new Request(attributes: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]]),
            $this->createCacheHashContext('language-a'),
            $this->createFilledCart(),
            new Response()
        );

        static::assertInstanceOf(HttpCacheCookieEvent::class, $storefront);
        static::assertInstanceOf(HttpCacheCookieEvent::class, $storeApi);
        static::assertSame('language-a', $storefront->get(HttpCacheCookieEvent::LANGUAGE_ID));
        static::assertSame('language-a', $storeApi->get(HttpCacheCookieEvent::LANGUAGE_ID));
        static::assertSame($storefront->getHash(), $storeApi->getHash());
    }

    public function testCacheHashIgnoresTaxRulesWithoutAPriceBasis(): void
    {
        $event = $this->cacheHeadersService->applyCacheHash(
            new Request(),
            $this->createCacheHashContext('language-a'),
            $this->createFilledCart(),
            new Response()
        );

        static::assertInstanceOf(HttpCacheCookieEvent::class, $event);
        static::assertNull($event->get(HttpCacheCookieEvent::TAX_RULES));
    }

    public function testCacheHashSeparatesTaxRatesForTheNetBasisWithGrossDisplay(): void
    {
        $germany = $this->applyPriceBasisCacheHash(CustomerGroupEntity::PRICE_BASIS_NET, 'gross', 19.0);
        $austria = $this->applyPriceBasisCacheHash(CustomerGroupEntity::PRICE_BASIS_NET, 'gross', 20.0);

        static::assertInstanceOf(HttpCacheCookieEvent::class, $germany);
        static::assertInstanceOf(HttpCacheCookieEvent::class, $austria);

        static::assertNotNull($germany->get(HttpCacheCookieEvent::TAX_RULES));
        static::assertNotSame($germany->getHash(), $austria->getHash());
    }

    public function testCacheHashSeparatesTaxRatesForTheGrossBasisWithNetDisplay(): void
    {
        $germany = $this->applyPriceBasisCacheHash(CustomerGroupEntity::PRICE_BASIS_GROSS, 'net', 19.0);
        $austria = $this->applyPriceBasisCacheHash(CustomerGroupEntity::PRICE_BASIS_GROSS, 'net', 20.0);

        static::assertInstanceOf(HttpCacheCookieEvent::class, $germany);
        static::assertInstanceOf(HttpCacheCookieEvent::class, $austria);

        static::assertNotNull($germany->get(HttpCacheCookieEvent::TAX_RULES));
        static::assertNotSame($germany->getHash(), $austria->getHash());
    }

    public function testCacheHashIgnoresTaxRulesWhenTheBasisMatchesTheDisplayState(): void
    {
        $event = $this->applyPriceBasisCacheHash(CustomerGroupEntity::PRICE_BASIS_GROSS, 'gross', 19.0);

        static::assertInstanceOf(HttpCacheCookieEvent::class, $event);
        static::assertNull($event->get(HttpCacheCookieEvent::TAX_RULES));
    }

    public function testStoreNonDefaultLanguageRequiresCacheHash(): void
    {
        $request = new Request(attributes: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]]);

        $event = $this->cacheHeadersService->applyCacheHash(
            $request,
            $this->createCacheHashContext('language-a'),
            new Cart('empty'),
            new Response()
        );

        static::assertInstanceOf(HttpCacheCookieEvent::class, $event);
        static::assertSame('language-a', $event->get(HttpCacheCookieEvent::LANGUAGE_ID));
    }

    public function testStoreApiHeaderProvidedLanguageDoesNotRequireCacheHash(): void
    {
        $request = new Request(attributes: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]]);
        // the header carries the effective language, it is part of the cache key instead of the hash
        $request->headers->set(PlatformRequest::HEADER_LANGUAGE_ID, 'language-a');

        $event = $this->cacheHeadersService->applyCacheHash(
            $request,
            $this->createCacheHashContext('language-a'),
            new Cart('empty'),
            new Response()
        );

        static::assertNull($event);
    }

    public function testStoreApiHeaderWithDifferentCasingRequiresCacheHash(): void
    {
        $request = new Request(attributes: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]]);
        // language ids are matched byte-exact; a differently cased header is a different value,
        // so it does not represents the correct language and the hash is required
        $request->headers->set(PlatformRequest::HEADER_LANGUAGE_ID, 'LANGUAGE-A');

        $event = $this->cacheHeadersService->applyCacheHash(
            $request,
            $this->createCacheHashContext('language-a'),
            new Cart('empty'),
            new Response()
        );

        static::assertInstanceOf(HttpCacheCookieEvent::class, $event);
        static::assertSame('language-a', $event->get(HttpCacheCookieEvent::LANGUAGE_ID));
    }

    public function testStorefrontNonDefaultLanguageDoesNotRequireCacheHash(): void
    {
        $request = new Request(attributes: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]]);
        $request->headers->set(PlatformRequest::HEADER_LANGUAGE_ID, 'language-a');

        $event = $this->cacheHeadersService->applyCacheHash(
            $request,
            $this->createCacheHashContext('language-a'),
            new Cart('empty'),
            new Response()
        );

        // storefront language is carried by the domain URL, so custom language should not trigger hash generation
        static::assertNull($event);
    }

    public function testAProspectiveCustomerRequiresCacheHash(): void
    {
        // the address can match zip code, guest and order history rules without changing the country
        $event = $this->cacheHeadersService->applyCacheHash(
            new Request(),
            $this->createCacheHashContext(Defaults::LANGUAGE_SYSTEM, prospectiveCustomer: new ProspectiveCustomer(
                new ProspectiveAddress('country-default', zipcode: '48624'),
                null,
                new CustomerEntity(),
            )),
            new Cart('empty'),
            new Response()
        );

        static::assertInstanceOf(HttpCacheCookieEvent::class, $event);
    }

    public function testNonDefaultShippingCountryRequiresCacheHash(): void
    {
        // an anonymous visitor can persist a shipping country via the context switch route;
        // it is invisible to the cache key (any route scope), so it must trigger the cache hash
        $event = $this->cacheHeadersService->applyCacheHash(
            new Request(),
            $this->createCacheHashContext(Defaults::LANGUAGE_SYSTEM, 'country-tax-free'),
            new Cart('empty'),
            new Response()
        );

        static::assertInstanceOf(HttpCacheCookieEvent::class, $event);
    }

    public function testDefaultShippingCountryDoesNotRequireCacheHash(): void
    {
        $event = $this->cacheHeadersService->applyCacheHash(
            new Request(),
            $this->createCacheHashContext(Defaults::LANGUAGE_SYSTEM),
            new Cart('empty'),
            new Response()
        );

        static::assertNull($event);
    }

    public function testAChosenStateRequiresTheCacheHashWhenPricesDeriveFromItsTaxRates(): void
    {
        $event = $this->cacheHeadersService->applyCacheHash(
            new Request(),
            $this->createGuestContextWithChosenState(CustomerGroupEntity::PRICE_BASIS_NET, 'gross'),
            new Cart('empty'),
            new Response()
        );

        static::assertInstanceOf(HttpCacheCookieEvent::class, $event);
        static::assertNotNull($event->get(HttpCacheCookieEvent::TAX_RULES));
    }

    public function testAChosenStateNeedsNoCacheHashWhenTheBasisMatchesTheDisplayState(): void
    {
        $event = $this->cacheHeadersService->applyCacheHash(
            new Request(),
            $this->createGuestContextWithChosenState(CustomerGroupEntity::PRICE_BASIS_GROSS, 'gross'),
            new Cart('empty'),
            new Response()
        );

        static::assertNull($event);
    }

    public function testNonDefaultPaymentMethodRequiresCacheHash(): void
    {
        // switchable anonymously and rules (e.g. price rules) can condition on the payment method
        $event = $this->cacheHeadersService->applyCacheHash(
            new Request(),
            $this->createCacheHashContext(Defaults::LANGUAGE_SYSTEM, paymentMethodId: 'payment-invoice'),
            new Cart('empty'),
            new Response()
        );

        static::assertInstanceOf(HttpCacheCookieEvent::class, $event);
    }

    public function testNonDefaultShippingMethodRequiresCacheHash(): void
    {
        // switchable anonymously and rules (e.g. price rules) can condition on the shipping method
        $event = $this->cacheHeadersService->applyCacheHash(
            new Request(),
            $this->createCacheHashContext(Defaults::LANGUAGE_SYSTEM, shippingMethodId: 'shipping-express'),
            new Cart('empty'),
            new Response()
        );

        static::assertInstanceOf(HttpCacheCookieEvent::class, $event);
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed without replacement
     */
    #[DataProvider('legacyDomainCurrencyProvider')]
    #[DisabledFeatures(['CACHE_REWORK', 'v6.8.0.0'])]
    public function testLegacyCacheHashUsesTheDomainCurrencyAsDefault(string $currencyId, bool $requiresHash): void
    {
        $request = new Request(attributes: [SalesChannelRequest::ATTRIBUTE_DOMAIN_CURRENCY_ID => 'domain-currency']);

        $event = $this->cacheHeadersService->applyCacheHash(
            $request,
            $this->createCacheHashContext(Defaults::LANGUAGE_SYSTEM, currencyId: $currencyId),
            new Cart('empty'),
            new Response(),
        );

        static::assertSame($requiresHash, $event instanceof HttpCacheCookieEvent);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function legacyDomainCurrencyProvider(): iterable
    {
        yield 'configured domain currency needs no hash' => ['domain-currency', false];
        yield 'sales channel currency differs from domain currency and needs a hash' => [Defaults::CURRENCY, true];
    }

    public function testCurrencyChangeLeadsToDifferentCacheHash(): void
    {
        $request = new Request();
        $salesChannelContextMock = static::createStub(SalesChannelContext::class);
        $salesChannelContextMock->method('getSalesChannel')->willReturn((new SalesChannelEntity())->assign([
            'currencyId' => Defaults::CURRENCY,
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'countryId' => 'country-default',
            'paymentMethodId' => 'payment-default',
            'shippingMethodId' => 'shipping-default',
        ]));
        $salesChannelContextMock->method('getCurrencyId')->willReturn(Defaults::CURRENCY);
        $salesChannelContextMock->method('getShippingLocation')->willReturn(self::createShippingLocation());
        $salesChannelContextMock->method('getPaymentMethod')->willReturn((new PaymentMethodEntity())->assign(['id' => 'payment-default']));
        $salesChannelContextMock->method('getShippingMethod')->willReturn((new ShippingMethodEntity())->assign(['id' => 'shipping-default']));
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $salesChannelContextMock);

        $response = new Response();

        $this->cacheHeadersService->applyCacheHash($request, $salesChannelContextMock, new Cart('cart'), $response);

        $cookies = $response->headers->getCookies();
        static::assertCount(0, $cookies);

        $salesChannelContextMock = static::createStub(SalesChannelContext::class);
        $salesChannelContextMock->method('getSalesChannel')->willReturn((new SalesChannelEntity())->assign(['currencyId' => Defaults::CURRENCY, 'languageId' => Defaults::LANGUAGE_SYSTEM]));
        $salesChannelContextMock->method('getCurrencyId')->willReturn('foo');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $salesChannelContextMock);

        $this->cacheHeadersService->applyCacheHash($request, $salesChannelContextMock, new Cart('cart'), $response);

        $cookies = $response->headers->getCookies();
        static::assertNotCount(0, $cookies);
        // assert cache hash exist when currency is set to different value then the sales channel default
        static::assertSame(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE, $cookies[0]->getName());
        $firstHash = $cookies[0]->getValue();

        $salesChannelContextMock = static::createStub(SalesChannelContext::class);
        $salesChannelContextMock->method('getSalesChannel')->willReturn((new SalesChannelEntity())->assign(['currencyId' => Defaults::CURRENCY, 'languageId' => Defaults::LANGUAGE_SYSTEM]));
        $salesChannelContextMock->method('getCurrencyId')->willReturn('bar');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $salesChannelContextMock);

        $this->cacheHeadersService->applyCacheHash($request, $salesChannelContextMock, new Cart('cart'), $response);

        $cookies = $response->headers->getCookies();
        static::assertNotCount(0, $cookies);
        static::assertSame(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE, $cookies[0]->getName());
        $secondHash = $cookies[0]->getValue();
        // assert cache hash is different when currency id is different
        static::assertNotSame($firstHash, $secondHash);
    }

    public function testCacheCookieStaysTheSameIfEventPartsAreSortedDifferently(): void
    {
        $customer = new CustomerEntity();
        $customer->setGuest(false);
        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $salesChannelContext->method('getCustomer')->willReturn($customer);

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $salesChannelContext);

        $firstResponse = new Response();
        $this->cacheHeadersService->applyCacheHash($request, $salesChannelContext, new Cart('cart'), $firstResponse);

        $firstCacheCookie = $firstResponse->headers->getCookies(ResponseHeaderBag::COOKIES_ARRAY)['']['/'][HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE];
        static::assertInstanceOf(Cookie::class, $firstCacheCookie);

        $this->addEventListener($this->eventDispatcher, HttpCacheCookieEvent::class, static function (HttpCacheCookieEvent $event): void {
            $ruleIds = $event->get('rule-ids');
            self::assertIsArray($ruleIds);
            $event->remove('rule-ids');
            $event->add('rule-ids', $ruleIds);
        });

        $secondResponse = new Response();
        $this->cacheHeadersService->applyCacheHash($request, $salesChannelContext, new Cart('cart'), $secondResponse);

        $secondCacheCookie = $secondResponse->headers->getCookies(ResponseHeaderBag::COOKIES_ARRAY)['']['/'][HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE];
        static::assertInstanceOf(Cookie::class, $secondCacheCookie);

        static::assertSame($firstCacheCookie->getValue(), $secondCacheCookie->getValue());
    }

    public function testCacheCookieHasNoCacheValueIfSetInEvent(): void
    {
        $customer = new CustomerEntity();
        $customer->setGuest(false);
        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $salesChannelContext->method('getCustomer')->willReturn($customer);

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $salesChannelContext);

        $firstResponse = new Response();
        $this->cacheHeadersService->applyCacheHash($request, $salesChannelContext, new Cart('cart'), $firstResponse);

        $firstCacheCookie = $firstResponse->headers->getCookies(ResponseHeaderBag::COOKIES_ARRAY)['']['/'][HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE];
        static::assertInstanceOf(Cookie::class, $firstCacheCookie);

        $this->addEventListener($this->eventDispatcher, HttpCacheCookieEvent::class, static function (HttpCacheCookieEvent $event): void {
            $event->isCacheable = false;
        });

        $secondResponse = new Response();
        $result = $this->cacheHeadersService->applyCacheHash($request, $salesChannelContext, new Cart('cart'), $secondResponse);
        static::assertInstanceOf(HttpCacheCookieEvent::class, $result);

        $secondCacheCookie = $secondResponse->headers->getCookies(ResponseHeaderBag::COOKIES_ARRAY)['']['/'][HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE];
        static::assertInstanceOf(Cookie::class, $secondCacheCookie);

        static::assertNotSame($firstCacheCookie->getValue(), $secondCacheCookie->getValue());
        static::assertSame(HttpCacheCookieEvent::NOT_CACHEABLE, $secondCacheCookie->getValue());
        static::assertSame(HttpCacheCookieEvent::NOT_CACHEABLE, $result->getHash());
    }

    public function testSetLanguageCurrencyHeaders(): void
    {
        $response = new Response();

        $context = $this->createMock(SalesChannelContext::class);
        $context->expects($this->once())->method('getLanguageId')->willReturn('language-id');
        $context->expects($this->once())->method('getCurrencyId')->willReturn('currency-id');

        $this->cacheHeadersService->applyCacheHeaders(new Request(), $context, $response);

        static::assertSame('language-id', $response->headers->get(PlatformRequest::HEADER_LANGUAGE_ID));
        static::assertSame('currency-id', $response->headers->get(PlatformRequest::HEADER_CURRENCY_ID));

        static::assertTrue($response->headers->has(PlatformRequest::HEADER_LANGUAGE_ID), 'Vary header should always be set');
        $vary = $response->headers->all('vary');
        static::assertCount(5, $vary);
        static::assertContains(PlatformRequest::HEADER_ACCESS_KEY, $vary);
        static::assertContains(PlatformRequest::HEADER_LANGUAGE_ID, $vary);
        static::assertContains(PlatformRequest::HEADER_CURRENCY_ID, $vary);
        static::assertContains(PlatformRequest::HEADER_INCLUDE_SEO_URLS, $vary);
        static::assertContains(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE, $vary);
    }

    public function testVariantHeadersAddedByExtensionAreAddedToVary(): void
    {
        $this->addEventListener(
            $this->eventDispatcher,
            ResolveHttpCacheVariantHeadersExtension::NAME . '.pre',
            static function (ResolveHttpCacheVariantHeadersExtension $extension): void {
                $extension->headers[] = 'x-acme-store';
            }
        );

        $response = new Response();
        $response->setVary('accept-encoding');

        $this->cacheHeadersService->applyCacheHeaders(new Request(), static::createStub(SalesChannelContext::class), $response);

        $vary = $response->headers->all('vary');
        static::assertCount(7, $vary, 'the existing value, the five built-in headers and the added one');
        static::assertContains('accept-encoding', $vary);
        static::assertContains('x-acme-store', $vary);
        static::assertContains(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE, $vary);
    }

    public function testCustomCacheRelevantCookiesInfluenceTheStateCookie(): void
    {
        $extensionDispatcher = new ExtensionDispatcher($this->eventDispatcher);
        $cacheHeadersService = new CacheHeadersService(
            $extensionDispatcher,
            new CacheRelevantRulesResolver($extensionDispatcher),
            ['my-custom-cookie'],
            $this->eventDispatcher,
            new HttpCacheVariantHeaders($extensionDispatcher),
        );

        $request = new Request();
        $salesChannelContextMock = static::createStub(SalesChannelContext::class);
        $salesChannelContextMock->method('getSalesChannel')->willReturn((new SalesChannelEntity())->assign([
            'currencyId' => Defaults::CURRENCY,
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'countryId' => 'country-default',
            'paymentMethodId' => 'payment-default',
            'shippingMethodId' => 'shipping-default',
        ]));
        $salesChannelContextMock->method('getCurrencyId')->willReturn(Defaults::CURRENCY);
        $salesChannelContextMock->method('getShippingLocation')->willReturn(self::createShippingLocation());
        $salesChannelContextMock->method('getPaymentMethod')->willReturn((new PaymentMethodEntity())->assign(['id' => 'payment-default']));
        $salesChannelContextMock->method('getShippingMethod')->willReturn((new ShippingMethodEntity())->assign(['id' => 'shipping-default']));
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $salesChannelContextMock);

        $response = new Response();

        $cacheHeadersService->applyCacheHash($request, $salesChannelContextMock, new Cart('cart'), $response);

        $cookies = $response->headers->getCookies();
        static::assertCount(0, $cookies);

        $request->cookies->set('my-custom-cookie', 'foo');

        $cacheHeadersService->applyCacheHash($request, $salesChannelContextMock, new Cart('cart'), $response);

        $cookies = $response->headers->getCookies();
        static::assertNotCount(0, $cookies);
        // assert cache hash exist when customCookie is set
        static::assertSame(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE, $cookies[0]->getName());
        $firstHash = $cookies[0]->getValue();

        $request->cookies->set('my-custom-cookie', 'bar');

        $cacheHeadersService->applyCacheHash($request, $salesChannelContextMock, new Cart('cart'), $response);

        $cookies = $response->headers->getCookies();
        static::assertNotCount(0, $cookies);
        static::assertSame(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE, $cookies[0]->getName());
        $secondHash = $cookies[0]->getValue();
        // assert cache hash is different when custom cookie is different
        static::assertNotSame($firstHash, $secondHash);
    }

    private function applyPriceBasisCacheHash(string $priceBasis, string $taxState, float $taxRate): ?HttpCacheCookieEvent
    {
        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);
        $context->method('getRuleIds')->willReturn([]);
        $context->method('getRuleIdsByAreas')->willReturn([]);
        $context->method('getVersionId')->willReturn(Defaults::LIVE_VERSION);
        $context->method('getCurrencyId')->willReturn(Defaults::CURRENCY);
        $context->method('getTaxState')->willReturn($taxState);
        $context->method('getCurrentCustomerGroup')->willReturn(
            (new CustomerGroupEntity())->assign([
                'priceBasis' => $priceBasis,
                'displayGross' => $taxState === CartPrice::TAX_STATE_GROSS,
            ])
        );
        $context->method('getTaxRules')->willReturn(new TaxCollection([
            (new TaxEntity())->assign([
                'id' => self::TAX_ID,
                '_uniqueIdentifier' => self::TAX_ID,
                'taxRate' => $taxRate,
                'name' => 'tax',
                'position' => 1,
            ]),
        ]));

        return $this->cacheHeadersService->applyCacheHash(
            new Request(),
            $context,
            $this->createFilledCart(),
            new Response()
        );
    }

    private function createCacheHashContext(
        string $languageId,
        string $shippingCountryId = 'country-default',
        string $paymentMethodId = 'payment-default',
        string $shippingMethodId = 'shipping-default',
        ?ProspectiveCustomer $prospectiveCustomer = null,
        string $currencyId = Defaults::CURRENCY,
    ): SalesChannelContext {
        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $salesChannelContext->method('getCustomer')->willReturn(null);
        $salesChannelContext->method('getProspectiveCustomer')->willReturn($prospectiveCustomer);
        $salesChannelContext->method('getRuleIds')->willReturn([]);
        $salesChannelContext->method('getRuleIdsByAreas')->willReturn([]);
        $salesChannelContext->method('getVersionId')->willReturn(Defaults::LIVE_VERSION);
        $salesChannelContext->method('getCurrencyId')->willReturn($currencyId);
        $salesChannelContext->method('getLanguageId')->willReturn($languageId);
        $salesChannelContext->method('getTaxState')->willReturn('gross');
        $salesChannelContext->method('getShippingLocation')->willReturn(self::createShippingLocation($shippingCountryId));
        $salesChannelContext->method('getPaymentMethod')->willReturn((new PaymentMethodEntity())->assign(['id' => $paymentMethodId]));
        $salesChannelContext->method('getShippingMethod')->willReturn((new ShippingMethodEntity())->assign(['id' => $shippingMethodId]));
        $salesChannelContext->method('getSalesChannel')->willReturn(
            (new SalesChannelEntity())->assign([
                'currencyId' => Defaults::CURRENCY,
                'languageId' => Defaults::LANGUAGE_SYSTEM,
                'countryId' => 'country-default',
                'paymentMethodId' => 'payment-default',
                'shippingMethodId' => 'shipping-default',
            ])
        );

        return $salesChannelContext;
    }

    private function createGuestContextWithChosenState(string $priceBasis, string $taxState): SalesChannelContext
    {
        $country = (new CountryEntity())->assign(['id' => 'country-default']);
        $state = (new CountryStateEntity())->assign(['id' => 'state-chosen', 'countryId' => 'country-default']);

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);
        $context->method('getRuleIds')->willReturn([]);
        $context->method('getRuleIdsByAreas')->willReturn([]);
        $context->method('getVersionId')->willReturn(Defaults::LIVE_VERSION);
        $context->method('getCurrencyId')->willReturn(Defaults::CURRENCY);
        $context->method('getLanguageId')->willReturn(Defaults::LANGUAGE_SYSTEM);
        $context->method('getTaxState')->willReturn($taxState);
        $context->method('getCurrentCustomerGroup')->willReturn(
            (new CustomerGroupEntity())->assign([
                'priceBasis' => $priceBasis,
                'displayGross' => $taxState === CartPrice::TAX_STATE_GROSS,
            ])
        );
        $context->method('getTaxRules')->willReturn(new TaxCollection([
            (new TaxEntity())->assign([
                'id' => self::TAX_ID,
                '_uniqueIdentifier' => self::TAX_ID,
                'taxRate' => 19.0,
                'name' => 'tax',
                'position' => 1,
            ]),
        ]));
        $context->method('getShippingLocation')->willReturn(new ShippingLocation($country, $state, null));
        $context->method('getPaymentMethod')->willReturn((new PaymentMethodEntity())->assign(['id' => 'payment-default']));
        $context->method('getShippingMethod')->willReturn((new ShippingMethodEntity())->assign(['id' => 'shipping-default']));
        $context->method('getSalesChannel')->willReturn(
            (new SalesChannelEntity())->assign([
                'currencyId' => Defaults::CURRENCY,
                'languageId' => Defaults::LANGUAGE_SYSTEM,
                'countryId' => 'country-default',
                'paymentMethodId' => 'payment-default',
                'shippingMethodId' => 'shipping-default',
            ])
        );

        return $context;
    }

    private static function createShippingLocation(string $countryId = 'country-default'): ShippingLocation
    {
        return ShippingLocation::createFromCountry(
            (new CountryEntity())->assign(['id' => $countryId])
        );
    }

    private function createFilledCart(): Cart
    {
        $cart = new Cart('filled');
        $cart->add(new LineItem('test', 'test', 'test'));

        return $cart;
    }
}
