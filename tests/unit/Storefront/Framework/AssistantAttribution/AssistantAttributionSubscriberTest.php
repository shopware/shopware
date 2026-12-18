<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Framework\AssistantAttribution;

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
use Shopware\Core\Framework\Adapter\Cache\Event\HttpCacheKeyEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Storefront\Framework\AssistantAttribution\AssistantAttributionSubscriber;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AssistantAttributionSubscriber::class)]
class AssistantAttributionSubscriberTest extends TestCase
{
    private Session $session;

    private RequestStack $stack;

    private SalesChannelContext $context;

    private AssistantAttributionSubscriber $subscriber;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->stack = new RequestStack();
        $this->context = Generator::generateSalesChannelContext();
        $this->clock = new MockClock('2026-04-03T08:00:00Z');
        $this->subscriber = new AssistantAttributionSubscriber($this->stack, $this->clock, enabled: true);
    }

    public function testDisabledFeatureAddsNoCookies(): void
    {
        $group = new CookieGroup(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_STATISTICAL);
        $event = new CookieGroupCollectEvent(new CookieGroupCollection([$group]), new Request(), $this->context);
        $disabled = new AssistantAttributionSubscriber($this->stack, $this->clock, enabled: false);
        $disabled->collectCookies($event);
        static::assertNull($group->getEntries());
    }

    public function testConsentIsOptional(): void
    {
        $group = new CookieGroup(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_STATISTICAL);
        $event = new CookieGroupCollectEvent(new CookieGroupCollection([$group]), new Request(), $this->context);
        $this->subscriber->collectCookies($event);
        static::assertSame('1', $group->getEntries()?->get('sw-assistant-attribution')?->value);
        static::assertFalse($group->isRequired);
    }

    public function testOrderPreservesFirstArrivalAndMostRecentSourceAcrossNavigation(): void
    {
        $this->visit($this->request('?utm_source=ChatGPT.com'));
        $this->clock->sleep(60);
        $this->visit($this->request('?utm_source=newsletter'));
        $this->visit($this->request('', 'https://store.example/item'));
        $this->visit($this->request('', 'https://payment.example/return', 'frontend.checkout.finish.page'));

        $first = ['source' => 'chatgpt', 'evidence' => 'utm_source', 'at' => '2026-04-03T08:00:00+00:00'];
        static::assertSame([
            'existing' => true,
            'sw_assistant_attribution' => [
                'version' => 1,
                'first' => $first,
                'last' => ['source' => 'other', 'evidence' => 'utm_source', 'at' => '2026-04-03T08:01:00+00:00'],
                'lastAssistant' => $first,
            ],
        ], $this->orderFields());
    }

    public function testOnlyCanonicalSourceAndEvidenceSurviveTheReferrer(): void
    {
        $this->visit($this->request('', 'https://www.perplexity.ai/search/private?query=sensitive'));
        $origin = ['source' => 'perplexity', 'evidence' => 'referrer', 'at' => '2026-04-03T08:00:00+00:00'];
        static::assertSame(['version' => 1, 'first' => $origin, 'last' => $origin, 'lastAssistant' => $origin], $this->orderFields()['sw_assistant_attribution']);
    }

    #[DataProvider('unattributedArrivals')]
    public function testUnknownOrMalformedInputCannotClaimAnAssistant(string $query, string $referrer): void
    {
        $this->visit($this->request($query, $referrer));
        static::assertSame(['existing' => true], $this->orderFields());
    }

    public static function unattributedArrivals(): \Generator
    {
        yield 'no evidence' => ['', ''];
        yield 'source array' => ['?utm_source[]=chatgpt', ''];
        yield 'substring in query' => ['?utm_source=notchatgpt.com', ''];
        yield 'misleading suffix' => ['', 'https://chatgpt.com.example.org/'];
        yield 'username in URL' => ['', 'https://user@chatgpt.com/'];
        yield 'non web scheme' => ['', 'ftp://chatgpt.com/'];
        yield 'a feed code alone cannot identify an assistant' => ['?referringSalesChannel=1234', ''];
    }

    public function testRevocationDiscardsSessionAttributionEvenAfterConsentReturns(): void
    {
        $this->visit($this->request('?utm_source=chatgpt'));
        $revoked = $this->request();
        $revoked->cookies->remove('sw-assistant-attribution');
        $this->visit($revoked);
        static::assertSame(['existing' => true], $this->orderFields());
    }

    public function testConsentIsCheckedAtCheckoutAndCannotBeInferredFromAnExistingSession(): void
    {
        $this->visit($this->request('?utm_source=claude.ai'));
        static::assertSame(['existing' => true], $this->orderFields(consented: false));
    }

    public function testOrderFromAnotherChannelCannotInheritTheSource(): void
    {
        $request = $this->request('?utm_source=chatgpt');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, 'other');
        $this->visit($request);
        static::assertSame(['existing' => true], $this->orderFields());
    }

    public function testNoSessionOrCacheChangeUntilOptIn(): void
    {
        $request = $this->request('?utm_source=chatgpt');
        $request->cookies->remove('sw-assistant-attribution');
        $cache = new HttpCacheKeyEvent($request);
        $this->subscriber->onCacheKey($cache);
        $this->visit($request);
        static::assertTrue($cache->isCacheable);
        static::assertFalse($this->session->isStarted());
        static::assertSame(['existing' => true], $this->orderFields());
    }

    public function testInternalCampaignDoesNotReplaceAnExternalReferral(): void
    {
        $this->visit($this->request('', 'https://gemini.google.com/'));
        $request = $this->request('?utm_source=internal');
        $request->headers->set('Sec-Fetch-Site', 'same-origin');
        $this->visit($request);
        static::assertSame('gemini', $this->orderFields()['sw_assistant_attribution']['last']['source']);
    }

    public function testStoreApiCannotRecordAttribution(): void
    {
        $request = $this->request('?utm_source=copilot');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, ['store-api']);
        $this->visit($request);
        static::assertSame(['existing' => true], $this->orderFields());
    }

    public function testAssistantBetweenTwoOtherArrivalsRemainsVisible(): void
    {
        $this->visit($this->request('?utm_source=advertisement'));
        $this->visit($this->request('', 'https://copilot.microsoft.com/'));
        $this->visit($this->request('?utm_source=newsletter'));
        $record = $this->orderFields()['sw_assistant_attribution'];
        static::assertSame('other', $record['first']['source']);
        static::assertSame('other', $record['last']['source']);
        static::assertSame('copilot', $record['lastAssistant']['source']);
    }

    public function testConsentedLandingBypassesSharedCache(): void
    {
        $request = $this->request('?utm_source=chatgpt.com');
        $cache = new HttpCacheKeyEvent($request);
        $this->subscriber->onCacheKey($cache);
        $this->visit($request);
        static::assertFalse($cache->isCacheable);
        static::assertTrue($request->attributes->getBoolean(PlatformRequest::ATTRIBUTE_NO_STORE));
    }

    private function request(string $query = '', string $referrer = '', string $route = 'frontend.detail.page'): Request
    {
        $request = Request::create('https://store.example/' . $query);
        $request->attributes->set('_route', $route);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, ['storefront']);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, $this->context->getSalesChannelId());
        $request->headers->set('Referer', $referrer);
        $request->cookies->set('sw-assistant-attribution', '1');
        $request->setSession($this->session);

        return $request;
    }

    private function visit(Request $request): void
    {
        $event = new ControllerEvent(static::createStub(HttpKernelInterface::class), static function (): void {}, $request, HttpKernelInterface::MAIN_REQUEST);
        $this->subscriber->onController($event);
    }

    /**
     * @return array<string, mixed>
     */
    private function orderFields(bool $consented = true): array
    {
        $request = $this->request(route: 'frontend.checkout.finish.order');
        $request->setMethod('POST');
        $request->cookies->set('sw-assistant-attribution', $consented ? '1' : '0');
        $this->stack->push($request);
        $order = new CartConvertedEvent(new Cart('test'), ['customFields' => ['existing' => true]], $this->context, new OrderConversionContext());
        $this->subscriber->onOrder($order);
        $this->stack->pop();

        return $order->getConvertedCart()['customFields'];
    }
}
