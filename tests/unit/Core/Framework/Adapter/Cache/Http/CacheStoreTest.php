<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Cache\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\CacheCompressor;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Adapter\Cache\Http\CacheKey;
use Shopware\Core\Framework\Adapter\Cache\Http\CacheStateValidator;
use Shopware\Core\Framework\Adapter\Cache\Http\CacheStore;
use Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheKeyGenerator;
use Shopware\Core\Framework\Adapter\Cache\Message\RefreshHttpCacheMessage;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\MaintenanceModeResolver;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\MessageBus\CollectingMessageBus;
use Shopware\Tests\Unit\Core\Framework\Adapter\Cache\Message\RefreshHttpCacheMessageTest;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CacheStore::class)]
class CacheStoreTest extends TestCase
{
    #[DisabledFeatures(['v6.8.0.0', 'PERFORMANCE_TWEAKS', 'CACHE_REWORK'])]
    public function testGuestResponseClearingCookiesIsNotStoredUnderCustomerHash(): void
    {
        $request = Request::create('https://domain.com/_esi/global/header', cookies: [
            HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE => 'customer-hash',
            HttpCacheKeyGenerator::SYSTEM_STATE_COOKIE => 'logged-in',
        ]);
        $response = new Response('guest header');
        $response->setSharedMaxAge(300);
        $response->headers->clearCookie(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE);
        $response->headers->clearCookie(HttpCacheKeyGenerator::SYSTEM_STATE_COOKIE);

        $maintenanceResolver = static::createStub(MaintenanceModeResolver::class);
        $maintenanceResolver->method('shouldBeCached')->willReturn(true);

        $store = new CacheStore(
            new TagAwareAdapter(new ArrayAdapter()),
            new CacheStateValidator(['logged-in', 'cart-filled']),
            new EventDispatcher(),
            new HttpCacheKeyGenerator('test', new EventDispatcher(), []),
            $maintenanceResolver,
            [],
            static::createStub(CacheTagCollector::class),
            false,
            new CollectingMessageBus(),
            new NativeClock()
        );

        $store->write($request, $response);

        static::assertNull($store->lookup($request));
        static::assertSame(
            'guest header',
            $store->lookup(Request::create('https://domain.com/_esi/global/header'))?->getContent()
        );
    }

    public function testGetLock(): void
    {
        $request = new Request();

        $clock = new MockClock('2025-06-13 12:00:00');
        $cache = new TagAwareAdapter(new ArrayAdapter(clock: $clock));

        $store = new CacheStore(
            $cache,
            static::createStub(CacheStateValidator::class),
            new EventDispatcher(),
            new HttpCacheKeyGenerator('test', new EventDispatcher(), []),
            static::createStub(MaintenanceModeResolver::class),
            [],
            static::createStub(CacheTagCollector::class),
            false,
            new CollectingMessageBus(),
            $clock
        );

        static::assertTrue($store->lock($request));
        static::assertTrue($store->isLocked($request));
        static::assertIsString($store->lock($request), 'A held lock must not be acquired twice');

        $clock->sleep(2);
        static::assertTrue($store->isLocked($request));

        $clock->sleep(1);
        static::assertFalse($store->isLocked($request), 'The lock must expire three seconds after it was acquired');
    }

    #[DisabledFeatures(['v6.8.0.0', 'PERFORMANCE_TWEAKS', 'CACHE_REWORK'])]
    public function testWriteDoesNotWriteCacheIfCacheStateIsInvalid(): void
    {
        $request = new Request();
        $response = new Response();

        $cache = $this->createMock(TagAwareAdapter::class);
        $cache->expects($this->never())->method('save');

        $stateValidator = $this->createMock(CacheStateValidator::class);
        $stateValidator->expects($this->once())->method('isValid')->with($request)->willReturn(false);

        $store = new CacheStore(
            $cache,
            $stateValidator,
            new EventDispatcher(),
            new HttpCacheKeyGenerator('test', new EventDispatcher(), []),
            static::createStub(MaintenanceModeResolver::class),
            [],
            static::createStub(CacheTagCollector::class),
            false,
            new CollectingMessageBus(),
            new NativeClock()
        );

        $store->write($request, $response);
    }

