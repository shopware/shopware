<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Cache\Http;

use Shopware\Core\Framework\Adapter\Cache\Http\Extension\ResolveHttpCacheVariantHeadersExtension;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;

/**
 * Single source of truth for the request headers that select a cache variant of a URL.
 *
 * Every resolved name is emitted as `Vary` on sales channel responses and folded into
 * the internal HTTP cache key, so the internal cache and external reverse proxies always
 * differentiate the same variants.
 *
 * Extensions add their own headers through `ResolveHttpCacheVariantHeadersExtension`.
 * The list is resolved once per request: the cache lookup, the cache write and the response headers
 * all use the result of the first call, so they can never disagree on the variants of a request.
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
     * @var \WeakMap<Request, list<string>>
     */
    private \WeakMap $resolved;

    public function __construct(
        private ExtensionDispatcher $extensions,
    ) {
        $this->resolved = new \WeakMap();
    }

    /**
     * @return list<string> the built-in headers first, then the ones added by extensions, each name once and lowercased
     */
    public function all(Request $request): array
    {
        if (isset($this->resolved[$request])) {
            return $this->resolved[$request];
        }

        // listeners get a snapshot instead of the mutable request, so neither this nor another
        // extension can change what the key generator reads from the request afterwards
        $extension = new ResolveHttpCacheVariantHeadersExtension(
            path: $request->getPathInfo(),
            host: $request->getHost(),
            requestHeaders: $request->headers->all(),
            query: $request->query->all(),
            headers: self::HEADERS,
        );

        /** @var list<string> $headers */
        $headers = $this->extensions->publish(
            name: ResolveHttpCacheVariantHeadersExtension::NAME,
            extension: $extension,
            function: static fn (string $path, string $host, array $requestHeaders, array $query, array $headers): array => $headers,
        );

        // header names are case-insensitive, the built-in names are lowercase already
        $headers = array_map(static fn (string $header): string => strtolower($header), $headers);

        return $this->resolved[$request] = array_values(array_unique($headers));
    }
}
