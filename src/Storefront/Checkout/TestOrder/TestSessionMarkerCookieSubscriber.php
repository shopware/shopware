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
 * Syncs the marker cookie with the session mark on every storefront response that no shared cache may store.
 * Cached pages are shared by all visitors and never carry it, so their bar can lag until the next uncached response.
 *
 * @internal
 */
#[Package('checkout')]
class TestSessionMarkerCookieSubscriber implements EventSubscriberInterface
{
    /**
     * Whether the session is marked for the request's sales channel, absent while unknown.
     */
    private const ATTRIBUTE_MARKED = 'sw-test-session-marked';

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => [
                // before the session is saved (-1000), since reading it later would start it again
                ['readSessionMark', -900],
                // after the cache headers are set (-1500)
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

        // reading a closed session would start it again, so the cookie stays as it is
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

        // a cached response would hand the cookie to every visitor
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
     * Reverse proxies may also store public responses that {@see Response::isCacheable()} rejects.
     */
    private function mayBeStoredBySharedCache(Response $response): bool
    {
        return $response->isCacheable() || $response->headers->hasCacheControlDirective('public');
    }
}
