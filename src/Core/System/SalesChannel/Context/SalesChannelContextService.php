<?php declare(strict_types=1);

namespace Shopware\Core\System\SalesChannel\Context;

use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartCalculator;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Profiling\Profiler;
use Shopware\Core\System\SalesChannel\Event\SalesChannelContextCreatedEvent;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;

#[Package('framework')]
class SalesChannelContextService implements SalesChannelContextServiceInterface
{
    final public const CURRENCY_ID = 'currencyId';

    final public const LANGUAGE_ID = 'languageId';

    final public const CUSTOMER_ID = 'customerId';

    final public const CUSTOMER_GROUP_ID = 'customerGroupId';

    final public const BILLING_ADDRESS_ID = 'billingAddressId';

    final public const SHIPPING_ADDRESS_ID = 'shippingAddressId';

    final public const PAYMENT_METHOD_ID = 'paymentMethodId';

    final public const SHIPPING_METHOD_ID = 'shippingMethodId';

    final public const COUNTRY_ID = 'countryId';

    final public const COUNTRY_STATE_ID = 'countryStateId';

    final public const VERSION_ID = 'version-id';

    final public const PERMISSIONS = 'permissions';

    final public const DOMAIN_ID = 'domainId';

    final public const ORIGINAL_CONTEXT = 'originalContext';

    final public const IMITATING_USER_ID = 'imitatingUserId';

    /**
     * Holds the shipping and billing address of a visitor without a customer, see `ProspectiveCustomer`
     */
    final public const PROSPECTIVE_CUSTOMER = 'prospectiveCustomer';

    /**
     * @internal do not rely on this externally, use the rules from the context instead
     */
    final public const RULE_IDS = 'sw-rule-ids';

    /**
     * @internal do not rely on this externally, use the rules from the context instead
     */
    final public const AREA_RULE_IDS = 'sw-rule-area-ids';

    /**
     * @internal only used to assemble the context of an existing order from its own billing address.
     */
    final public const BILLING_ADDRESS = 'sw-billing-address';

    /**
     * @internal only used to assemble the context of an existing order from its own shipping address.
     */
    final public const SHIPPING_ADDRESS = 'sw-shipping-address';

    /**
     * @internal
     */
    public function __construct(
        private readonly AbstractSalesChannelContextFactory $factory,
        private readonly CartCalculator $cartCalculator,
        private readonly SalesChannelContextPersister $contextPersister,
        private readonly CartService $cartService,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly RequestStack $requestStack
    ) {
    }

