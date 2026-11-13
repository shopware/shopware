<?php declare(strict_types=1);

namespace Shopware\Storefront\Framework\Routing;

use Shopware\Core\Content\Seo\AbstractSeoResolver;
use Shopware\Core\Content\Seo\ResolvedSeoUrl;
use Shopware\Core\Content\Seo\SeoUrlRequestContext;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RequestTransformerInterface;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Storefront\Framework\Routing\Struct\DomainStruct;
use Shopware\Storefront\Framework\StorefrontFrameworkException;
use Symfony\Component\HttpFoundation\Request;

#[Package('framework')]
class RequestTransformer implements RequestTransformerInterface
{
    /**
     * Virtual path of the "domain"
     *
     * @example
     * - `/de`
     * - `/en`
     * - {empty} - the virtual path is optional
     */
    final public const SALES_CHANNEL_BASE_URL = 'sw-sales-channel-base-url';

    /**
     * Scheme + Host + port + subdir in web root
     *
     * @example
     * - `https://shop.example` - no subdir
     * - `http://localhost:8000/subdir` - with sub dir `/subdir`
     */
    final public const SALES_CHANNEL_ABSOLUTE_BASE_URL = 'sw-sales-channel-absolute-base-url';

    /**
     * Scheme + Host + port + subdir in web root + virtual path
     *
     * @example
     * - `https://shop.example` - no sub dir and no virtual path
     * - `https://shop.example/en` - no sub dir and virtual path `/en`
     * - `http://localhost:8000/subdir` - with sub directory `/subdir`
     * - `http://localhost:8000/subdir/de` - with sub directory `/subdir` and virtual path `/de`
     */
    final public const STOREFRONT_URL = 'sw-storefront-url';

    final public const SALES_CHANNEL_RESOLVED_URI = 'resolved-uri';

    final public const ORIGINAL_REQUEST_URI = 'sw-original-request-uri';

    private const INHERITABLE_ATTRIBUTE_NAMES = [
        self::SALES_CHANNEL_BASE_URL,
        self::SALES_CHANNEL_ABSOLUTE_BASE_URL,
        self::STOREFRONT_URL,
        self::SALES_CHANNEL_RESOLVED_URI,

        PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID,
        SalesChannelRequest::ATTRIBUTE_IS_SALES_CHANNEL_REQUEST,

        SalesChannelRequest::ATTRIBUTE_DOMAIN_LOCALE,
        SalesChannelRequest::ATTRIBUTE_DOMAIN_SNIPPET_SET_ID,
        SalesChannelRequest::ATTRIBUTE_DOMAIN_CURRENCY_ID,
        SalesChannelRequest::ATTRIBUTE_DOMAIN_ID,

        SalesChannelRequest::ATTRIBUTE_THEME_ID,
        SalesChannelRequest::ATTRIBUTE_THEME_NAME,
        SalesChannelRequest::ATTRIBUTE_THEME_BASE_NAME,

        SalesChannelRequest::ATTRIBUTE_CANONICAL_LINK,
    ];

    private const DOES_NOT_REQUIRE_SALESCHANNEL = [
        '/_wdt/',
        '/_profiler/',
        '/_error/',
        '/payment/finalize-transaction',
        '/installer',
        '/_fragment/',
        '/robots.txt',
        '/storybook/',
        // OAuth discovery of the Admin API MCP endpoint, the root paths stay with the sales channel
        '/.well-known/oauth-protected-resource/api/_mcp/',
        '/.well-known/oauth-authorization-server/api/',
    ];

    /**
     * @internal
     *
     * @param array<string> $registeredApiPrefixes
     * @param array<string> $apiContextRoutePrefixes
     */
    public function __construct(
        private readonly RequestTransformerInterface $decorated,
        private readonly AbstractSeoResolver $resolver,
        private readonly array $registeredApiPrefixes,
        private readonly AbstractDomainLoader $domainLoader,
        private readonly array $apiContextRoutePrefixes = [],
    ) {
    }

