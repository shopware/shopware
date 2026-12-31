<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Asset;

use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Resolves the base URL for assets and files that have no configured URL.
 * Long-running workers reuse services across requests, so callers resolve it on every use instead of storing the result.
 *
 * @internal
 */
#[Package('framework')]
final class RequestBaseUrlResolver
{
    /**
     * The base URL outside of a request only depends on the process environment, so it is resolved once.
     * This keeps CLI runs that build many URLs, like product exports and sitemaps, from parsing `$_SERVER` per URL.
     */
    private ?string $withoutRequest = null;

    public function __construct(private readonly ?RequestStack $requestStack = null)
    {
    }

    /**
     * Returns scheme, host and base path of the main request without a trailing slash.
     * Outside of a request, for example on the CLI, it returns `APP_URL`.
     */
    public function resolve(): string
    {
        $request = $this->requestStack?->getMainRequest();

        if ($request === null) {
            return $this->withoutRequest ??= $this->resolveFor(new Request(server: $_SERVER));
        }

        return $this->resolveFor($request);
    }

    private function resolveFor(Request $request): string
    {
        if ($request->getHost() === '') {
            return rtrim((string) EnvironmentHelper::getVariable('APP_URL'), '/');
        }

        return rtrim($request->getSchemeAndHttpHost() . $request->getBasePath(), '/');
    }
}