    public function get(SalesChannelContextServiceParameters $parameters): SalesChannelContext
    {
        return Profiler::trace('sales-channel-context', function () use ($parameters): SalesChannelContext {
            $token = $parameters->getToken();
            $isNewToken = $parameters->isNewToken();

            $session = $isNewToken
                ? []
                : $this->contextPersister->load($token, $parameters->getSalesChannelId());

            if ($session['expired'] ?? false) {
                $token = Random::getAlphanumericString(32);
                $isNewToken = true;
            }

            if ($parameters->getLanguageId() !== null) {
                $session[self::LANGUAGE_ID] = $parameters->getLanguageId();
            }

            if ($parameters->getOverwriteCurrencyId() !== null) {
                $session[self::CURRENCY_ID] = $parameters->getOverwriteCurrencyId();
            } elseif ($parameters->getCurrencyId() !== null && !\array_key_exists(self::CURRENCY_ID, $session)) {
                $session[self::CURRENCY_ID] = $parameters->getCurrencyId();
            }

            if ($parameters->getDomainId() !== null) {
                $session[self::DOMAIN_ID] = $parameters->getDomainId();
            }

            if ($parameters->getOriginalContext() !== null) {
                $session[self::ORIGINAL_CONTEXT] = $parameters->getOriginalContext();
            }

            if ($parameters->getCustomerId() !== null) {
                $session[self::CUSTOMER_ID] = $parameters->getCustomerId();
            }

            if ($parameters->getImitatingUserId() !== null) {
                $session[self::IMITATING_USER_ID] = $parameters->getImitatingUserId();
            }

            $context = $this->createContext($token, $parameters, $session);

            if ($parameters->getOriginalContext()?->hasState(Context::ELASTICSEARCH_EXPLAIN_MODE)) {
                $context->addState(Context::ELASTICSEARCH_EXPLAIN_MODE);
            }

            $this->eventDispatcher->dispatch(new SalesChannelContextCreatedEvent($context, $token, $session));

            $currentRequest = $this->requestStack->getCurrentRequest();

            if ($currentRequest !== null) {
                // Update attributes and headers of the current request
                $currentRequest->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, $context->getContext());
                $currentRequest->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $context);
                $currentRequest->headers->set(PlatformRequest::HEADER_CONTEXT_TOKEN, $context->getToken());
            }

            // Only synchronize an initialized storefront session. Store API requests must remain stateless.
            $requestSession = $currentRequest?->hasSession(true) ? $currentRequest->getSession() : null;

            // Remove imitating user id from session, if there is no customer
            if ($requestSession && $context->getImitatingUserId() && !$context->getCustomerId()) {
                $requestSession->remove(PlatformRequest::ATTRIBUTE_IMITATING_USER_ID);
                $context->setImitatingUserId(null);
            }

            // Skip cart calculation on ESI sub-requests if it has already been done and its rules are in the session.
            // Fragments of error pages reuse the token of the page, but their session is not initialized.
            $esiRequest = $currentRequest?->attributes->has('_esi') ?? false;
            if (!$this->cartService->hasCart($token) || !$esiRequest || $requestSession === null || !$requestSession->has(self::RULE_IDS)) {
                // @deprecated tag:v6.8.0 - Permission will always be true
                $cart = $context->withPermissions(
                    [AbstractCartPersister::PERSIST_CART_ERROR_PERMISSION => Feature::isActive('DEFERRED_CART_ERRORS')],
                    fn (SalesChannelContext $context): Cart => $isNewToken
                        ? $this->cartCalculator->calculateNew($token, $context)
                        : $this->cartCalculator->calculateByToken($token, $context),
                );

                $this->cartService->setCart($cart);

                // the rule loader updates the rules in the context, save them to the session for later reuse
                $requestSession?->set(self::RULE_IDS, $context->getRuleIds());
                $requestSession?->set(self::AREA_RULE_IDS, $context->getAreaRuleIds());
            } else {
                $context->setRuleIds($requestSession->get(self::RULE_IDS));
                $context->setAreaRuleIds($requestSession->get(self::AREA_RULE_IDS) ?? []);
            }

            return $context;
        });
    }

    /**
     * @param array<string, mixed> $session
     */
    private function createContext(string $token, SalesChannelContextServiceParameters $parameters, array &$session): SalesChannelContext
    {
        // A stored selection can become unavailable after a sales channel configuration change. Explicit request options must still fail.
        $recoveredOptions = [];
        while (true) {
            try {
                return $this->factory->create($token, $parameters->getSalesChannelId(), $session);
            } catch (SalesChannelException $exception) {
                $staleOption = $this->getStalePersistedOption($exception, $parameters, $session);
                if ($staleOption === null || isset($recoveredOptions[$staleOption])) {
                    throw $exception;
                }

                unset($session[$staleOption]);
                if ($staleOption === self::CURRENCY_ID && $parameters->getCurrencyId() !== null) {
                    $session[self::CURRENCY_ID] = $parameters->getCurrencyId();
                }

                $customerId = $session[self::CUSTOMER_ID] ?? null;
                $this->contextPersister->save(
                    $token,
                    [$staleOption => null],
                    $parameters->getSalesChannelId(),
                    \is_string($customerId) ? $customerId : null,
                );
                $recoveredOptions[$staleOption] = true;
            }
        }
    }

    /**
     * @param array<string, mixed> $session
     */
    private function getStalePersistedOption(SalesChannelException $exception, SalesChannelContextServiceParameters $parameters, array $session): ?string
    {
        if ($exception->getErrorCode() === SalesChannelException::SALES_CHANNEL_LANGUAGE_NOT_AVAILABLE_EXCEPTION
            && $parameters->getLanguageId() === null
            && \array_key_exists(self::LANGUAGE_ID, $session)) {
            return self::LANGUAGE_ID;
        }

        if ($exception->getErrorCode() === SalesChannelException::CURRENCY_DOES_NOT_EXISTS_EXCEPTION
            && $parameters->getOverwriteCurrencyId() === null
            && \array_key_exists(self::CURRENCY_ID, $session)) {
            return self::CURRENCY_ID;
        }

        return null;
    }
}
