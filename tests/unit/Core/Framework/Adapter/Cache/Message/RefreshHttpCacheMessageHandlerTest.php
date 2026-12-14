<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Cache\Message;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\Message\RefreshHttpCacheMessage;
use Shopware\Core\Framework\Adapter\Cache\Message\RefreshHttpCacheMessageHandler;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpKernel\HttpCache\StoreInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RefreshHttpCacheMessageHandler::class)]
class RefreshHttpCacheMessageHandlerTest extends TestCase
{
    private HttpKernelInterface&MockObject $kernel;

    private StoreInterface&MockObject $store;

    private CacheInterface&MockObject $cache;

    private RefreshHttpCacheMessageHandler $handler;

    protected function setUp(): void
    {
        $this->kernel = $this->createMock(HttpKernelInterface::class);
        $this->store = $this->createMock(StoreInterface::class);
        $this->cache = $this->createMock(CacheInterface::class);
        $this->handler = new RefreshHttpCacheMessageHandler($this->kernel, $this->store, $this->cache);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('queryBodies')]
    public function testQueryRefreshPreservesTheBodyForTheKernelAndCacheKey(string $content, string $contentType, array $parameters): void
    {
        $request = Request::create('https://shop.example/store-api/search', 'QUERY', $parameters, server: ['CONTENT_TYPE' => $contentType], content: $content);
        $message = RefreshHttpCacheMessage::fromRequest('lock-key', $request, 'session');
        $response = new Response('query result');
        $matchesRequest = static::callback(static fn (Request $request): bool => $request->isMethod('QUERY')
            && $request->getContent() === $content
            && $request->headers->get('Content-Type') === $contentType
            && $request->request->all() === $parameters);

        $this->kernel->expects($this->once())->method('handle')
            ->with($matchesRequest, HttpKernelInterface::MAIN_REQUEST, false)
            ->willReturn($response);
        $this->store->expects($this->once())->method('write')->with($matchesRequest, $response);
        $this->cache->expects($this->once())->method('delete')->with('lock-key');

        ($this->handler)($message);
    }

    public static function queryBodies(): \Generator
    {
        yield 'JSON is parsed by the kernel listener' => ['{"limit":2}', 'application/json', []];
        yield 'form parameters parsed before entering the cache are preserved' => ['limit=2', 'application/x-www-form-urlencoded', ['limit' => '2']];
    }

    public function testInvokeHandlesMessage(): void
    {
        $message = new RefreshHttpCacheMessage(
            'lock-key',
            ['query' => 'value'],
            ['attribute' => 'value'],
            ['cookie' => 'value'],
            ['HTTP_HOST' => 'example.com'],
            ['127.0.0.1'],
            Request::HEADER_FORWARDED
        );

        $response = new Response('test content');

        $this->kernel->expects($this->once())
            ->method('handle')
            ->with(
                static::callback(static function (Request $request): bool {
                    return $request->query->get('query') === 'value'
                        && $request->attributes->get('attribute') === 'value'
                        && $request->cookies->get('cookie') === 'value'
                        && $request->server->get('HTTP_HOST') === 'example.com'
                        && $request->hasSession(true);
                }),
                HttpKernelInterface::MAIN_REQUEST,
                false
            )
            ->willReturn($response);

        $this->store->expects($this->once())
            ->method('write')
            ->with(
                static::isInstanceOf(Request::class),
                static::identicalTo($response)
            );

        $this->cache->expects($this->once())
            ->method('delete')
            ->with('lock-key');

        ($this->handler)($message);
    }

    public function testResponseIsStoredForTheRequestTheKernelDidNotChange(): void
    {
        $message = new RefreshHttpCacheMessage('lock-key', ['_criteria' => 'compressed']);
        $response = new Response();

        $this->kernel->expects($this->once())
            ->method('handle')
            ->willReturnCallback(static function (Request $request) use ($response): Response {
                // like the listener that copies the compressed criteria into the query parameters
                $request->query->set('limit', '2');

                return $response;
            });

        $this->store->expects($this->once())
            ->method('write')
            ->with(
                static::callback(static fn (Request $request): bool => $request->query->all() === ['_criteria' => 'compressed']),
                static::identicalTo($response)
            );

        $this->cache->expects($this->once())->method('delete')->with('lock-key');

        ($this->handler)($message);
    }

    public function testInvokeSetsTrustedProxies(): void
    {
        $originalTrustedIps = Request::getTrustedProxies();
        $originalTrustedHeaders = Request::getTrustedHeaderSet();

        $message = new RefreshHttpCacheMessage(
            'lock-key',
            [],
            [],
            [],
            [],
            ['192.168.1.1', '10.0.0.1'],
            Request::HEADER_X_FORWARDED_FOR
        );

        $this->kernel->expects($this->once())
            ->method('handle')
            ->willReturnCallback(static function (): Response {
                static::assertSame(['192.168.1.1', '10.0.0.1'], Request::getTrustedProxies());
                static::assertSame(Request::HEADER_X_FORWARDED_FOR, Request::getTrustedHeaderSet());

                return new Response();
            });

        $this->store->expects($this->once())->method('write');
        $this->cache->expects($this->once())->method('delete');

        ($this->handler)($message);

        static::assertSame($originalTrustedIps, Request::getTrustedProxies());
        static::assertSame($originalTrustedHeaders, Request::getTrustedHeaderSet());
    }

    public function testInvokeRestoresTrustedProxiesOnException(): void
    {
        $originalTrustedIps = Request::getTrustedProxies();
        $originalTrustedHeaders = Request::getTrustedHeaderSet();

        $message = new RefreshHttpCacheMessage(
            'lock-key',
            [],
            [],
            [],
            [],
            ['192.168.1.1'],
            Request::HEADER_X_FORWARDED_FOR
        );

        $this->kernel->expects($this->once())
            ->method('handle')
            ->willThrowException(new \Exception('Kernel error'));

        $this->store->expects($this->never())->method('write');
        $this->cache->expects($this->never())->method('delete');

        $this->expectExceptionObject(new \Exception('Kernel error'));

        try {
            ($this->handler)($message);
        } finally {
            static::assertSame($originalTrustedIps, Request::getTrustedProxies());
            static::assertSame($originalTrustedHeaders, Request::getTrustedHeaderSet());
        }
    }

    public function testInvokeCreatesRequestWithSession(): void
    {
        $message = new RefreshHttpCacheMessage('lock-key');
        $response = new Response();

        $this->kernel->expects($this->once())
            ->method('handle')
            ->with(
                static::callback(static function (Request $request): bool {
                    return $request->hasSession(true)
                        && $request->getSession() instanceof Session;
                }),
                HttpKernelInterface::MAIN_REQUEST,
                false
            )
            ->willReturn($response);

        $this->store->expects($this->once())->method('write');
        $this->cache->expects($this->once())->method('delete')->with('lock-key');

        ($this->handler)($message);
    }
}
