<?php declare(strict_types=1);

namespace Shopware\Storefront\Controller;

use Shopware\Core\Checkout\Customer\Exception\CustomerAuthThrottledException;
use Shopware\Core\Checkout\Order\Exception\GuestNotAuthenticatedException;
use Shopware\Core\Checkout\Order\Exception\WrongGuestCredentialsException;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Checkout\Order\SalesChannel\AbstractCancelOrderRoute;
use Shopware\Core\Checkout\Order\SalesChannel\AbstractOrderRoute;
use Shopware\Core\Checkout\Order\SalesChannel\AbstractSetPaymentOrderRoute;
use Shopware\Core\Checkout\Order\SalesChannel\OrderService;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractHandlePaymentMethodRoute;
use Shopware\Core\Framework\Adapter\Request\RequestParamHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Exception\InvalidUuidException;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Event\RouteRequest\CancelOrderRouteRequestEvent;
use Shopware\Storefront\Event\RouteRequest\HandlePaymentMethodRouteRequestEvent;
use Shopware\Storefront\Event\RouteRequest\SetPaymentOrderRouteRequestEvent;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoadedHook;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoader;
use Shopware\Storefront\Page\Account\Order\AccountOrderDetailPageLoadedHook;
use Shopware\Storefront\Page\Account\Order\AccountOrderDetailPageLoader;
use Shopware\Storefront\Page\Account\Order\AccountOrderPageLoadedHook;
use Shopware\Storefront\Page\Account\Order\AccountOrderPageLoader;
use Shopware\Storefront\Pagelet\Footer\FooterPageletLoaderInterface;
use Shopware\Storefront\Pagelet\Header\HeaderPageletLoaderInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal
 * Do not use direct or indirect repository calls in a controller. Always use a store-api route to get or put data
 */