    public function transform(Request $request): Request
    {
        $request = $this->decorated->transform($request);

        if (!$this->isSalesChannelRequired($request->getPathInfo())) {
            return $this->decorated->transform($request);
        }

        $salesChannel = $this->findSalesChannel($request);
        if ($salesChannel === null) {
            // this class and therefore the "isSalesChannelRequired" method is currently not extendable
            // which can cause problems when adding custom paths
            throw StorefrontFrameworkException::salesChannelMappingException($request->getUri());
        }

        /**
         * Use getBasePath() instead of getBaseUrl() to exclude the script name (e.g. /index.php)
         * from the absolute base url. The sales channel domain url never contains the script name,
         * so including it would cause the str_replace below to fail, leaving $baseUrl as the full
         * domain url instead of just the virtual path (e.g. /de).
         *
         * getBasePath() = /subdir           (directory only)
         * getBaseUrl()  = /subdir/index.php (includes script name when explicitly in the url)
         */
        $absoluteBaseUrl = $this->getSchemeAndHttpHost($request) . $request->getBasePath();
        $baseUrl = str_replace($absoluteBaseUrl, '', $salesChannel->url);
        // if no replacement occurred, consider punycode urls
        if ($baseUrl === $salesChannel->url) {
            $baseUrl = str_replace(
                $this->getSchemeAndAsciiHttpHost($request) . $request->getBasePath(),
                '',
                $salesChannel->url
            );
        }

        $resolved = $this->resolveSeoUrl(
            $request,
            $baseUrl,
            $salesChannel->languageId,
            $salesChannel->salesChannelId
        );

        // Admin and Admin API routes can't be served with a sales channel context, e.g. shopware.de/de/admin,
        // unless an SEO URL like "admin" resolved the path to a storefront route
        if ($this->isApiContextRoute($resolved->pathInfo)) {
            return $request;
        }

        $currentRequestUri = $request->getRequestUri();

        /**
         * - Remove "virtual" suffix of domain mapping shopware.de/de
         * - To get only the host shopware.de as real request uri shopware.de/
         * - Resolve remaining seo url and get the real path info shopware.de/outdoor => shopware.de/navigation/{id}
         *
         * Possible domains
         *
         * same host, different "virtual" suffix
         * http://shopware.de/de
         * http://shopware.de/en
         * http://shopware.de/fr
         *
         * same host, different location
         * http://shopware.fr
         * http://shopware.com
         * http://shopware.de
         *
         * complete different host and location
         * http://color.com
         * http://farben.de
         * http://couleurs.fr
         *
         * installation in sub directory
         * http://localhost/development/public/de
         * http://localhost/development/public/en
         * http://localhost/development/public/fr
         *
         * installation with port
         * http://localhost:8080
         * http://localhost:8080/en
         * http://localhost:8080/fr
         */
        $transformedServerVars = array_merge(
            $request->server->all(),
            ['REQUEST_URI' => rtrim($request->getBasePath(), '/') . $resolved->pathInfo]
        );

        $transformedRequest = $request->duplicate(null, null, null, null, null, $transformedServerVars);
        $this->mergeResolvedQueryParameters($transformedRequest, $resolved->pathInfo);
        $transformedRequest->attributes->set(self::SALES_CHANNEL_BASE_URL, $baseUrl);
        $transformedRequest->attributes->set(self::SALES_CHANNEL_ABSOLUTE_BASE_URL, rtrim($absoluteBaseUrl, '/'));
        $transformedRequest->attributes->set(
            self::STOREFRONT_URL,
            $transformedRequest->attributes->get(self::SALES_CHANNEL_ABSOLUTE_BASE_URL)
            . $transformedRequest->attributes->get(self::SALES_CHANNEL_BASE_URL)
        );
        $transformedRequest->attributes->set(self::SALES_CHANNEL_RESOLVED_URI, $resolved->pathInfo);

        $transformedRequest->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, $salesChannel->salesChannelId);
        $transformedRequest->attributes->set(SalesChannelRequest::ATTRIBUTE_IS_SALES_CHANNEL_REQUEST, true);
        $transformedRequest->attributes->set(SalesChannelRequest::ATTRIBUTE_DOMAIN_LOCALE, $salesChannel->locale);
        $transformedRequest->attributes->set(SalesChannelRequest::ATTRIBUTE_DOMAIN_SNIPPET_SET_ID, $salesChannel->snippetSetId);
        $transformedRequest->attributes->set(SalesChannelRequest::ATTRIBUTE_DOMAIN_CURRENCY_ID, $salesChannel->currencyId);
        $transformedRequest->attributes->set(SalesChannelRequest::ATTRIBUTE_DOMAIN_ID, $salesChannel->id);
        $transformedRequest->attributes->set(SalesChannelRequest::ATTRIBUTE_THEME_ID, $salesChannel->themeId);
        $transformedRequest->attributes->set(SalesChannelRequest::ATTRIBUTE_THEME_NAME, $salesChannel->themeName);
        $transformedRequest->attributes->set(SalesChannelRequest::ATTRIBUTE_THEME_BASE_NAME, $salesChannel->parentThemeName);

        $transformedRequest->attributes->set(
            SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE,
            (bool) $salesChannel->maintenance
        );

        $transformedRequest->attributes->set(
            SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_IP_ALLOWLIST,
            $salesChannel->maintenanceIpAllowlist
        );

        $transformedRequest->attributes->set(
            SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD,
            $salesChannel->maintenancePassword
        );

