<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\TestOrder\Subscriber;

use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Checkout\TestOrder\TestOrderException;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\SessionContextTokenAccessor;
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

        $token = $request->headers->get(CheckoutTestMode::HEADER);

        if ($token === null) {
            return;
        }

        // a rejected token fails the request, so a test checkout never places a live order by mistake
        $this->tokenGenerator->verify($token, $context->getSalesChannelId());

        $context->addState(CheckoutTestMode::STATE);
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

        // A Store API request that takes its context from the storefront session (`sw-context-source: session`)
        // closed it after reading the token, and still belongs to its test session.
        if (!$request->attributes->getBoolean(SessionContextTokenAccessor::ATTRIBUTE_TOKEN_FROM_SESSION)) {
            return false;
        }

        // reading starts the closed session again, so it is closed again like SessionContextTokenAccessor does:
        // the native save handler locks the session for as long as it is open
        $isMarked = $session->get(CheckoutTestMode::SESSION_KEY) === $salesChannelId;
        $session->save();

        return $isMarked;
    }
}