    public function testWriteDoesNotWriteCacheIfCachingIsDisabledByCacheKeyEvent(): void
    {
        $request = new Request();
        $response = new Response();

        $cache = $this->createMock(TagAwareAdapter::class);
        $cache->expects($this->never())->method('save');

        $keyGenerator = $this->createMock(HttpCacheKeyGenerator::class);
        $keyGenerator->expects($this->once())
            ->method('generate')
            ->with($request, $response)
            ->willReturn(new CacheKey('foo', false));

        $store = new CacheStore(
            $cache,
            static::createStub(CacheStateValidator::class),
            new EventDispatcher(),
            $keyGenerator,
            static::createStub(MaintenanceModeResolver::class),
            [],
            static::createStub(CacheTagCollector::class),
            false,
            new CollectingMessageBus(),
            new NativeClock()
        );

        $store->write($request, $response);
    }

    #[DisabledFeatures(['v6.8.0.0', 'PERFORMANCE_TWEAKS', 'CACHE_REWORK'])]
    public function testWriteWithSoftPurgeEnabledDeprecated(): void
    {
        $request = new Request();
        $response = new Response();
        $response->headers->set('date', date('Y-m-d H:i:s'));

        $cache = new TagAwareAdapter(new ArrayAdapter());

        $stateValidator = $this->createMock(CacheStateValidator::class);
        $stateValidator->expects($this->once())->method('isValid')->willReturn(true);

        $collector = $this->createMock(CacheTagCollector::class);
        $collector->expects($this->once())->method('get')->willReturn(['tag1', 'tag2']);

        $maintenanceResolver = $this->createMock(MaintenanceModeResolver::class);
        $maintenanceResolver->expects($this->once())->method('isMaintenanceRequest')->willReturn(false);

        $store = new CacheStore(
            $cache,
            $stateValidator,
            new EventDispatcher(),
            new HttpCacheKeyGenerator('test', new EventDispatcher(), []),
            $maintenanceResolver,
            [],
            $collector,
            true,
            new CollectingMessageBus(),
            new NativeClock()
        );

        $key = $store->write($request, $response);

        static::assertIsString($key);

        // Verify the cache item was stored correctly
        $cacheItem = $cache->getItem($key);
        static::assertTrue($cacheItem->isHit());

        $cacheData = CacheCompressor::uncompress($cacheItem);
        static::assertIsArray($cacheData);
        static::assertArrayHasKey('response', $cacheData);
        static::assertArrayHasKey('tags', $cacheData);
        static::assertIsArray($cacheData['tags']);
        static::assertSame(['tag1', 'tag2'], $cacheData['tags']);
    }

    public function testWriteWithSoftPurgeEnabled(): void
    {
        $request = new Request();
        $response = new Response();
        $response->headers->set('date', date('Y-m-d H:i:s'));

        $cache = new TagAwareAdapter(new ArrayAdapter());

        $stateValidator = $this->createMock(CacheStateValidator::class);
        $stateValidator->expects($this->never())->method('isValid');

        $collector = $this->createMock(CacheTagCollector::class);
        $collector->expects($this->once())->method('get')->willReturn(['tag1', 'tag2']);

        $maintenanceResolver = $this->createMock(MaintenanceModeResolver::class);
        $maintenanceResolver->expects($this->once())->method('isMaintenanceRequest')->willReturn(false);

        $store = new CacheStore(
            $cache,
            $stateValidator,
            new EventDispatcher(),
            new HttpCacheKeyGenerator('test', new EventDispatcher(), []),
            $maintenanceResolver,
            [],
            $collector,
            true,
            new CollectingMessageBus(),
            new NativeClock()
        );

        $key = $store->write($request, $response);

        static::assertIsString($key);

        // Verify the cache item was stored correctly
        $cacheItem = $cache->getItem($key);
        static::assertTrue($cacheItem->isHit());

        $cacheData = CacheCompressor::uncompress($cacheItem);
        static::assertIsArray($cacheData);
        static::assertArrayHasKey('response', $cacheData);
        static::assertArrayHasKey('tags', $cacheData);
        static::assertIsArray($cacheData['tags']);
        static::assertSame(['tag1', 'tag2'], $cacheData['tags']);
    }

