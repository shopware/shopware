<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Order\SalesChannel;

use Psr\Clock\ClockInterface;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Customer\SalesChannel\AccountService;
use Shopware\Core\Checkout\Customer\Service\EmailIdnConverter;
use Shopware\Core\Checkout\Customer\Service\GuestAuthenticator;
use Shopware\Core\Checkout\Order\Event\OrderCriteriaEvent;
use Shopware\Core\Checkout\Order\Extension\OrderRouteExtension;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Framework\Adapter\Database\ReplicaConnection;
use Shopware\Core\Framework\Adapter\Request\RequestParamHelper;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimitKey;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Package('checkout')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]])]
class OrderRoute extends AbstractOrderRoute
{
    /**
     * @internal
     *
     * @param EntityRepository<OrderCollection> $orderRepository
     */
    public function __construct(
        private readonly EntityRepository $orderRepository,
        private readonly OrderPromotionPaymentChecker $promotionPaymentChecker,
        private readonly RateLimiter $rateLimiter,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly AccountService $accountService,
        private readonly GuestAuthenticator $guestAuthenticator,
        private readonly ClockInterface $clock,
        private readonly ExtensionDispatcher $extensions,
        private readonly int $deepLinkExpireDays = 30,
    ) {
    }

    public function getDecorated(): AbstractOrderRoute
    {
        throw new DecorationPatternException(self::class);
    }

    #[Route(
        path: '/store-api/order',
        name: 'store-api.order',
        defaults: [PlatformRequest::ATTRIBUTE_ENTITY => OrderDefinition::ENTITY_NAME],
        methods: [Request::METHOD_GET, Request::METHOD_POST]
    )]
    public function load(Request $request, SalesChannelContext $context, Criteria $criteria): OrderRouteResponse
    {
        return $this->extensions->publish(
            name: OrderRouteExtension::NAME,
            extension: new OrderRouteExtension($request, $context, $criteria),
            function: $this->_load(...),
        );
    }

    private function _load(Request $request, SalesChannelContext $context, Criteria $criteria): OrderRouteResponse
    {
        ReplicaConnection::ensurePrimary();

        $criteria->addFilter(new EqualsFilter('order.salesChannelId', $context->getSalesChannelId()));

        $criteria->getAssociation('documents')
            ->addFilter(new EqualsFilter('config.displayInCustomerAccount', 'true'))
            ->addFilter(new EqualsFilter('sent', true));

        $criteria->addAssociations(['billingAddress', 'orderCustomer.customer', 'primaryOrderDelivery']);

        if (!Feature::isActive('v6.8.0.0')) {
            $criteria->addAssociation('deliveries');
        }

        $deepLinkFilter = \current(array_filter(
            $criteria->getFilters(),
            static fn (Filter $filter): bool => $filter instanceof EqualsFilter && ($filter->getField() === 'order.deepLinkCode' || $filter->getField() === 'deepLinkCode')
        )) ?: null;

        \assert($deepLinkFilter === null || $deepLinkFilter instanceof EqualsFilter);

        if ($context->getCustomer()) {
            $criteria->addFilter(new EqualsFilter('order.orderCustomer.customerId', $context->getCustomerId()));
        } elseif ($deepLinkFilter === null) {
            // @deprecated tag:v6.8.0 - remove this if block
            if (!Feature::isActive('v6.8.0.0')) {
                throw CartException::customerNotLoggedIn(); // @phpstan-ignore shopware.domainException
            }
            throw OrderException::customerNotLoggedIn();
        }

        $this->eventDispatcher->dispatch(new OrderCriteriaEvent($criteria, $context));

        $orderResult = $this->orderRepository->search($criteria, $context->getContext());
        $orders = $orderResult->getEntities();

        // remove old orders only if there is a deeplink filter
        if ($deepLinkFilter !== null) {
            $orders = $this->filterOldOrders($orders);
        }

        // Handle guest authentication if deeplink is set
        if ($deepLinkFilter !== null && !$context->getCustomer()) {
            try {
                $cacheKey = RateLimitKey::getIdentifierKey((string) $deepLinkFilter->getValue()) . '-' . RateLimitKey::getNetworkKey($request->getClientIp());

                $this->rateLimiter->ensureAccepted(RateLimiter::GUEST_LOGIN, $cacheKey);
            } catch (RateLimitExceededException $exception) {
                throw OrderException::customerAuthThrottledException($exception->getWaitTime(), $exception);
            }

            $order = $orders->first();

            if ($order === null) {
                throw OrderException::guestNotAuthenticated();
            }

            if (Feature::isActive('v6.8.0.0')) {
                // feature flag due to different exceptions
                $this->guestAuthenticator->validate($order, $request);
            } else {
                $this->checkGuestAuth($order, $request);
            }

            if (RequestParamHelper::get($request, 'login') && $customerId = $order->getOrderCustomer()?->getCustomerId()) {
                $newContextToken = $this->accountService->loginById($customerId, $context);
            }
        }

        if (isset($cacheKey)) {
            $this->rateLimiter->reset(RateLimiter::GUEST_LOGIN, $cacheKey);
        }

        $response = new OrderRouteResponse($orderResult);
        $checkPromotion = $request->query->has('checkPromotion')
            ? $request->query->getBoolean('checkPromotion')
            : $request->request->getBoolean('checkPromotion');

        if ($checkPromotion) {
            foreach ($orders as $order) {
                $response->addPaymentChangeable([$order->getId() => $this->promotionPaymentChecker->isPaymentChangeable($order, $context->getContext())]);
            }
        }

        if (isset($newContextToken)) {
            $response->headers->set(PlatformRequest::HEADER_CONTEXT_TOKEN, $newContextToken);
        }

        return $response;
    }

    private function filterOldOrders(OrderCollection $orders): OrderCollection
    {
        // Search with deepLinkCode needs updatedAt Filter
        $latestOrderDate = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify(-abs($this->deepLinkExpireDays) . ' Day');

        return $orders->filter(static fn (OrderEntity $order): bool => $order->getCreatedAt() > $latestOrderDate || $order->getUpdatedAt() > $latestOrderDate);
    }

    /**
     * @deprecated tag:v6.8.0 - was replaced by GuestAuthenticator::validateGuestAuthentication
     */
    private function checkGuestAuth(?OrderEntity $order, Request $request): void
    {
        if ($order === null) {
            throw OrderException::guestNotAuthenticated();
        }

        $orderCustomer = $order->getOrderCustomer();
        if ($orderCustomer === null) {
            throw CartException::customerNotLoggedIn(); // @phpstan-ignore shopware.domainException
        }

        $guest = $orderCustomer->getCustomer() !== null && $orderCustomer->getCustomer()->getGuest();
        // Throw exception when customer is not guest
        if (!$guest) {
            throw CartException::customerNotLoggedIn(); // @phpstan-ignore shopware.domainException
        }

        // Verify email and zip code with this order
        $email = RequestParamHelper::get($request, 'email', false);
        $zipcode = RequestParamHelper::get($request, 'zipcode', false);

        if ($email && $zipcode) {
            $billingZipCode = $order->getBillingAddress()?->getZipcode();
            if ($billingZipCode === null
                || !\is_string($email)
                || !\is_string($zipcode)
                || strtolower(EmailIdnConverter::encode($email)) !== strtolower(EmailIdnConverter::encode($orderCustomer->getEmail()))
                || strtoupper($zipcode) !== strtoupper($billingZipCode)) {
                throw OrderException::wrongGuestCredentials();
            }
        } else {
            throw OrderException::guestNotAuthenticated();
        }
    }
}
