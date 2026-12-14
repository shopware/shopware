<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Kernel\EsiDecoration;
use Shopware\Core\Framework\Adapter\Kernel\HttpCacheKernel;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpCache\StoreInterface;
use Symfony\Component\HttpKernel\HttpCache\SurrogateInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(HttpCacheKernel::class)]
class HttpCacheKernelTest extends TestCase
{
    private HttpCacheKernelTestInnerKernel $innerKernel;

    private HttpCacheKernelTestInMemoryStore $store;

    protected function setUp(): void
    {
        $this->innerKernel = new HttpCacheKernelTestInnerKernel();
        $this->store = new HttpCacheKernelTestInMemoryStore();
    }

    #[TestDox('Returns the store it was built with')]
    public function testReturnsTheStoreItWasBuiltWith(): void
    {
        $store = static::createStub(StoreInterface::class);

        static::assertSame($store, $this->createKernel($store)->getStore());
    }

    #[TestDox('Releases its store when it is no longer used')]
    public function testReleasesItsStoreWhenItIsNoLongerUsed(): void
    {
        $store = static::createStub(StoreInterface::class);
        $reference = \WeakReference::create($store);

        $kernel = $this->createKernel($store);
        unset($kernel, $store);

        static::assertNull($reference->get(), 'the shutdown function of the HTTP cache must not keep the store alive');
    }

    public function testServesVisitorRequestsFromTheCache(): void
    {
        $cache = $this->createCacheKernel();

        $cache->handle(Request::create('/'));
        $response = $cache->handle(Request::create('/'));

        static::assertSame('page header footer', $response->getContent());
        static::assertSame(['/', '/_esi/header', '/_esi/footer'], $this->innerKernel->rendered, 'the second request is served from the cache');
    }

    public function testRendersAProbeRequestWithoutReadingTheCache(): void
    {
        $cache = $this->createCacheKernel();

        $cache->handle(Request::create('/'));
        $this->innerKernel->rendered = [];
        $this->store->lookedUp = [];

        $response = $cache->handle($this->createProbeRequest('/'));

        static::assertSame('page header footer', $response->getContent());
        static::assertSame(['/'], $this->innerKernel->rendered, 'the probe renders the page although it is cached, with the fragments inline');
        static::assertSame([], $this->store->lookedUp);
    }

    public function testDoesNotStoreWhatAProbeRequestRendered(): void
    {
        $cache = $this->createCacheKernel();

        $cache->handle($this->createProbeRequest('/'));
        static::assertSame([], $this->store->written);

        $this->innerKernel->rendered = [];
        $response = $cache->handle(Request::create('/'));

        static::assertSame('page header footer', $response->getContent());
        static::assertSame(['/', '/_esi/header', '/_esi/footer'], $this->innerKernel->rendered, 'the visitor request after the probe is a cache miss');
    }

    public function testKeepsAProbeRequestAwayFromTheCacheBehindAReverseProxy(): void
    {
        $cache = $this->createCacheKernel(externalReverseProxyEnabled: true);

        $response = $cache->handle($this->createProbeRequest('/'));

        static::assertSame('page header footer', $response->getContent());
        static::assertSame(['/'], $this->innerKernel->rendered);
        static::assertSame([], $this->store->lookedUp);
        static::assertSame([], $this->store->written, 'the reverse proxy branch must not write cache tags for a probe');
    }

    private function createProbeRequest(string $uri): Request
    {
        $request = Request::create($uri);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SYSTEM_CHECK_PROBE, true);

        return $request;
    }

    private function createCacheKernel(bool $externalReverseProxyEnabled = false): HttpCacheKernel
    {
        return new HttpCacheKernel(
            $this->innerKernel,
            $this->store,
            new EsiDecoration(),
            [],
            new EventDispatcher(),
            $externalReverseProxyEnabled,
        );
    }

    private function createKernel(StoreInterface $store): HttpCacheKernel
    {
        return new HttpCacheKernel(
            static::createStub(HttpKernelInterface::class),
            $store,
            static::createStub(SurrogateInterface::class),
            [],
            static::createStub(EventDispatcherInterface::class),
            false,
        );
    }
}

/**
 * @internal
 *
 * Renders a page with a header and a footer fragment. Like the storefront, it emits ESI tags only when the
 * request announces a surrogate capability, which Symfony's HttpCache adds when it forwards a request.
 */
final class HttpCacheKernelTestInnerKernel implements HttpKernelInterface
{
    /**
     * @var list<string> paths in the order they were rendered
     */
    public array $rendered = [];

    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        $path = $request->getPathInfo();
        $this->rendered[] = $path;

        $esiCapable = $request->headers->has('Surrogate-Capability');

        $content = match ($path) {
            '/_esi/header' => 'header',
            '/_esi/footer' => 'footer',
            default => $esiCapable
                ? 'page <esi:include src="/_esi/header"/> <esi:include src="/_esi/footer"/>'
                : 'page header footer',
        };

        $response = new Response($content);
        $response->setPublic();
        $response->setSharedMaxAge(300);

        if ($path === '/' && $esiCapable) {
            $response->headers->set('Surrogate-Control', 'content="ESI/1.0"');
        }

        return $response;
    }
}

/**
 * @internal
 */
final class HttpCacheKernelTestInMemoryStore implements StoreInterface
{
    /**
     * @var list<string> URIs the cache was asked for
     */
    public array $lookedUp = [];

    /**
     * @var list<string> URIs the cache was asked to write
     */
    public array $written = [];

    /**
     * @var array<string, Response>
     */
    private array $responses = [];

    public function lookup(Request $request): ?Response
    {
        $this->lookedUp[] = $request->getUri();
        $response = $this->responses[$request->getUri()] ?? null;

        return $response ? clone $response : null;
    }

    public function write(Request $request, Response $response): string
    {
        $this->written[] = $request->getUri();
        $this->responses[$request->getUri()] = clone $response;

        return $request->getUri();
    }

    public function invalidate(Request $request): void
    {
        unset($this->responses[$request->getUri()]);
    }

    public function lock(Request $request): bool
    {
        return true;
    }

    public function unlock(Request $request): bool
    {
        return true;
    }

    public function isLocked(Request $request): bool
    {
        return false;
    }

    public function purge(string $url): bool
    {
        unset($this->responses[$url]);

        return true;
    }

    public function cleanup(): void
    {
    }
}