    #[DisabledFeatures(['v6.8.0.0', 'PERFORMANCE_TWEAKS', 'CACHE_REWORK'])]
    public function testWriteWithSoftPurgeDisabledDeprecated(): void
    {
        $request = new Request();
        $response = new Response();
        $response->headers->set('date', date('Y-m-d H:i:s'));

        $cache = new TagAwareAdapter(new ArrayAdapter());

        $stateValidator = $this->createMock(CacheStateValidator::class);
        $stateValidator->expects($this->once())->method('isValid')->willReturn(true);

        $collector = $this->createMock(CacheTagCollector::class);
        $collector->expects($this->once())->method('get')->willReturn(['tag1', 'tag2']);

        $maintenanceResolver = $this->createMock(MaintenanceModeResolver::class);
        $maintenanceResolver->expects($this->once())->method('isMaintenanceRequest')->willReturn(false);

        $store = new CacheStore(
            $cache,
            $stateValidator,
            new EventDispatcher(),
            new HttpCacheKeyGenerator('test', new EventDispatcher(), []),
            $maintenanceResolver,
            [],
            $collector,
            false,
            new CollectingMessageBus(),
            new NativeClock()
        );

        $key = $store->write($request, $response);

        static::assertIsString($key);

        // Verify the cache item was stored correctly
        $cacheItem = $cache->getItem($key);
        static::assertTrue($cacheItem->isHit());

        $cacheData = CacheCompressor::uncompress($cacheItem);
        static::assertInstanceOf(Response::class, $cacheData);
    }

    public function testWriteWithSoftPurgeDisabled(): void
    {
        $request = new Request();
        $response = new Response();
        $response->headers->set('date', date('Y-m-d H:i:s'));
        $response->setSharedMaxAge(7200);

        $clock = new MockClock('2099-06-13 12:00:00');
        $cache = new TagAwareAdapter(new ArrayAdapter(clock: $clock));

        $stateValidator = $this->createMock(CacheStateValidator::class);
        $stateValidator->expects($this->never())->method('isValid');

        $collector = $this->createMock(CacheTagCollector::class);
        $collector->expects($this->once())->method('get')->willReturn(['tag1', 'tag2']);

        $maintenanceResolver = $this->createMock(MaintenanceModeResolver::class);
        $maintenanceResolver->expects($this->once())->method('isMaintenanceRequest')->willReturn(false);

        $store = new CacheStore(
            $cache,
            $stateValidator,
            new EventDispatcher(),
            new HttpCacheKeyGenerator('test', new EventDispatcher(), []),
            $maintenanceResolver,
            [],
            $collector,
            false,
            new CollectingMessageBus(),
            $clock
        );

        $key = $store->write($request, $response);

        static::assertIsString($key);

        // Verify the cache item was stored correctly
        $cacheItem = $cache->getItem($key);
        static::assertTrue($cacheItem->isHit());

        $cacheData = CacheCompressor::uncompress($cacheItem);
        static::assertInstanceOf(Response::class, $cacheData);

        $clock->sleep(7199);
        static::assertTrue($cache->hasItem($key));

        $clock->sleep(1);
        static::assertFalse($cache->hasItem($key), 'The entry must expire after the shared max age');
    }

    #[DisabledFeatures(['v6.8.0.0', 'PERFORMANCE_TWEAKS', 'CACHE_REWORK'])]
    public function testLookupWithSoftPurgeAndStaleCacheDeprecated(): void
    {
        $request = new Request();
        $response = new Response();
        $response->headers->set('date', date('Y-m-d H:i:s', time() - 3600)); // 1 hour ago

        $cache = new TagAwareAdapter(new ArrayAdapter());

        // Pre-populate cache with response data and invalidation timestamp
        $keyGenerator = new HttpCacheKeyGenerator('test', new EventDispatcher(), []);
        $cacheKey = $keyGenerator->generate($request)->key;

        $cacheItem = $cache->getItem($cacheKey);
        $cacheItem = CacheCompressor::compress($cacheItem, ['response' => $response, 'tags' => ['tag1']]);
        $cache->save($cacheItem);

        // Add invalidation timestamp that's newer than the response (making it stale)
        $invalidationKey = 'http_invalidation_tag1_timestamp';
        $invalidationItem = $cache->getItem($invalidationKey);
        $invalidationItem->set(time() - 1800); // 30 minutes ago, newer than response
        $cache->save($invalidationItem);

        $stateValidator = $this->createMock(CacheStateValidator::class);
        $stateValidator->expects($this->atLeastOnce())->method('isValid')->willReturn(true);

        $maintenanceResolver = $this->createMock(MaintenanceModeResolver::class);
        $maintenanceResolver->expects($this->once())->method('shouldBeCached')->willReturn(true);

        $bus = new CollectingMessageBus();

        $store = new CacheStore(
            $cache,
            $stateValidator,
            new EventDispatcher(),
            $keyGenerator,
            $maintenanceResolver,
            [],
            static::createStub(CacheTagCollector::class),
            true,
            $bus,
            new NativeClock()
        );

        $result = $store->lookup($request);

        static::assertInstanceOf(Response::class, $result);

        static::assertCount(1, $bus->getMessages());
    }

