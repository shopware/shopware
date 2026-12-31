<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Cache\Http\Extension;

use Shopware\Core\Framework\Extensions\Extension;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Request;

/**
 * Resolves the request headers whose values select a cache variant of a URL.
 *
 * Every resolved name is added to the `Vary` response header and to the key of the built-in HTTP cache,
 * so one listener keeps both in sync. The list is resolved once per request, at cache lookup time when the
 * built-in cache is active: routing has not run yet and there is no sales channel context, so listeners must
 * only rely on what the raw request carries (path, host, headers, query), must stay cheap and must not query
 * the database. Each distinct header value creates another cache entry.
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
     */
    public function __construct(
        /**
         * @public
         *
         * @description The HTTP request object, useful to limit a header to a path or host
         */
        public readonly Request $request,

        /**
         * @public
         *
         * @description Names of the request headers that select a cache variant, prefilled with the built-in sw-* headers
         *
         * @var list<string>
         */
        public array $headers,
    ) {
    }
}
