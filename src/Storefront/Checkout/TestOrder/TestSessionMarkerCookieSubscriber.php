<?php declare(strict_types=1);

namespace Shopware\Storefront\Checkout\TestOrder;

use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Keeps the marker cookie in line with the session mark of a test session: it sets the cookie for a marked session
 * and expires it for an unmarked one, on storefront responses that no shared cache stores.
 * A cached page is the same for every visitor and must never carry the cookie,
 * so on cached pages the bar can lag behind the session until the next uncached response, a checkout page at the latest.
 *
 * @internal
 */
#[Package('checkout')]
class TestSessionMarkerCookieSubscriber implements EventSubscriberInterface
{
    /**
     * Carries whether the session is marked for the request's sales channel from {@see self::readSessionMark()}
     * to {@see self::syncMarkerCookie()}.
     */
    private const ATTRIBUTE_MARKED = 'sw-test-session-marked';

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => [
                // before Symfony's session listener (-1000) saves the session: reading it afterwards would start it again
                ['readSessionMark', -900],
                // after the cache response subscriber (-1500) decided whether the response may be cached
                ['syncMarkerCookie', -1600],
            ],
        ];
    }

    public function readSessionMark(ResponseEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || !$this->isStorefrontRequest($request) || !$request->hasSession(true)) {
            return;
        }

        $session = $request->getSession();

        // an unknown mark leaves the cookie as it is, reading a closed session would start it again
        if (!$session->isStarted()) {
            return;
        }

        $salesChannelId = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID);

        $request->attributes->set(
            self::ATTRIBUTE_MARKED,
            \is_string($salesChannelId) && $session->get(CheckoutTestMode::SESSION_KEY) === $salesChannelId,
        );
    }

    public function syncMarkerCookie(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $marked = $request->attributes->get(self::ATTRIBUTE_MARKED);

        if (!$event->isMainRequest() || !\is_bool($marked)) {
            return;
        }

        $response = $event->getResponse();

        // a stored response would hand the cookie to every visitor of the page
        if ($this->mayBeStoredBySharedCache($response)) {
            return;
        }

        $hasCookie = $request->cookies->has(CheckoutTestMode::MARKER_COOKIE);

        if ($marked && !$hasCookie) {
            $response->headers->setCookie(Cookie::create(
                CheckoutTestMode::MARKER_COOKIE,
                '1',
                secure: $request->isSecure(),
                httpOnly: false,
                sameSite: Cookie::SAMESITE_LAX,
            ));
        }

        if (!$marked && $hasCookie) {
            $response->headers->clearCookie(
                CheckoutTestMode::MARKER_COOKIE,
                secure: $request->isSecure(),
                httpOnly: false,
                sameSite: Cookie::SAMESITE_LAX,
            );
        }
    }

    private function isStorefrontRequest(Request $request): bool
    {
        return \in_array(StorefrontRouteScope::ID, (array) $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, []), true);
    }

    /**
     * Symfony's HTTP cache stores what {@see Response::isCacheable()} accepts, reverse proxies may also store other public responses.
     */
    private function mayBeStoredBySharedCache(Response $response): bool
    {
        return $response->isCacheable() || $response->headers->hasCacheControlDirective('public');
    }
}