    public function testSoftPurgeStopsServingStaleResponsesAtTheRevalidationLimit(): void
    {
        $clock = new MockClock('2026-01-01 12:00:00 UTC');
        $cache = new TagAwareAdapter(new ArrayAdapter(clock: $clock));
        $bus = new CollectingMessageBus();
        $dispatcher = new EventDispatcher();
        $maintenanceResolver = static::createStub(MaintenanceModeResolver::class);
        $maintenanceResolver->method('shouldBeCached')->willReturn(true);
        $collector = static::createStub(CacheTagCollector::class);
        $collector->method('get')->willReturn(['product']);
        $store = new CacheStore(
            $cache,
            null,
            $dispatcher,
            new HttpCacheKeyGenerator('test', $dispatcher, []),
            $maintenanceResolver,
            [],
            $collector,
            true,
            $bus,
            $clock
        );

        $request = Request::create('https://shop.example/product');
        $response = new Response('old price');
        $response->setDate($clock->now());
        $response->setSharedMaxAge(7200);
        $response->headers->addCacheControlDirective('stale-while-revalidate', '60');
        $store->write($request, $response);
        $cache->save($cache->getItem('http_invalidation_product_timestamp')->set($clock->now()->getTimestamp()));

        $clock->sleep(59);
        static::assertSame('old price', $store->lookup($request)?->getContent());
        static::assertCount(1, $bus->getMessages());

        $clock->sleep(1);
        static::assertNull($store->lookup($request));

        $clock->sleep(65);
        static::assertNull($store->lookup($request));
    }

    /**
     * Only checks that the refresh message is built from the request. What it keeps and drops is covered here:
     *
     * @see RefreshHttpCacheMessageTest
     */
    public function testLookupWithSoftPurgeAndStaleCache(): void
    {
        $leakedValue = 'leaked-environment-value';
        $request = new Request(
            cookies: [PlatformRequest::FALLBACK_SESSION_NAME => $leakedValue],
            server: ['HTTP_HOST' => 'shop.example', 'REQUEST_URI' => '/detail/1', 'DATABASE_URL' => $leakedValue],
        );
        $response = new Response();
        $response->headers->set('date', date('Y-m-d H:i:s', time() - 3600)); // 1 hour ago

        $cache = new TagAwareAdapter(new ArrayAdapter());

        // Pre-populate cache with response data and invalidation timestamp
        $keyGenerator = new HttpCacheKeyGenerator('test', new EventDispatcher(), []);
        $cacheKey = $keyGenerator->generate($request)->key;

        $cacheItem = $cache->getItem($cacheKey);
        $cacheItem = CacheCompressor::compress($cacheItem, ['response' => $response, 'tags' => ['tag1']]);
        $cache->save($cacheItem);

        // Add invalidation timestamp that's newer than the response (making it stale)
        $invalidationKey = 'http_invalidation_tag1_timestamp';
        $invalidationItem = $cache->getItem($invalidationKey);
        $invalidationItem->set(time() - 1800); // 30 minutes ago, newer than response
        $cache->save($invalidationItem);

        $stateValidator = $this->createMock(CacheStateValidator::class);
        $stateValidator->expects($this->never())->method('isValid');

        $maintenanceResolver = $this->createMock(MaintenanceModeResolver::class);
        $maintenanceResolver->expects($this->once())->method('shouldBeCached')->willReturn(true);

        $bus = new CollectingMessageBus();

        $store = new CacheStore(
            $cache,
            $stateValidator,
            new EventDispatcher(),
            $keyGenerator,
            $maintenanceResolver,
            [],
            static::createStub(CacheTagCollector::class),
            true,
            $bus,
            new NativeClock()
        );

        $result = $store->lookup($request);

        static::assertInstanceOf(Response::class, $result);

        $messages = $bus->getMessages();
        static::assertCount(1, $messages);

        $message = $messages[0]->getMessage();
        static::assertInstanceOf(RefreshHttpCacheMessage::class, $message);
        static::assertSame(['HTTP_HOST' => 'shop.example', 'REQUEST_URI' => '/detail/1'], $message->server);
        static::assertStringNotContainsString($leakedValue, serialize($message));
    }

