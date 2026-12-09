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
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpCache\Store;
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
    private string $cacheDir;

    /**
     * @var list<string>
     */
    private array $rendered = [];

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/' . uniqid('sw-http-cache-', true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->cacheDir);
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

    public function testVisitorRequestsAreServedFromCache(): void
    {
        $cache = $this->createCacheKernel();

        $cache->handle(Request::create('/'));
        $response = $cache->handle(Request::create('/'));

        static::assertSame('page header footer', $response->getContent());
        static::assertSame(['/', '/_esi/header', '/_esi/footer'], $this->rendered);
    }

    public function testNoStoreRequestRendersEverythingAndReadsNothingFromCache(): void
    {
        $cache = $this->createCacheKernel();

        $cache->handle(Request::create('/'));
        $this->rendered = [];

        $response = $cache->handle($this->createNoStoreRequest('/'));

        static::assertSame('page header footer', $response->getContent());
        static::assertSame(['/', '/_esi/header', '/_esi/footer'], $this->rendered);
    }

    public function testNoStoreRequestDoesNotWriteToCache(): void
    {
        $cache = $this->createCacheKernel();

        $cache->handle($this->createNoStoreRequest('/'));
        $this->rendered = [];

        $response = $cache->handle(Request::create('/'));

        static::assertSame('page header footer', $response->getContent());
        static::assertSame(['/', '/_esi/header', '/_esi/footer'], $this->rendered);
    }

    private function createNoStoreRequest(string $uri): Request
    {
        $request = Request::create($uri);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_NO_STORE, true);

        return $request;
    }

    private function createCacheKernel(): HttpCacheKernel
    {
        $inner = new class($this->rendered) implements HttpKernelInterface {
            /**
             * @param list<string> $rendered
             */
            public function __construct(private array &$rendered)
            {
            }

            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                $path = $request->getPathInfo();
                $this->rendered[] = $path;

                $content = match ($path) {
                    '/_esi/header' => 'header',
                    '/_esi/footer' => 'footer',
                    default => 'page <esi:include src="/_esi/header"/> <esi:include src="/_esi/footer"/>',
                };

                $response = new Response($content);
                $response->setPublic();
                $response->setSharedMaxAge(300);

                if ($path === '/') {
                    $response->headers->set('Surrogate-Control', 'content="ESI/1.0"');
                }

                return $response;
            }
        };

        $esi = new EsiDecoration();

        return new HttpCacheKernel($inner, new Store($this->cacheDir), $esi, [], new EventDispatcher(), false);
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
