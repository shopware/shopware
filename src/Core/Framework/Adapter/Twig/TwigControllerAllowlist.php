<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig;

use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Symfony\Component\HttpKernel\Controller\ControllerReference;

/**
 * Controllers a template may render, and the request attributes a template must not choose.
 *
 * @internal
 */
#[Package('framework')]
class TwigControllerAllowlist
{
    /**
     * Request attributes that grant route identity, access, or the request context.
     * A template must not be able to set them on a sub-request.
     * An ordinary argument named "context" is not one of these attributes.
     *
     * @var list<string>
     */
    public const PRIVILEGED_ATTRIBUTES = [
        '_controller',
        '_route',
        '_check_controller_is_allowed',
        'auth_required',
        PlatformRequest::ATTRIBUTE_ROUTE_SCOPE,
        PlatformRequest::ATTRIBUTE_ACL,
        PlatformRequest::ATTRIBUTE_CAPTCHA,
        PlatformRequest::ATTRIBUTE_ENTITY,
        PlatformRequest::ATTRIBUTE_CRITERIA,
        PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED,
        PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED_ALLOW_GUEST,
        PlatformRequest::ATTRIBUTE_CONTEXT_TOKEN_REQUIRED,
        PlatformRequest::ATTRIBUTE_IS_ALLOWED_IN_MAINTENANCE,
        PlatformRequest::ATTRIBUTE_ALLOW_ORDER_RESTORATION,
        PlatformRequest::ATTRIBUTE_OPENAPI,
        PlatformRequest::ATTRIBUTE_TWIG_ALLOWED_CONTROLLER,
        PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID,
        PlatformRequest::ATTRIBUTE_IMITATING_USER_ID,
        PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT,
        PlatformRequest::ATTRIBUTE_EFFECTIVE_CONTEXT_OBJECT,
        PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT,
        PlatformRequest::ATTRIBUTE_EFFECTIVE_SALES_CHANNEL_CONTEXT_OBJECT,
        PlatformRequest::ATTRIBUTE_EFFECTIVE_CART_OBJECT,
        PlatformRequest::ATTRIBUTE_OAUTH_ACCESS_TOKEN_ID,
        PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID,
        PlatformRequest::ATTRIBUTE_OAUTH_USER_ID,
        PlatformRequest::ATTRIBUTE_OAUTH_SCOPES,
        PlatformRequest::ATTRIBUTE_OAUTH_PRE_AUTHENTICATED,
        SalesChannelRequest::ATTRIBUTE_IS_SALES_CHANNEL_REQUEST,
        SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE,
        SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_IP_ALLOWLIST,
        SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_IP_WHITLELIST,
        SalesChannelRequest::ATTRIBUTE_DOMAIN_ID,
        SalesChannelRequest::ATTRIBUTE_DOMAIN_SNIPPET_SET_ID,
        SalesChannelRequest::ATTRIBUTE_DOMAIN_CURRENCY_ID,
        SalesChannelRequest::ATTRIBUTE_STOREFRONT_URL,
        SalesChannelRequest::ATTRIBUTE_THEME_ID,
        SalesChannelRequest::ATTRIBUTE_THEME_NAME,
        SalesChannelRequest::ATTRIBUTE_THEME_BASE_NAME,
        TemplateScopeDetector::SCOPES_ATTRIBUTE,
    ];

    /**
     * @var array<string, true>
     */
    private readonly array $allowedControllers;

    /**
     * @param list<string> $allowedControllers
     */
    public function __construct(array $allowedControllers)
    {
        $normalized = [];
        foreach ($allowedControllers as $controller) {
            $normalized[$this->normalize($controller)] = true;
        }

        $this->allowedControllers = $normalized;
    }

    public function allows(string $controller): bool
    {
        return isset($this->allowedControllers[$this->normalize($controller)]);
    }

    public function normalize(string $controller): string
    {
        return ltrim($controller, '\\');
    }

    /**
     * Builds a new reference for an allowed action, without privileged attributes.
     *
     * Every reference a template hands to a render function passes through here again,
     * because a template can re-initialize an existing reference.
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $query
     */
    public function reference(string $controller, array $attributes = [], array $query = []): ControllerReference
    {
        $controller = $this->normalize($controller);

        if (!$this->allows($controller)) {
            throw AdapterException::twigControllerNotAllowed($controller);
        }

        foreach (self::PRIVILEGED_ATTRIBUTES as $attribute) {
            unset($attributes[$attribute]);
        }

        $attributes['_check_controller_is_allowed'] = true;

        return new ControllerReference($controller, $attributes, $query);
    }
}