    #[DisabledFeatures(['v6.8.0.0', 'PERFORMANCE_TWEAKS', 'CACHE_REWORK'])]
    public function testLookupWithSoftPurgeAndFreshCacheDeprecated(): void
    {
        $request = new Request();
        $response = new Response();
        $response->headers->set('date', date('Y-m-d H:i:s'));

        $cache = new TagAwareAdapter(new ArrayAdapter());

        // Pre-populate cache with response data and invalidation timestamp
        $keyGenerator = new HttpCacheKeyGenerator('test', new EventDispatcher(), []);
        $cacheKey = $keyGenerator->generate($request)->key;

        $cacheItem = $cache->getItem($cacheKey);
        $cacheItem = CacheCompressor::compress($cacheItem, ['response' => $response, 'tags' => ['tag1']]);
        $cache->save($cacheItem);

        // Add invalidation timestamp that's older than the response (making it fresh)
        $invalidationKey = 'http_invalidation_tag1_timestamp';
        $invalidationItem = $cache->getItem($invalidationKey);
        $invalidationItem->set(time() - 3600); // 1 hour ago, older than response
        $cache->save($invalidationItem);

        $stateValidator = $this->createMock(CacheStateValidator::class);
        $stateValidator->expects($this->once())->method('isValid')->willReturn(true);

        $maintenanceResolver = $this->createMock(MaintenanceModeResolver::class);
        $maintenanceResolver->expects($this->once())->method('shouldBeCached')->willReturn(true);

        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects($this->never())->method('handle');

        $bus = new CollectingMessageBus();
        $store = new CacheStore(
            $cache,
            $stateValidator,
            new EventDispatcher(),
            $keyGenerator,
            $maintenanceResolver,
            [],
            static::createStub(CacheTagCollector::class),
            true,
            $bus,
            new NativeClock()
        );

        $result = $store->lookup($request);

        static::assertInstanceOf(Response::class, $result);

        static::assertCount(0, $bus->getMessages());
    }

    public function testLookupWithSoftPurgeAndFreshCache(): void
    {
        $request = new Request();
        $response = new Response();
        $response->headers->set('date', date('Y-m-d H:i:s'));

        $cache = new TagAwareAdapter(new ArrayAdapter());

        // Pre-populate cache with response data and invalidation timestamp
        $keyGenerator = new HttpCacheKeyGenerator('test', new EventDispatcher(), []);
        $cacheKey = $keyGenerator->generate($request)->key;

        $cacheItem = $cache->getItem($cacheKey);
        $cacheItem = CacheCompressor::compress($cacheItem, ['response' => $response, 'tags' => ['tag1']]);
        $cache->save($cacheItem);

        // Add invalidation timestamp that's older than the response (making it fresh)
        $invalidationKey = 'http_invalidation_tag1_timestamp';
        $invalidationItem = $cache->getItem($invalidationKey);
        $invalidationItem->set(time() - 3600); // 1 hour ago, older than response
        $cache->save($invalidationItem);

        $stateValidator = $this->createMock(CacheStateValidator::class);
        $stateValidator->expects($this->never())->method('isValid');

        $maintenanceResolver = $this->createMock(MaintenanceModeResolver::class);
        $maintenanceResolver->expects($this->once())->method('shouldBeCached')->willReturn(true);

        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects($this->never())->method('handle');

        $bus = new CollectingMessageBus();
        $store = new CacheStore(
            $cache,
            $stateValidator,
            new EventDispatcher(),
            $keyGenerator,
            $maintenanceResolver,
            [],
            static::createStub(CacheTagCollector::class),
            true,
            $bus,
            new NativeClock()
        );

        $result = $store->lookup($request);

        static::assertInstanceOf(Response::class, $result);

        static::assertCount(0, $bus->getMessages());
    }

    public function testLookupCachingIsDisabledByCacheKeyEvent(): void
    {
        $request = new Request();
        $response = new Response();
        $response->headers->set('date', date('Y-m-d H:i:s'));

        $cache = $this->createMock(TagAwareAdapter::class);
        $cache->expects($this->never())->method('getItem');

        $keyGenerator = $this->createMock(HttpCacheKeyGenerator::class);
        $keyGenerator->expects($this->once())
            ->method('generate')
            ->with($request)
            ->willReturn(new CacheKey('foo', false));

        $stateValidator = $this->createMock(CacheStateValidator::class);
        $stateValidator->expects($this->never())->method('isValid');

        $maintenanceResolver = $this->createMock(MaintenanceModeResolver::class);
        $maintenanceResolver->expects($this->once())->method('shouldBeCached')->willReturn(true);

        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects($this->never())->method('handle');

        $bus = new CollectingMessageBus();
        $store = new CacheStore(
            $cache,
            $stateValidator,
            new EventDispatcher(),
            $keyGenerator,
            $maintenanceResolver,
            [],
            static::createStub(CacheTagCollector::class),
            true,
            $bus,
            new NativeClock()
        );

        static::assertNull($store->lookup($request));
    }
}
