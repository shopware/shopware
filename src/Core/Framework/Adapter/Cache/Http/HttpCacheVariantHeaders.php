<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Cache\Http;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;

/**
 * Single source of truth for the request headers that select a cache variant of a URL.
 *
 * Every name in the list is emitted as `Vary` on sales channel responses and folded into
 * the internal HTTP cache key, so the internal cache and external reverse proxies always
 * differentiate the same variants.
 *
 * Projects and extensions add their own headers through `shopware.http_cache.variant_headers`.
 *
 * @internal
 */
#[Package('framework')]
final readonly class HttpCacheVariantHeaders
{
    /**
     * Headers that select a variant in every installation.
     * `sw-cache-hash` is transported as a cookie/header; the other values are plain request headers.
     */
    public const HEADERS = [
        PlatformRequest::HEADER_ACCESS_KEY,
        PlatformRequest::HEADER_LANGUAGE_ID,
        PlatformRequest::HEADER_CURRENCY_ID,
        PlatformRequest::HEADER_INCLUDE_SEO_URLS,
        HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE,
    ];

    /**
     * @var list<string>
     */
    private array $headers;

    /**
     * @param array<string> $configuredHeaders the value of `shopware.http_cache.variant_headers`
     */
    public function __construct(array $configuredHeaders = [])
    {
        // header names are case-insensitive, the built-in names are lowercase already
        $configured = array_map(static fn (string $header): string => strtolower($header), $configuredHeaders);

        $this->headers = array_values(array_unique([...self::HEADERS, ...$configured]));
    }

    /**
     * @return list<string> the built-in headers first, then the configured ones, each name once
     */
    public function all(): array
    {
        return $this->headers;
    }
}
