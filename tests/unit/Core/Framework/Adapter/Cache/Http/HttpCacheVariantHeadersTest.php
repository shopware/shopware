<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Cache\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheKeyGenerator;
use Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheVariantHeaders;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(HttpCacheVariantHeaders::class)]
class HttpCacheVariantHeadersTest extends TestCase
{
    public function testListsTheBuiltInHeadersWithoutConfiguration(): void
    {
        $headers = new HttpCacheVariantHeaders();

        static::assertSame([
            PlatformRequest::HEADER_ACCESS_KEY,
            PlatformRequest::HEADER_LANGUAGE_ID,
            PlatformRequest::HEADER_CURRENCY_ID,
            PlatformRequest::HEADER_INCLUDE_SEO_URLS,
            HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE,
        ], $headers->all());
    }

    public function testAppendsConfiguredHeadersOnceAndLowercased(): void
    {
        $headers = new HttpCacheVariantHeaders(['X-Acme-Store', 'x-acme-store', 'SW-Language-Id', 'x-acme-segment']);

        static::assertSame(
            [...HttpCacheVariantHeaders::HEADERS, 'x-acme-store', 'x-acme-segment'],
            $headers->all(),
            'header names are case-insensitive, so a configured name that repeats a built-in or another configured name is listed once'
        );
    }
}
