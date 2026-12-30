<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Routing;

use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

/**
 * Generates absolute URLs for Administration and API routes.
 * Uses the request host when trusted hosts are configured, otherwise the APP_URL.
 * Storefront routes are not supported, as their URLs depend on the sales channel domain.
 *
 * @internal
 */
#[Package('framework')]
final class TrustedOriginUrlGenerator
{
    private const DEFAULT_ADMIN_PATH = 'admin';

    /**
     * @param array<string, string> $parameters
     */
    public static function generate(RouterInterface $router, string $name, array $parameters = []): string
    {
        if (Request::getTrustedHosts() !== []) {
            return $router->generate($name, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
        }

        $requestContext = $router->getContext();
        $router->setContext(RequestContext::fromUri(self::getAppUrl()));

        try {
            return $router->generate($name, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
        } finally {
            $router->setContext($requestContext);
        }
    }

    /**
     * @param string $administrationRoute client side route of the Administration single page application, e.g. `login/user-recovery/<token>`
     */
    public static function generateAdministrationUrl(RouterInterface $router, string $administrationRoute = ''): string
    {
        $url = self::generateAdministrationIndexUrl($router);

        if ($administrationRoute === '') {
            return $url;
        }

        return $url . '#/' . ltrim($administrationRoute, '/');
    }

    private static function generateAdministrationIndexUrl(RouterInterface $router): string
    {
        if (Request::getTrustedHosts() === []) {
            return self::buildAdministrationUrlFromAppUrl();
        }

        try {
            return $router->generate('administration.index', [], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (RouteNotFoundException) {
            // fallback if admin bundle is not installed, the url should work once the bundle is installed
            return self::buildAdministrationUrlFromAppUrl();
        }
    }

    private static function buildAdministrationUrlFromAppUrl(): string
    {
        if (Feature::isActive('v6.8.0.0')) {
            return self::getAppUrl() . '/' . self::DEFAULT_ADMIN_PATH;
        }

        /** @deprecated tag:v6.8.0 - Remove support for custom Administration paths. */
        $pathName = trim((string) EnvironmentHelper::getVariable('SHOPWARE_ADMINISTRATION_PATH_NAME', self::DEFAULT_ADMIN_PATH), '/');
        if ($pathName !== self::DEFAULT_ADMIN_PATH) {
            Feature::triggerDeprecationOrThrow(
                'v6.8.0.0',
                'Custom Administration path configured via SHOPWARE_ADMINISTRATION_PATH_NAME is deprecated. Use /admin before upgrading to Shopware 6.8.',
            );
        }

        return self::getAppUrl() . '/' . $pathName;
    }

    private static function getAppUrl(): string
    {
        $appUrl = rtrim((string) EnvironmentHelper::getVariable('APP_URL', ''), '/');

        if (!filter_var($appUrl, \FILTER_VALIDATE_URL) || !\in_array(parse_url($appUrl, \PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw RoutingException::invalidAppUrl($appUrl);
        }

        return $appUrl;
    }
}
