<?php declare(strict_types=1);

namespace Shopware\Storefront\Checkout\TestOrder;

use Shopware\Core\Checkout\Customer\Event\CustomerLogoutEvent;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Ends the test session when the customer logs out, and tells the storefront visitor that new orders are real orders again.
 * The storefront logout migrates the session and keeps its attributes, so the mark would outlive the logout otherwise.
 * The marker cookie follows on the next uncached response, see {@see TestSessionMarkerCookieSubscriber}.
 * A guest's logout keeps the test session: with `core.cart.logoutGuestAfterCheckout` the finish page logs every guest out,
 * and a tester placing several guest orders would have to start a new test session after each one.
 *
 * @internal
 */
#[Package('checkout')]
class TestSessionLogoutSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CustomerLogoutEvent::class => 'onCustomerLogout',
        ];
    }

    public function onCustomerLogout(CustomerLogoutEvent $event): void
    {
        if ($event->getCustomer()->getGuest()) {
            return;
        }

        $request = $this->requestStack->getMainRequest();

        // a request without an initialized session, like a Store API logout with a context token, has no mark to remove
        if ($request === null || !$request->hasSession(true)) {
            return;
        }

        $session = $request->getSession();
        $markedSalesChannelId = $session->remove(CheckoutTestMode::SESSION_KEY);

        // only the storefront the test session ran in showed the bar; on a Store API logout the message would turn up on a later, unrelated page
        if ($markedSalesChannelId !== $event->getSalesChannelId()
            || !$this->isStorefrontRequest($request)
            || !$session instanceof FlashBagAwareSessionInterface
        ) {
            return;
        }

        $session->getFlashBag()->add('info', $this->translator->trans('checkout.testSession.endedByLogout'));
    }

    private function isStorefrontRequest(Request $request): bool
    {
        return \in_array(StorefrontRouteScope::ID, (array) $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, []), true);
    }
}
