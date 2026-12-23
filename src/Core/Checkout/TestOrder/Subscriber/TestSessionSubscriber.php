<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\TestOrder\Subscriber;

use Shopware\Core\Checkout\Cart\Event\CartContextHashEvent;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Checkout\TestOrder\TestOrderException;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\SessionContextTokenAccessor;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Event\SalesChannelContextCreatedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Gives every sales channel context of a test session the {@see CheckoutTestMode::STATE} state:
 * the storefront session marked for the context's sales channel, or a valid token in the Store API header.
 *
 * @internal
 */
#[Package('checkout')]
final readonly class TestSessionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private RequestStack $requestStack,
        private TestSessionTokenGenerator $tokenGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SalesChannelContextCreatedEvent::class => 'onContextCreated',
            CartContextHashEvent::class => 'onCartContextHash',
        ];
    }

    /**
     * @throws TestOrderException when the request carries an invalid, expired or foreign token
     */
    public function onContextCreated(SalesChannelContextCreatedEvent $event): void
    {
        $request = $this->requestStack->getMainRequest();

        if ($request === null) {
            return;
        }

        $context = $event->getSalesChannelContext();

        if ($this->isMarked($request, $context->getSalesChannelId())) {
            $context->addState(CheckoutTestMode::STATE);

            return;
        }

        $token = $request->headers->get(PlatformRequest::HEADER_TEST_SESSION);

        if ($token === null) {
            return;
        }

        // a rejected token fails the request, so a test checkout never places a live order by mistake
        $this->tokenGenerator->verify($token, $context->getSalesChannelId());

        $context->addState(CheckoutTestMode::STATE);
    }

    /**
     * An order from a confirm page rendered in the other mode fails. Live carts keep the hash they had before.
     */
    public function onCartContextHash(CartContextHashEvent $event): void
    {
        if ($event->getSalesChannelContext()->hasState(CheckoutTestMode::STATE)) {
            $event->getHashStruct()->addArrayExtension(CheckoutTestMode::STATE, ['isTest' => true]);
        }
    }

    private function isMarked(Request $request, string $salesChannelId): bool
    {
        // a session is never created for this: the Store API stays stateless
        $session = $request->hasSession(true) ? $request->getSession() : null;

        if ($session === null) {
            return false;
        }

        if ($session->isStarted()) {
            return $session->get(CheckoutTestMode::SESSION_KEY) === $salesChannelId;
        }

        // a Store API request with `sw-context-source: session` has closed the session after reading its token
        if (!$request->attributes->getBoolean(SessionContextTokenAccessor::ATTRIBUTE_TOKEN_FROM_SESSION)) {
            return false;
        }

        // reading reopened the session; save it, because an open session stays locked
        $isMarked = $session->get(CheckoutTestMode::SESSION_KEY) === $salesChannelId;
        $session->save();

        return $isMarked;
    }
}