        $transformedRequest->attributes->set(
            SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD_GENERATION,
            $salesChannel->maintenancePasswordGeneration
        );

        // @deprecated tag:v6.8.0 - remove this block, the deprecated attribute is kept in sync for backwards compatibility only
        $transformedRequest->attributes->set(
            SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_IP_WHITLELIST,
            $salesChannel->maintenanceIpAllowlist
        );

        if ($resolved->canonicalPathInfo !== null) {
            $urlPath = parse_url($salesChannel->url, \PHP_URL_PATH);
            if ($urlPath === false || $urlPath === null) {
                $urlPath = '';
            }

            $baseUrlPath = trim($urlPath, '/');
            if (\strlen($baseUrlPath) > 1 && !str_starts_with($baseUrlPath, '/')) {
                $baseUrlPath = '/' . $baseUrlPath;
            }

            $transformedRequest->attributes->set(
                SalesChannelRequest::ATTRIBUTE_CANONICAL_LINK,
                $this->getSchemeAndHttpHost($request) . $baseUrlPath . $resolved->canonicalPathInfo
            );
        }

        $transformedRequest->headers->set(PlatformRequest::HEADER_LANGUAGE_ID, $salesChannel->languageId);
        // add all headers from the original request, overrides the headers from the domain mapping if they are passed on the request directly
        $transformedRequest->headers->add($request->headers->all());
        $transformedRequest->attributes->set(self::ORIGINAL_REQUEST_URI, $currentRequestUri);