#[Package('checkout')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class AccountOrderController extends StorefrontController
{
    /**
     * @internal
     */
    public function __construct(
        private readonly AccountOrderPageLoader $orderPageLoader,
        private readonly AccountEditOrderPageLoader $accountEditOrderPageLoader,
        private readonly AbstractContextSwitchRoute $contextSwitchRoute,
        private readonly AbstractCancelOrderRoute $cancelOrderRoute,
        private readonly AbstractSetPaymentOrderRoute $setPaymentOrderRoute,
        private readonly AbstractHandlePaymentMethodRoute $handlePaymentMethodRoute,
        private readonly EventDispatcherInterface $eventDispatcher,
        /**
         * @deprecated tag:v6.8.0 - Property `AccountOrderDetailPageLoader` will be removed
         */
        private readonly ?AccountOrderDetailPageLoader $orderDetailPageLoader,
        private readonly AbstractOrderRoute $orderRoute,
        private readonly SalesChannelContextServiceInterface $contextService,
        private readonly SystemConfigService $systemConfigService,
        private readonly OrderService $orderService,
        private readonly HeaderPageletLoaderInterface $headerPageletLoader,
        private readonly FooterPageletLoaderInterface $footerPageletLoader,
    ) {
    }

    #[Route(
        path: '/account/order',
        name: 'frontend.account.order.page',
        options: ['seo' => false],
        defaults: [
            'XmlHttpRequest' => true,
            PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED => true,
            PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED_ALLOW_GUEST => true,
            PlatformRequest::ATTRIBUTE_NO_STORE => true,
        ],
        methods: [Request::METHOD_GET, Request::METHOD_POST]
    )]
    public function orderOverview(Request $request, SalesChannelContext $context): Response
    {
        $page = $this->orderPageLoader->load($request, $context);

        $this->hook(new AccountOrderPageLoadedHook($page, $context));

        return $this->renderStorefront('@Storefront/storefront/page/account/order-history/index.html.twig', ['page' => $page]);
    }

    #[Route(
        path: '/account/order/cancel',
        name: 'frontend.account.order.cancel',
        methods: [Request::METHOD_POST]
    )]
    public function cancelOrder(Request $request, SalesChannelContext $context): Response
    {
        $cancelOrderRequestData = [
            'orderId' => RequestParamHelper::get($request, 'orderId'),
            'transition' => 'cancel',
        ];

        $cancelOrderRequest = $request->duplicate(null, $cancelOrderRequestData);
        $event = new CancelOrderRouteRequestEvent($request, $cancelOrderRequest, $context);
        $this->eventDispatcher->dispatch($event);

        $this->cancelOrderRoute->cancel($event->getStoreApiRequest(), $context);

        if ($context->getCustomer() && $context->getCustomer()->getGuest() === true) {
            return $this->redirectToRoute(
                'frontend.account.order.single.page',
                [
                    'deepLinkCode' => RequestParamHelper::get($request, 'deepLinkCode'),
                ]
            );
        }

        return $this->redirectToRoute('frontend.account.order.page');
    }

    #[Route(
        path: '/account/order/{deepLinkCode}',
        name: 'frontend.account.order.single.page',
        options: ['seo' => false],
        defaults: [PlatformRequest::ATTRIBUTE_NO_STORE => true],
        methods: [Request::METHOD_GET, Request::METHOD_POST]
    )]
    public function orderSingleOverview(Request $request, SalesChannelContext $context): Response
    {
        try {
            $page = $this->orderPageLoader->load($request, $context);

            $this->hook(new AccountOrderPageLoadedHook($page, $context));
        } catch (GuestNotAuthenticatedException|WrongGuestCredentialsException|CustomerAuthThrottledException $exception) {
            // Submitted credentials for an unknown or expired deep link also need the error
            $credentialsSubmitted = RequestParamHelper::get($request, 'email') && RequestParamHelper::get($request, 'zipcode');

            return $this->redirectToRoute(
                'frontend.account.guest.login.page',
                [
                    'redirectTo' => 'frontend.account.order.single.page',
                    'redirectParameters' => ['deepLinkCode' => $request->attributes->get('deepLinkCode')],
                    'loginError' => $exception instanceof WrongGuestCredentialsException
                        || ($exception instanceof GuestNotAuthenticatedException && $credentialsSubmitted),
                    'waitTime' => ($exception instanceof CustomerAuthThrottledException) ? $exception->getWaitTime() : '',
                ]
            );
        }

        return $this->renderStorefront('@Storefront/storefront/page/account/order-history/index.html.twig', ['page' => $page]);
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed without replacement
     */
    #[Route(
        path: '/widgets/account/order/detail/{id}',
        name: 'widgets.account.order.detail',
        options: ['seo' => false],
        defaults: ['XmlHttpRequest' => true, PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED => true],
        methods: [Request::METHOD_GET]
    )]
    public function ajaxOrderDetail(Request $request, SalesChannelContext $context): Response
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            'Route "widgets.account.order.detail" is deprecated and will be removed in v6.8.0.0 without replacement.',
        );

        // The loader service is removed only in v6.8.0.0 mode, which the deprecation check above rejects.
        \assert($this->orderDetailPageLoader !== null);
        $page = $this->orderDetailPageLoader->load($request, $context);

        $this->hook(new AccountOrderDetailPageLoadedHook($page, $context));

        $response = $this->renderStorefront('@Storefront/storefront/page/account/order-history/order-detail-list.html.twig', [
            'orderDetails' => $page->getLineItems(),
            'orderId' => $page->getOrder()->getId(),
            'page' => $page,
        ]);

        $response->headers->set('x-robots-tag', 'noindex');

        return $response;
    }

    #[Route(
        path: '/account/order/edit/{orderId}',
        name: 'frontend.account.edit-order.page',
        defaults: [
            PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED => true,
            PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED_ALLOW_GUEST => true,
            PlatformRequest::ATTRIBUTE_NO_STORE => true,
        ],
        methods: [Request::METHOD_GET]
    )]
    public function editOrder(string $orderId, Request $request, SalesChannelContext $context): Response
    {
        try {
            $order = $this->orderRoute->load($request, $context, new Criteria([$orderId]))->getOrders()->getEntities()->first();
        } catch (InvalidUuidException) {
            $order = null;
        }

        if ($order === null) {
            $this->addFlash(self::DANGER, $this->trans('error.' . OrderException::ORDER_ORDER_NOT_FOUND_CODE));

            return $this->redirectToRoute('frontend.account.order.page');
        }

        if ($context->getCurrencyId() !== $order->getCurrencyId()) {
            $this->contextSwitchRoute->switchContext(
                new RequestDataBag([SalesChannelContextService::CURRENCY_ID => $order->getCurrencyId()]),
                $context
            );

            return $this->redirectToRoute('frontend.account.edit-order.page', ['orderId' => $orderId]);
        }

        $mostCurrentDelivery = $order->getPrimaryOrderDelivery();

        if (!Feature::isActive('v6.8.0.0')) {
            $mostCurrentDelivery = $order->getDeliveries()?->last();
        }

        if ($mostCurrentDelivery !== null
            && $context->getShippingMethod()->getId() !== $mostCurrentDelivery->getShippingMethodId()
        ) {
            try {
                $this->contextSwitchRoute->switchContext(
                    new RequestDataBag([SalesChannelContextService::SHIPPING_METHOD_ID => $mostCurrentDelivery->getShippingMethodId()]),
                    $context
                );

                return $this->redirectToRoute('frontend.account.edit-order.page', ['orderId' => $orderId]);
            } catch (ConstraintViolationException) {
                // the shipping method is no longer available in the sales channel, the order can still be paid without the switch
            }
        }

        try {
            $page = $this->accountEditOrderPageLoader->load($request, $context);
        } catch (OrderException $exception) {
            $this->addFlash(
                self::DANGER,
                $this->trans('error.' . $exception->getErrorCode(), ['%orderNumber%' => $order->getOrderNumber()])
            );

            return $this->redirectToRoute('frontend.account.order.page');
        }

        $this->hook(new AccountEditOrderPageLoadedHook($page, $context));

        if ($page->isPaymentChangeable() === false) {
            if ($this->systemConfigService->getBool('core.cart.enableOrderRefunds', $context->getSalesChannelId())) {
                $this->addFlash(self::DANGER, $this->trans('account.editOrderPaymentNotChangeableWithRefunds'));
            } else {
                $this->addFlash(self::DANGER, $this->trans('account.editOrderPaymentNotChangeable'));
            }
        }

        $page->setErrorCode($request->query->get('error-code'));

        $header = $this->headerPageletLoader->load($request, $context);
        $footer = $this->footerPageletLoader->load($request, $context);

        return $this->renderStorefront('@Storefront/storefront/page/account/order/index.html.twig', [
            'page' => $page,
            'header' => $header,
            'footer' => $footer,
        ]);
    }

    #[Route(
        path: '/account/order/payment/{orderId}',
        name: 'frontend.account.edit-order.change-payment-method',
        methods: [Request::METHOD_POST]
    )]
    public function orderChangePayment(string $orderId, Request $request, SalesChannelContext $context): Response
    {
        $paymentMethodId = RequestParamHelper::get($request, 'paymentMethodId');

        // @deprecated tag:v6.8.0 - remove this if block, the edit order page selects the payment method of the order
        if (!Feature::isActive('v6.8.0.0')) {
            $this->contextSwitchRoute->switchContext(
                new RequestDataBag(
                    [
                        SalesChannelContextService::PAYMENT_METHOD_ID => $paymentMethodId,
                    ]
                ),
                $context
            );
        }

        return $this->redirectToRoute('frontend.account.edit-order.page', [
            'orderId' => $orderId,
            'paymentMethodId' => $paymentMethodId,
        ]);
    }

    #[Route(
        path: '/account/order/update/{orderId}',
        name: 'frontend.account.edit-order.update-order',
        methods: [Request::METHOD_POST]
    )]
    public function updateOrder(string $orderId, Request $request, SalesChannelContext $context): Response
    {
        $finishUrl = $this->generateUrl('frontend.checkout.finish.page', [
            'orderId' => $orderId,
            'changedPayment' => true,
        ]);

        $criteria = new Criteria([$orderId]);
        $criteria->addAssociation('transactions.stateMachineState');
        $order = $this->orderRoute->load($request, $context, $criteria)->getOrders()->getEntities()->first();

        if ($order === null) {
            throw OrderException::orderNotFound($orderId);
        }

        if (!$this->orderService->isPaymentChangeableByTransactionState($order)) {
            throw OrderException::paymentMethodNotChangeable();
        }

        if ($context->getCurrencyId() !== $order->getCurrencyId()) {
            $this->contextSwitchRoute->switchContext(
                new RequestDataBag([SalesChannelContextService::CURRENCY_ID => $order->getCurrencyId()]),
                $context
            );

            $context = $this->contextService->get(
                new SalesChannelContextServiceParameters(
                    $context->getSalesChannelId(),
                    $context->getToken(),
                    $context->getLanguageId()
                )
            );
        }

        $errorUrl = $this->generateUrl('frontend.account.edit-order.page', ['orderId' => $orderId]);

        $setPaymentRequestData = array_merge($request->request->all(), ['orderId' => $orderId]);
        $setPaymentRequest = $request->duplicate(null, $setPaymentRequestData);

        $setPaymentOrderRouteRequestEvent = new SetPaymentOrderRouteRequestEvent($request, $setPaymentRequest, $context);
        $this->eventDispatcher->dispatch($setPaymentOrderRouteRequestEvent);

        $this->setPaymentOrderRoute->setPayment($setPaymentOrderRouteRequestEvent->getStoreApiRequest(), $context);

        $handlePaymentRequestData = array_merge($request->request->all(), [
            'orderId' => $orderId,
            'finishUrl' => $finishUrl,
            'errorUrl' => $errorUrl,
        ]);

        $handlePaymentRequest = $request->duplicate(null, $handlePaymentRequestData);

        $handlePaymentMethodRouteRequestEvent = new HandlePaymentMethodRouteRequestEvent($request, $handlePaymentRequest, $context);
        $this->eventDispatcher->dispatch($handlePaymentMethodRouteRequestEvent);

        try {
            $routeResponse = $this->handlePaymentMethodRoute->load(
                $handlePaymentMethodRouteRequestEvent->getStoreApiRequest(),
                $context
            );
            $response = $routeResponse->getRedirectResponse();
        } catch (PaymentException) {
            return $this->forwardToRoute(
                'frontend.checkout.finish.page',
                ['orderId' => $orderId, 'changedPayment' => true, 'paymentFailed' => true]
            );
        }

        return $response ?? $this->redirectToRoute(
            'frontend.checkout.finish.page',
            ['orderId' => $orderId, 'changedPayment' => true]
        );
    }
}
