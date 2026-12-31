<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Cache\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\Http\Extension\ResolveHttpCacheVariantHeadersExtension;
use Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheKeyGenerator;
use Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheVariantHeaders;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\EventDispatcherBehaviour;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Test\Stub\EventDispatcher\AssertingEventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(HttpCacheVariantHeaders::class)]
class HttpCacheVariantHeadersTest extends TestCase
{
    use EventDispatcherBehaviour;

    public function testListsTheBuiltInHeadersWithoutListeners(): void
    {
        $eventDispatcher = new AssertingEventDispatcher($this, [
            ResolveHttpCacheVariantHeadersExtension::NAME . '.pre' => 1,
            ResolveHttpCacheVariantHeadersExtension::NAME . '.post' => 1,
        ]);
        $headers = new HttpCacheVariantHeaders(new ExtensionDispatcher($eventDispatcher));

        static::assertSame([
            PlatformRequest::HEADER_ACCESS_KEY,
            PlatformRequest::HEADER_LANGUAGE_ID,
            PlatformRequest::HEADER_CURRENCY_ID,
            PlatformRequest::HEADER_INCLUDE_SEO_URLS,
            HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE,
        ], $headers->all(new Request()));
    }

    public function testListenersAppendHeadersForTheRequest(): void
    {
        $eventDispatcher = new EventDispatcher();
        $this->addEventListener(
            $eventDispatcher,
            ResolveHttpCacheVariantHeadersExtension::NAME . '.pre',
            static function (ResolveHttpCacheVariantHeadersExtension $extension): void {
                if (str_starts_with($extension->path, '/store-api/')) {
                    $extension->headers[] = 'X-Acme-Store';
                }
            }
        );
        $headers = new HttpCacheVariantHeaders(new ExtensionDispatcher($eventDispatcher));

        static::assertSame(
            [...HttpCacheVariantHeaders::HEADERS, 'x-acme-store'],
            $headers->all(Request::create('/store-api/product')),
            'a listener adds its header behind the built-in ones, lowercased'
        );
        static::assertSame(
            HttpCacheVariantHeaders::HEADERS,
            $headers->all(Request::create('/detail/some-product')),
            'the listener sees the request path and limits its header to the Store API'
        );
    }

    public function testListenersSeeASnapshotOfTheRequest(): void
    {
        $eventDispatcher = new EventDispatcher();
        $seen = null;
        $this->addEventListener(
            $eventDispatcher,
            ResolveHttpCacheVariantHeadersExtension::NAME . '.pre',
            static function (ResolveHttpCacheVariantHeadersExtension $extension) use (&$seen): void {
                $seen = $extension;
            }
        );
        $headers = new HttpCacheVariantHeaders(new ExtensionDispatcher($eventDispatcher));

        $request = Request::create(
            'https://shop.example/store-api/product?limit=5',
            server: ['HTTP_X_ACME_STORE' => 'b2b'],
        );
        $headers->all($request);

        static::assertInstanceOf(ResolveHttpCacheVariantHeadersExtension::class, $seen);
        static::assertSame('/store-api/product', $seen->path);
        static::assertSame('shop.example', $seen->host);
        static::assertSame(['b2b'], $seen->requestHeaders['x-acme-store']);
        static::assertSame(['limit' => '5'], $seen->query);
    }

    public function testResolvesOncePerRequest(): void
    {
        $eventDispatcher = new AssertingEventDispatcher($this, [
            ResolveHttpCacheVariantHeadersExtension::NAME . '.pre' => 2,
            ResolveHttpCacheVariantHeadersExtension::NAME . '.post' => 2,
        ]);
        $headers = new HttpCacheVariantHeaders(new ExtensionDispatcher($eventDispatcher));

        $request = new Request();
        $headers->all($request);
        $headers->all($request);
        $headers->all(new Request());
    }

    public function testLaterRequestStateDoesNotChangeTheResolvedList(): void
    {
        $eventDispatcher = new EventDispatcher();
        $this->addEventListener(
            $eventDispatcher,
            ResolveHttpCacheVariantHeadersExtension::NAME . '.pre',
            static function (ResolveHttpCacheVariantHeadersExtension $extension): void {
                if (isset($extension->requestHeaders['x-acme-store'])) {
                    $extension->headers[] = 'x-acme-store';
                }
            }
        );
        $headers = new HttpCacheVariantHeaders(new ExtensionDispatcher($eventDispatcher));

        $request = new Request();
        $atLookup = $headers->all($request);
        $request->headers->set('x-acme-store', 'b2b');
        $atResponse = $headers->all($request);

        static::assertSame(HttpCacheVariantHeaders::HEADERS, $atLookup);
        static::assertSame($atLookup, $atResponse, 'the response phase reuses the list resolved at lookup time, so a request mutated in between cannot split the key and Vary apart');
    }

    public function testListsEachHeaderOnce(): void
    {
        $eventDispatcher = new EventDispatcher();
        $this->addEventListener(
            $eventDispatcher,
            ResolveHttpCacheVariantHeadersExtension::NAME . '.pre',
            static function (ResolveHttpCacheVariantHeadersExtension $extension): void {
                array_push($extension->headers, 'SW-Language-Id', 'x-acme-store', 'x-acme-store');
            }
        );
        $headers = new HttpCacheVariantHeaders(new ExtensionDispatcher($eventDispatcher));

        static::assertSame(
            [...HttpCacheVariantHeaders::HEADERS, 'x-acme-store'],
            $headers->all(new Request()),
            'header names are case-insensitive, so a name that repeats a built-in or another added name is listed once'
        );
    }
}
