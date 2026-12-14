<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Adapter\Cache\Http\CacheStateValidator;
use Shopware\Core\Framework\Adapter\Cache\Http\CacheStore;
use Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheKeyGenerator;
use Shopware\Core\Framework\Adapter\Kernel\HttpCacheKernel;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\MaintenanceModeResolver;
use Shopware\Core\Test\Stub\MessageBus\CollectingMessageBus;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpCache\Esi;
use Symfony\Component\HttpKernel\HttpCache\StoreInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(HttpCacheKernel::class)]
class QueryHttpCacheKernelTest extends TestCase
{
    private TagAwareAdapter $cache;

    protected function setUp(): void
    {
        $this->cache = new TagAwareAdapter(new ArrayAdapter());
    }

    public function testQueryResponsesAreCachedWithoutSharingBodiesOrMethods(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects($this->exactly(4))->method('handle')->willReturnCallback(static function (Request $request): Response {
            $response = new Response($request->getMethod() . ':' . $request->getContent());
            $response->setSharedMaxAge(300);

            return $response;
        });
        $cacheKernel = $this->createCacheKernel($kernel);

        static::assertSame('QUERY:{"limit":2}', $cacheKernel->handle(Request::create('https://shop.example/search', 'QUERY', content: '{"limit":2}'))->getContent());
        static::assertSame('QUERY:{"limit":2}', $cacheKernel->handle(Request::create('https://shop.example/search', 'QUERY', content: '{"limit":2}'))->getContent());
        static::assertSame('QUERY:{"limit":3}', $cacheKernel->handle(Request::create('https://shop.example/search', 'QUERY', content: '{"limit":3}'))->getContent());
        static::assertSame('GET:', $cacheKernel->handle(Request::create('https://shop.example/search'))->getContent());
        static::assertSame('QUERY:', $cacheKernel->handle(Request::create('https://shop.example/search', 'QUERY'))->getContent());
    }

    public function testQueryCacheEntriesAreInvalidatedByTheirTags(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects($this->exactly(2))->method('handle')->willReturnCallback(static function (): Response {
            $response = new Response('query result');
            $response->setSharedMaxAge(300);

            return $response;
        });
        $cacheKernel = $this->createCacheKernel($kernel);
        $request = Request::create('https://shop.example/search', 'QUERY', content: '{"limit":2}');

        static::assertSame('query result', $cacheKernel->handle(clone $request)->getContent());
        static::assertSame('query result', $cacheKernel->handle(clone $request)->getContent());

        $this->cache->invalidateTags(['product-test']);

        static::assertSame('query result', $cacheKernel->handle(clone $request)->getContent());
    }

    public function testStaleQueryRevalidationPreservesTheMethodAndBody(): void
    {
        $content = '{"limit":2}';
        $calls = 0;
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects($this->exactly(2))->method('handle')->willReturnCallback(static function (Request $request) use (&$calls, $content): Response {
            static::assertSame('QUERY', $request->getMethod());
            static::assertSame($content, $request->getContent());

            if (++$calls === 2) {
                static::assertSame('"query-result"', $request->headers->get('If-None-Match'));

                return new Response(status: Response::HTTP_NOT_MODIFIED);
            }

            $response = new Response('query result');
            $response->setSharedMaxAge(60);
            $response->setDate(new \DateTimeImmutable('-2 minutes'));
            $response->setEtag('query-result');

            return $response;
        });
        $cacheKernel = $this->createCacheKernel($kernel);
        $request = Request::create('https://shop.example/search', 'QUERY', content: $content);

        static::assertSame('query result', $cacheKernel->handle(clone $request)->getContent());
        static::assertSame('query result', $cacheKernel->handle(clone $request)->getContent());
    }

    #[DataProvider('externalProxyMethods')]
    public function testExternalProxyOnlyDisablesQueryCaching(string $method, bool $cacheable): void
    {
        $response = new Response('result');
        $response->setSharedMaxAge(300);
        $kernel = static::createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturn($response);
        $store = $this->createMock(StoreInterface::class);
        $store->expects($this->once())->method('write');
        $store->expects($this->never())->method('lookup');
        $cacheKernel = new HttpCacheKernel($kernel, $store, new Esi(), [], new EventDispatcher(), true);

        $result = $cacheKernel->handle(Request::create('https://shop.example/search', $method));

        static::assertSame($cacheable, $result->isCacheable());
        if (!$cacheable) {
            static::assertSame('no-store, private', $result->headers->get('Cache-Control'));
        }
    }

    public static function externalProxyMethods(): \Generator
    {
        yield 'QUERY is never cached by the external proxy' => [Request::METHOD_QUERY, false];
        yield 'GET keeps its existing cache policy' => [Request::METHOD_GET, true];
    }

    private function createCacheKernel(HttpKernelInterface $kernel): HttpCacheKernel
    {
        $dispatcher = new EventDispatcher();
        $collector = static::createStub(CacheTagCollector::class);
        $collector->method('get')->willReturn(['product-test']);
        $store = new CacheStore(
            $this->cache,
            new CacheStateValidator([]),
            $dispatcher,
            new HttpCacheKeyGenerator('test', $dispatcher, []),
            new MaintenanceModeResolver($dispatcher),
            [],
            $collector,
            false,
            new CollectingMessageBus(),
            new NativeClock(),
        );

        return new HttpCacheKernel($kernel, $store, new Esi(), [], $dispatcher, false);
    }
}