        return $transformedRequest;
    }

    /**
     * @return array<string, mixed>
     */
    public function extractInheritableAttributes(Request $sourceRequest): array
    {
        $inheritableAttributes = $this->decorated
            ->extractInheritableAttributes($sourceRequest);

        foreach (self::INHERITABLE_ATTRIBUTE_NAMES as $attributeName) {
            if (!$sourceRequest->attributes->has($attributeName)) {
                continue;
            }

            $inheritableAttributes[$attributeName] = $sourceRequest->attributes->get($attributeName);
        }

        return $inheritableAttributes;
    }

    private function isSalesChannelRequired(string $pathInfo): bool
    {
        $pathInfo = '/' . trim($pathInfo, '/') . '/';

        foreach ($this->registeredApiPrefixes as $apiPrefix) {
            if (str_starts_with($pathInfo, '/' . $apiPrefix . '/')) {
                return false;
            }
        }

        foreach (self::DOES_NOT_REQUIRE_SALESCHANNEL as $prefix) {
            if (str_starts_with($pathInfo, $prefix)) {
                return false;
            }
        }

        return true;
    }

    private function isApiContextRoute(string $pathInfo): bool
    {
        $pathInfo = '/' . trim($pathInfo, '/') . '/';

        foreach ($this->apiContextRoutePrefixes as $prefix) {
            if (str_starts_with($pathInfo, '/' . $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    private function findSalesChannel(Request $request): ?DomainStruct
    {
        $domains = $this->domainLoader->loadDomains();

        if ($domains->count() === 0) {
            return null;
        }

        // domain urls and request uri should be in same format, all with trailing slash
        $requestUrl = $this->getNormalizedRequestUrl($request);

        if ($this->isHttpHostPunycode($request)) {
            $asciiRequestUrl = $this->getNormalizedRequestUrl($request, false);
            $domain = $domains->get($requestUrl) ?? $domains->get($asciiRequestUrl);
            // append the trailing slash to keep the base url a full path segment (so `/de` does not match `/destination`)
            $filter = static fn (DomainStruct $candidate): bool => str_starts_with($requestUrl, $candidate->url . '/')
                || str_starts_with($asciiRequestUrl, $candidate->url . '/');
        } else {
            $domain = $domains->get($requestUrl);
            $filter = static fn (DomainStruct $candidate): bool => str_starts_with($requestUrl, $candidate->url . '/');
        }

        // direct hit
        if ($domain !== null) {
            return $domain;
        }

        // reduce shops to which base url is the beginning of the request
        $matches = $domains->filter($filter);

        if ($matches->count() === 0) {
            return null;
        }

        // determine most matching shop base url
        $lastBaseUrl = '';
        $bestMatch = $matches->first();
        foreach ($matches as $baseUrl => $match) {
            if (mb_strlen($baseUrl) > mb_strlen($lastBaseUrl)) {
                $bestMatch = $match;
                $lastBaseUrl = $baseUrl;
            }
        }

        return $bestMatch;
    }

    private function resolveSeoUrl(Request $request, string $baseUrl, string $languageId, string $salesChannelId): ResolvedSeoUrl
    {
        $seoPathInfo = $request->getPathInfo();

        // only remove full base url not part
        // registered domain: 'shop-dev.de/de'
        // incoming request:  'shop-dev.de/detail'
        // without leading slash, detail would be stripped
        $baseUrl = rtrim($baseUrl, '/') . '/';

        // Include query string in resolving so SEO URLs stored with query parameters
        // (e.g., "awesome-product?test=123") are matched exactly when present.
        // Use the raw QUERY_STRING server var rather than $request->getQueryString(),
        // which already normalizes (e.g. value-less keys gain a trailing `=`).
        // SeoResolver tries both the raw and normalized forms against stored seo_path_info,
        // so a stored "?test123" can still match a request like "?test123".
        $rawQueryString = (string) $request->server->get('QUERY_STRING', '');
        $queryString = $rawQueryString === '' ? null : $rawQueryString;

        if ($this->equalsBaseUrl($seoPathInfo, $baseUrl)) {
            $seoPathInfo = '';
        } elseif ($this->containsBaseUrl($seoPathInfo, $baseUrl)) {
            $seoPathInfo = mb_substr($seoPathInfo, mb_strlen($baseUrl));
        }

        // Strip the front-controller script name (e.g. `index.php`) when Symfony left it embedded
        // in the path info. This happens when the script name follows a virtual base URL such as
        // `/de/index.php/navigation/{id}` — Symfony's base-URL auto-detection requires the script
        // name to sit at the start of the request URI, fails to match it after the language prefix
        // and so leaks the script name *basename* (never the full script path) into getPathInfo().
        // Without this strip, the SEO resolver receives `index.php/navigation/{id}` and never finds
        // the canonical SEO URL, so the redirect to the SEO-friendly path is skipped.
        //
        // We use basename() because getScriptName() can include a subdirectory prefix
        // (e.g. `/sw6/public/index.php`) while Symfony only leaks the bare filename when its
        // base-url auto-detection failed to align. The comparison is case-sensitive — matches
        // Symfony/PHP behavior on POSIX hosts. The trailing `/` on the str_starts_with check
        // guards against false-positives like `/index.php-shop` slugs.
        $scriptName = basename($request->getScriptName());
        if ($scriptName !== '' && (str_starts_with($seoPathInfo, $scriptName . '/') || $seoPathInfo === $scriptName)) {
            $seoPathInfo = mb_substr($seoPathInfo, mb_strlen($scriptName));
        }

        // pathInfo is already normalized with a leading slash by the resolver
        // (see SeoResolver::resolveUrl() / EmptyPathInfoResolver::resolveUrl()).
        return $this->resolver->resolveUrl(new SeoUrlRequestContext(
            languageId: $languageId,
            salesChannelId: $salesChannelId,
            pathInfo: $seoPathInfo,
            queryString: $queryString,
        ));
    }

    private function mergeResolvedQueryParameters(Request $request, string $resolvedPathInfo): void
    {
        $resolvedQuery = parse_url($resolvedPathInfo, \PHP_URL_QUERY);

        if (!\is_string($resolvedQuery) || $resolvedQuery === '') {
            return;
        }

        $resolvedParameters = [];
        parse_str($resolvedQuery, $resolvedParameters);

        foreach ($resolvedParameters as $key => $value) {
            $request->query->set((string) $key, $value);
        }
    }

    private function getSchemeAndHttpHost(Request $request): string
    {
        return $request->getScheme() . '://' . idn_to_utf8($request->getHttpHost());
    }

    private function getSchemeAndAsciiHttpHost(Request $request): string
    {
        return $request->getScheme() . '://' . $request->getHttpHost();
    }

    private function isHttpHostPunycode(Request $request): bool
    {
        return $request->getHttpHost() !== idn_to_utf8($request->getHttpHost());
    }

    /**
     * domain urls and request uri should be in same format, all with trailing slash
     */
    private function getNormalizedRequestUrl(Request $request, bool $unicode = true): string
    {
        $schemeAndHost = $unicode === true
            ? $this->getSchemeAndHttpHost($request)
            : $this->getSchemeAndAsciiHttpHost($request);

        return rtrim($schemeAndHost . $request->getBasePath() . $request->getPathInfo(), '/') . '/';
    }

    /**
     * We add the trailing slash to the base url
     * so we have to add it to the path info too, to check if they are equal
     */
    private function equalsBaseUrl(string $seoPathInfo, string $baseUrl): bool
    {
        return $baseUrl === rtrim($seoPathInfo, '/') . '/';
    }

    /**
     * We don't have to add the trailing slash when we check if the pathInfo contains teh base url
     */
    private function containsBaseUrl(string $seoPathInfo, string $baseUrl): bool
    {
        return $baseUrl !== '' && str_starts_with($seoPathInfo, $baseUrl);
    }
}
