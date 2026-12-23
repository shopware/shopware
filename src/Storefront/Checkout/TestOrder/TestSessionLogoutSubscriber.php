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
 * The storefront logout keeps the session's attributes, so a customer's logout has to end the test session explicitly.
 * A guest's logout keeps it, because with `core.cart.logoutGuestAfterCheckout` the finish page logs every guest out.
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

        // a Store API logout with a context token has no session
        if ($request === null || !$request->hasSession(true)) {
            return;
        }

        // the customer imitation logs the current customer out first, but its admin goes on testing
        if ($request->attributes->get('_route') === 'frontend.account.login.imitate-customer') {
            return;
        }

        $session = $request->getSession();
        $markedSalesChannelId = $session->remove(CheckoutTestMode::SESSION_KEY);

        // the message belongs to the storefront that showed the bar, not to a later page after a Store API logout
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
