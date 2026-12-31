<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Framework\AffiliateTracking;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\SalesChannel\OrderService;
use Shopware\Core\Framework\Adapter\Cache\Event\HttpCacheKeyEvent;
use Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheKeyGenerator;
use Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheVariantHeaders;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\KernelListenerPriorities;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Storefront\Framework\AffiliateTracking\AffiliateTrackingListener;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AffiliateTrackingListener::class)]
class AffiliateTrackingListenerTest extends TestCase
{
    public function testSubscribedEvents(): void
    {
        static::assertSame([
            HttpCacheKeyEvent::class => 'disableCacheForAffiliateTracking',
            KernelEvents::CONTROLLER => [
                ['checkAffiliateTracking', KernelListenerPriorities::KERNEL_CONTROLLER_EVENT_SCOPE_VALIDATE_POST],
            ],
        ], AffiliateTrackingListener::getSubscribedEvents());
    }

    #[DisabledFeatures(['v6.8.0.0', 'CACHE_REWORK'])]
    public function testTrackingCodesBypassCacheWithoutTheNewCachingBehavior(): void
    {
        $listener = new AffiliateTrackingListener();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($listener);
        $generator = new HttpCacheKeyGenerator('test', $dispatcher, [OrderService::AFFILIATE_CODE_KEY, OrderService::CAMPAIGN_CODE_KEY], new HttpCacheVariantHeaders(new ExtensionDispatcher($dispatcher)));
        $request = new Request(query: [OrderService::AFFILIATE_CODE_KEY => 'affiliate']);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [StorefrontRouteScope::ID]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $trackedKey = $generator->generate($request);
        $plainKey = $generator->generate(new Request());

        static::assertSame($plainKey->key, $trackedKey->key);
        static::assertTrue($plainKey->isCacheable);
        static::assertFalse($trackedKey->isCacheable);

        $listener->checkAffiliateTracking($this->createControllerEvent($request));

        static::assertTrue($request->attributes->getBoolean(PlatformRequest::ATTRIBUTE_NO_STORE));
        static::assertSame('affiliate', $request->getSession()->get(OrderService::AFFILIATE_CODE_KEY));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testCacheReworkMakesTrackedPagesCacheableAndStoresCodesFromTheCartWidget(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new AffiliateTrackingListener());
        $generator = new HttpCacheKeyGenerator('test', $dispatcher, [OrderService::AFFILIATE_CODE_KEY, OrderService::CAMPAIGN_CODE_KEY], new HttpCacheVariantHeaders(new ExtensionDispatcher($dispatcher)));
        $codes = [OrderService::AFFILIATE_CODE_KEY => 'affiliate', OrderService::CAMPAIGN_CODE_KEY => 'campaign'];
        $trackedRequest = Request::create('/category', parameters: $codes);

        $trackedKey = $generator->generate($trackedRequest);

        static::assertSame($generator->generate(Request::create('/category'))->key, $trackedKey->key);
        static::assertTrue($trackedKey->isCacheable);

        $widgetRequest = Request::create('/widgets/checkout/info', parameters: $codes);
        $widgetRequest->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [StorefrontRouteScope::ID]);
        $widgetRequest->setSession(new Session(new MockArraySessionStorage()));

        $dispatcher->dispatch($this->createControllerEvent($widgetRequest), KernelEvents::CONTROLLER);

        static::assertFalse($widgetRequest->attributes->has(PlatformRequest::ATTRIBUTE_NO_STORE));
        static::assertSame($codes, $widgetRequest->getSession()->all());
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, string|null> $expectedSession
     */
    #[DataProvider('queryProvider')]
    public function testStoresValidTrackingCodesInSession(array $query, array $expectedSession): void
    {
        $request = new Request(query: $query);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [StorefrontRouteScope::ID]);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->getSession()->set(OrderService::CAMPAIGN_CODE_KEY, 'existing-campaign');

        (new AffiliateTrackingListener())->checkAffiliateTracking($this->createControllerEvent($request));

        static::assertSame($expectedSession, [
            OrderService::AFFILIATE_CODE_KEY => $request->getSession()->get(OrderService::AFFILIATE_CODE_KEY),
            OrderService::CAMPAIGN_CODE_KEY => $request->getSession()->get(OrderService::CAMPAIGN_CODE_KEY),
        ]);
        static::assertFalse($request->attributes->has(PlatformRequest::ATTRIBUTE_NO_STORE));
    }

    public static function queryProvider(): \Generator
    {
        yield 'both codes' => [
            'query' => ['affiliateCode' => 'affiliate', 'campaignCode' => 'campaign'],
            'expectedSession' => ['affiliateCode' => 'affiliate', 'campaignCode' => 'campaign'],
        ];

        yield 'only affiliate code keeps the existing campaign code' => [
            'query' => ['affiliateCode' => 'affiliate'],
            'expectedSession' => ['affiliateCode' => 'affiliate', 'campaignCode' => 'existing-campaign'],
        ];

        yield 'no tracking codes' => [
            'query' => ['foo' => 'bar'],
            'expectedSession' => ['affiliateCode' => null, 'campaignCode' => 'existing-campaign'],
        ];

        yield 'empty code' => [
            'query' => ['affiliateCode' => ''],
            'expectedSession' => ['affiliateCode' => null, 'campaignCode' => 'existing-campaign'],
        ];

        yield 'array code' => [
            'query' => ['affiliateCode' => ['affiliate']],
            'expectedSession' => ['affiliateCode' => null, 'campaignCode' => 'existing-campaign'],
        ];

        yield 'code longer than the database column' => [
            'query' => ['affiliateCode' => str_repeat('a', 256), 'campaignCode' => str_repeat('c', 255)],
            'expectedSession' => ['affiliateCode' => null, 'campaignCode' => str_repeat('c', 255)],
        ];
    }

    public function testDoesNotStoreTrackingCodesOutsideStorefrontScope(): void
    {
        $request = new Request(query: ['affiliateCode' => 'affiliate']);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [StoreApiRouteScope::ID]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        (new AffiliateTrackingListener())->checkAffiliateTracking($this->createControllerEvent($request));

        static::assertFalse($request->getSession()->has(OrderService::AFFILIATE_CODE_KEY));
    }

    public function testIgnoresRequestWithoutSession(): void
    {
        $request = new Request(query: ['affiliateCode' => 'affiliate']);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [StorefrontRouteScope::ID]);

        (new AffiliateTrackingListener())->checkAffiliateTracking($this->createControllerEvent($request));

        static::assertFalse($request->hasSession(true));
    }

    private function createControllerEvent(Request $request): ControllerEvent
    {
        return new ControllerEvent(
            static::createStub(HttpKernelInterface::class),
            static fn (): null => null,
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );
    }
}
