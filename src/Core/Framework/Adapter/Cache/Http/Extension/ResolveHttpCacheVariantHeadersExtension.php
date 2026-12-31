<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Cache\Http\Extension;

use Shopware\Core\Framework\Extensions\Extension;
use Shopware\Core\Framework\Log\Package;

/**
 * Resolves the request headers whose values select a cache variant of a URL.
 *
 * Every resolved name is added to the `Vary` response header and to the key of the built-in HTTP cache,
 * so one listener keeps both in sync. The list is resolved once per request, at cache lookup time when the
 * built-in cache is active: routing has not run yet and there is no sales channel context. Listeners therefore
 * get a read-only snapshot of the raw request (path, host, headers, query) instead of the request object, must
 * stay cheap and must not query the database. Each distinct header value creates another cache entry.
 *
 * @extends Extension<list<string>>
 *
 * @codeCoverageIgnore
 */
#[Package('framework')]
final class ResolveHttpCacheVariantHeadersExtension extends Extension
{
    public const NAME = 'http-cache.resolve-variant-headers';

    /**
     * @internal Shopware owns the __constructor, but the properties are public API
     *
     * @param array<string, list<string|null>> $requestHeaders
     * @param array<string, mixed> $query
     * @param list<string> $headers
     */
    public function __construct(
        /**
         * @public
         *
         * @description The path of the request without base URL and query string, useful to limit a header to a route prefix
         */
        public readonly string $path,

        /**
         * @public
         *
         * @description The host name of the request, useful to limit a header to a domain
         */
        public readonly string $host,

        /**
         * @public
         *
         * @description The request headers, keyed by lowercased name
         */
        public readonly array $requestHeaders,

        /**
         * @public
         *
         * @description The query parameters of the request
         */
        public readonly array $query,

        /**
         * @public
         *
         * @description Names of the request headers that select a cache variant, prefilled with the built-in sw-* headers
         */
        public array $headers,
    ) {
    }
}
