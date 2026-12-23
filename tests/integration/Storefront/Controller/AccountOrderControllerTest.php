<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Controller;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Checkout\Order\SalesChannel\OrderService;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\State;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Script\Debugging\ScriptTraces;
use Shopware\Core\Framework\Test\TestCaseBase\CountryAddToSalesChannelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Integration\Traits\OrderFixture;
use Shopware\Core\Test\TestDefaults;
use Shopware\Storefront\Event\RouteRequest\OrderRouteRequestEvent;
use Shopware\Storefront\Event\StorefrontRenderEvent;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoadedHook;
use Shopware\Storefront\Page\Account\Order\AccountOrderDetailPageLoadedHook;
use Shopware\Storefront\Page\Account\Order\AccountOrderPageLoadedHook;
use Shopware\Storefront\Test\Controller\StorefrontControllerTestBehaviour;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class AccountOrderControllerTest extends TestCase
{
    use CountryAddToSalesChannelTestBehaviour;
    use IntegrationTestBehaviour;
    use OrderFixture;
    use StorefrontControllerTestBehaviour;

    /**
     * @var EntityRepository<SalesChannelCollection>
     */
    private EntityRepository $salesChannelRepository;

    /**
     * @var EntityRepository<OrderCollection>
     */
    private EntityRepository $orderRepository;

    /**
     * @var EntityRepository<ProductCollection>
     */
    private EntityRepository $productRepository;

    protected function setUp(): void
    {
        $this->addCountriesToSalesChannel();
        $this->salesChannelRepository = static::getContainer()->get('sales_channel.repository');
        $this->orderRepository = static::getContainer()->get('order.repository');
        $this->productRepository = static::getContainer()->get('product.repository');
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed without replacement
     */
    public function testAjaxOrderDetail(): void
    {
        // the route throws under the flag (triggerDeprecationOrThrow), leaving the render-event assertions unreached
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);
        $browser = $this->login($customer->getEmail());

        $orderId = Uuid::randomHex();
        $orderData = $this->getOrderData($orderId, $context);
        $orderData[0]['orderCustomer']['customer'] = ['id' => $customer->getId()];

        $criteria = new Criteria();
        $criteria
            ->addFilter(new EqualsFilter('typeId', Defaults::SALES_CHANNEL_TYPE_STOREFRONT))
            ->addFilter(new EqualsFilter('active', true))
            ->addFilter(new EqualsFilter('domains.url', $_SERVER['APP_URL']));

        $salesChannel = $this->salesChannelRepository->search($criteria, $context)->getEntities()->first();

        if ($salesChannel !== null) {
            $orderData[0]['salesChannelId'] = $salesChannel->getId();
        }

        $productId = $this->createProduct($context);
        $orderData[0]['lineItems'][0]['identifier'] = $productId;
        $orderData[0]['lineItems'][0]['productId'] = $productId;

        $this->orderRepository->create($orderData, $context);

        $renderEvent = null;
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            StorefrontRenderEvent::class,
            static function (StorefrontRenderEvent $event) use (&$renderEvent): void {
                $renderEvent = $event;
            },
            true
        );

        $browser->request('GET', $_SERVER['APP_URL'] . '/widgets/account/order/detail/' . $orderId);

        static::assertInstanceOf(StorefrontRenderEvent::class, $renderEvent);
        $orderLineItemCollection = $renderEvent->getParameters()['orderDetails'];
        static::assertInstanceOf(OrderLineItemCollection::class, $orderLineItemCollection);
        foreach ($orderLineItemCollection as $orderLineItemEntity) {
            static::assertNull($orderLineItemEntity->getProduct());
        }

        EventHookDispatcher::fromContainer(static::getContainer())->on(OrderRouteRequestEvent::class, static function (OrderRouteRequestEvent $event): void {
            $event->getCriteria()->addAssociation('lineItems.product');
        });

        $renderEvent = null;
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            StorefrontRenderEvent::class,
            static function (StorefrontRenderEvent $event) use (&$renderEvent): void {
                $renderEvent = $event;
            },
            true
        );

        $browser->request('GET', $_SERVER['APP_URL'] . '/widgets/account/order/detail/' . $orderId);

        static::assertInstanceOf(StorefrontRenderEvent::class, $renderEvent);
        $orderLineItemCollection = $renderEvent->getParameters()['orderDetails'];
        static::assertInstanceOf(OrderLineItemCollection::class, $orderLineItemCollection);
        foreach ($orderLineItemCollection as $orderLineItemEntity) {
            static::assertNotNull($orderLineItemEntity->getProduct());
        }
    }

    public function testGuestCustomerGetsRedirectedToAuth(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context, true);
        $browser = $this->login($customer->getEmail());

        $orderId = Uuid::randomHex();
        $orderData = $this->getOrderData($orderId, $context);
        $orderData[0]['orderCustomer']['customer']['id'] = $customer->getId();
        $orderData[0]['orderNumber'] = 'order-number';

        $criteria = new Criteria();
        $criteria
            ->addFilter(new EqualsFilter('typeId', Defaults::SALES_CHANNEL_TYPE_STOREFRONT))
            ->addFilter(new EqualsFilter('active', true))
            ->addFilter(new EqualsFilter('domains.url', $_SERVER['APP_URL']));

        $salesChannel = $this->salesChannelRepository->search($criteria, $context)->getEntities()->first();
        if ($salesChannel !== null) {
            $orderData[0]['salesChannelId'] = $salesChannel->getId();
        }

        $productId = $this->createProduct($context);
        $orderData[0]['lineItems'][0]['identifier'] = $productId;
        $orderData[0]['lineItems'][0]['productId'] = $productId;

        $this->orderRepository->create($orderData, $context);

        $browser->followRedirects();

        $renderEvent = null;
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            StorefrontRenderEvent::class,
            static function (StorefrontRenderEvent $event) use (&$renderEvent): void {
                $renderEvent = $event;
            },
            true
        );

        $browser->request('GET', $_SERVER['APP_URL'] . '/account/order/' . $orderData[0]['deepLinkCode']);

        static::assertInstanceOf(StorefrontRenderEvent::class, $renderEvent);
        $data = $renderEvent->getParameters();
        static::assertSame('frontend.account.order.single.page', $data['redirectTo']);
        static::assertSame('BwvdEInxOHBbwfRw6oHF1Q_orfYeo9RY', $data['redirectParameters']['deepLinkCode']);

        $browser->request(
            'POST',
            $_SERVER['APP_URL'] . '/account/order/' . $orderData[0]['deepLinkCode'],
            $this->tokenize('frontend.account.login', [
                'email' => $customer->getEmail(),
                'zipcode' => $orderData[0]['orderCustomer']['customer']['addresses'][0]['zipcode'],
            ])
        );

        $response = $browser->getResponse();

        static::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testEditOrderWithDifferentSalesChannelContextShippingMethodRestoresOrderShippingMethod(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);

        $orderId = Uuid::randomHex();
        $orderData = $this->getOrderData($orderId, $context);
        $orderData[0]['orderCustomer']['customer']['id'] = $customer->getId();
        $orderData[0]['orderCustomer']['customer']['guest'] = false;
        $orderData[0]['orderNumber'] = 'order-number';
        $orderData[0]['primaryOrderDeliveryId'] = $orderData[0]['deliveries'][0]['id'];

        $criteria = new Criteria();
        $criteria
            ->addFilter(new EqualsFilter('typeId', Defaults::SALES_CHANNEL_TYPE_STOREFRONT))
            ->addFilter(new EqualsFilter('active', true))
            ->addFilter(new EqualsFilter('domains.url', $_SERVER['APP_URL']));

        $salesChannel = $this->salesChannelRepository->search($criteria, $context)->getEntities()->first();
        static::assertNotNull($salesChannel);

        $orderData[0]['salesChannelId'] = $salesChannel->getId();

        $productId = $this->createProduct($context);
        $orderData[0]['lineItems'][0]['identifier'] = $productId;
        $orderData[0]['lineItems'][0]['productId'] = $productId;

        $this->orderRepository->create($orderData, $context);

        // Change default SalesChannel ShippingMethod to another than the ordered one
        $orderShippingMethodId = $orderData[0]['deliveries'][0]['shippingMethodId'];
        $criteria = new Criteria();
        $criteria->setLimit(1);
        $criteria->addFilter(
            new NotEqualsFilter('id', $orderShippingMethodId),
            new EqualsFilter('active', true)
        );
        $differentShippingMethodId = static::getContainer()->get('shipping_method.repository')->searchIds($criteria, $context)->firstId();
        static::assertNotNull($differentShippingMethodId);
        static::assertNotSame($orderShippingMethodId, $differentShippingMethodId);
        $this->salesChannelRepository->update([
            [
                'id' => $salesChannel->getId(),
                'shippingMethodId' => $differentShippingMethodId,
                'shippingMethods' => [
                    [
                        'id' => $differentShippingMethodId,
                    ],
                    [
                        'id' => $orderShippingMethodId,
                    ],
                ],
            ],
        ], $context);

        $browser = $this->login($customer->getEmail());
        $browser->followRedirects();

        $renderEvent = null;
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            StorefrontRenderEvent::class,
            static function (StorefrontRenderEvent $event) use (&$renderEvent): void {
                $renderEvent = $event;
            },
            true
        );

        // Load home page to verify the saleschannel got a different shipping method from the ordered one
        $browser->request(
            'GET',
            $_SERVER['APP_URL'] . '/'
        );

        static::assertInstanceOf(StorefrontRenderEvent::class, $renderEvent);
        static::assertSame($differentShippingMethodId, $renderEvent->getSalesChannelContext()->getShippingMethod()->getId());

        $renderEvent = null;
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            StorefrontRenderEvent::class,
            static function (StorefrontRenderEvent $event) use (&$renderEvent): void {
                $renderEvent = $event;
            },
            true
        );

        // Test that the order edit page switches the SalesChannelContext Shipping method to the order one
        $browser->request(
            'GET',
            $_SERVER['APP_URL'] . '/account/order/edit/' . $orderData[0]['id']
        );

        static::assertInstanceOf(StorefrontRenderEvent::class, $renderEvent);
        static::assertSame($orderShippingMethodId, $renderEvent->getSalesChannelContext()->getShippingMethod()->getId());
    }

    public function testAccountOrderPageLoadedScriptsAreExecuted(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);
        $browser = $this->login($customer->getEmail());

        $browser->request(
            'GET',
            '/account/order'
        );
        $response = $browser->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $traces = $browser->getContainer()->get(ScriptTraces::class)->getTraces();

        static::assertArrayHasKey(AccountOrderPageLoadedHook::HOOK_NAME, $traces);
    }

    public function testAccountOrderPageLoadedScriptsAreExecutedForDeeplinkedPage(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);

        $orderId = Uuid::randomHex();
        $orderData = $this->getOrderData($orderId, $context);
        $orderData[0]['orderCustomer']['customer']['id'] = $customer->getId();
        $orderData[0]['orderCustomer']['customer']['guest'] = false;

        $this->orderRepository->create($orderData, $context);

        $browser = $this->login($customer->getEmail());

        $browser->request(
            'GET',
            '/account/order/' . $orderData[0]['deepLinkCode']
        );
        $response = $browser->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $traces = $browser->getContainer()->get(ScriptTraces::class)->getTraces();

        static::assertArrayHasKey(AccountOrderPageLoadedHook::HOOK_NAME, $traces);
    }

    public function testOrderOverviewShowsCancelActionOnlyForOpenOrders(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);

        $openOrderId = Uuid::randomHex();
        $openOrderData = $this->getOrderData($openOrderId, $context);
        $openOrderData[0]['orderCustomer']['customer']['id'] = $customer->getId();
        $openOrderData[0]['orderCustomer']['customer']['guest'] = false;
        $openOrderData[0]['salesChannelId'] = $this->getStorefrontSalesChannelId($context);
        $openOrderData[0]['deepLinkCode'] = Uuid::randomHex();

        $completedOrderId = Uuid::randomHex();
        $completedOrderData = $this->getOrderData($completedOrderId, $context);
        $completedOrderData[0]['orderCustomer']['customer']['id'] = $customer->getId();
        $completedOrderData[0]['orderCustomer']['customer']['guest'] = false;
        $completedOrderData[0]['salesChannelId'] = $this->getStorefrontSalesChannelId($context);
        $completedOrderData[0]['deepLinkCode'] = Uuid::randomHex();
        $completedOrderData[0]['stateId'] = $this->getStateMachineState(OrderStates::STATE_MACHINE, OrderStates::STATE_COMPLETED);

        $this->orderRepository->create([$openOrderData[0]], $context);
        $this->orderRepository->create([$completedOrderData[0]], $context);

        static::getContainer()->get(SystemConfigService::class)->set('core.cart.enableOrderRefunds', true);

        $browser = $this->login($customer->getEmail());
        $browser->request('GET', '/account/order');

        $response = $browser->getResponse();
        $content = (string) $response->getContent();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), $content);
        static::assertStringContainsString('cancelOrderModal-' . $openOrderId, $content);
        static::assertStringNotContainsString('cancelOrderModal-' . $completedOrderId, $content);
    }

    public function testEditOrderPageShowsCancelActionOnlyForOpenOrders(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);

        $openOrderId = Uuid::randomHex();
        $openOrderData = $this->getOrderData($openOrderId, $context);
        $openOrderData[0]['orderCustomer']['customer']['id'] = $customer->getId();
        $openOrderData[0]['orderCustomer']['customer']['guest'] = false;
        $openOrderData[0]['salesChannelId'] = $this->getStorefrontSalesChannelId($context);
        $openOrderData[0]['deepLinkCode'] = Uuid::randomHex();

        $completedOrderId = Uuid::randomHex();
        $completedOrderData = $this->getOrderData($completedOrderId, $context);
        $completedOrderData[0]['orderCustomer']['customer']['id'] = $customer->getId();
        $completedOrderData[0]['orderCustomer']['customer']['guest'] = false;
        $completedOrderData[0]['salesChannelId'] = $this->getStorefrontSalesChannelId($context);
        $completedOrderData[0]['deepLinkCode'] = Uuid::randomHex();
        $completedOrderData[0]['stateId'] = $this->getStateMachineState(OrderStates::STATE_MACHINE, OrderStates::STATE_COMPLETED);

        $this->orderRepository->create([$openOrderData[0]], $context);
        $this->orderRepository->create([$completedOrderData[0]], $context);

        static::getContainer()->get(SystemConfigService::class)->set('core.cart.enableOrderRefunds', true);

        $browser = $this->login($customer->getEmail());

        $browser->request('GET', '/account/order/edit/' . $openOrderId);
        $openContent = (string) $browser->getResponse()->getContent();

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), $openContent);
        static::assertStringContainsString('edit-order-cancel-order-modal-toggle-btn', $openContent);

        $browser->request('GET', '/account/order/edit/' . $completedOrderId);
        $completedContent = (string) $browser->getResponse()->getContent();

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), $completedContent);
        static::assertStringNotContainsString('edit-order-cancel-order-modal-toggle-btn', $completedContent);
    }

    public function testEditOrderPagePreselectsThePaymentMethodOfTheOrder(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);
        $salesChannelId = $this->getStorefrontSalesChannelId($context);

        $paymentMethodId = $this->createAfterOrderPaymentMethod($context, $salesChannelId, 'Payment method of the order');
        $orderId = $this->createOrderWithTransaction($context, $customer, $salesChannelId, $paymentMethodId);

        // the context of the logged in customer uses the default payment method of the sales channel
        $browser = $this->login($customer->getEmail());
        $crawler = $browser->request('GET', '/account/order/edit/' . $orderId);

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());

        static::assertSame('checked', $crawler->filter('#paymentMethod' . $paymentMethodId)->attr('checked'));
        static::assertSame($paymentMethodId, $crawler->filter('#confirmOrderForm input[name="paymentMethodId"]')->attr('value'));
    }

    public function testOrderCanBePaidWhenItsShippingMethodIsNoLongerAvailableInTheSalesChannel(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);
        $salesChannelId = $this->getStorefrontSalesChannelId($context);

        $shippingMethodId = $this->createShippingMethodWithoutSalesChannel($context, 'Shipping method of the order');
        $paymentMethodId = $this->createAfterOrderPaymentMethod($context, $salesChannelId, 'Payment method of the order');
        $orderId = $this->createOrderWithTransaction($context, $customer, $salesChannelId, $paymentMethodId, $shippingMethodId);

        $browser = $this->login($customer->getEmail());
        $crawler = $browser->request('GET', '/account/order/edit/' . $orderId);

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        static::assertSame('Shipping method of the order', $crawler->filter('.confirm-shipping .shipping-method-name')->text());

        $browser->request(
            'POST',
            '/account/order/update/' . $orderId,
            $this->tokenize('frontend.account.edit-order.update-order', ['paymentMethodId' => $paymentMethodId])
        );

        static::assertSame(
            '/checkout/finish?orderId=' . $orderId . '&changedPayment=1',
            $browser->getResponse()->headers->get('Location'),
            (string) $browser->getResponse()->getContent()
        );
    }

    /**
     * @see https://github.com/shopware/shopware/issues/1809
     */
    public function testEditOrderPageShowsTheCustomerCommentOfTheOrderReadOnly(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);
        $salesChannelId = $this->getStorefrontSalesChannelId($context);

        static::getContainer()->get(SystemConfigService::class)->set('core.cart.showCustomerComment', true);

        $orderId = Uuid::randomHex();
        $orderData = $this->getOrderData($orderId, $context);
        $orderData[0]['orderCustomer']['customer']['id'] = $customer->getId();
        $orderData[0]['orderCustomer']['customer']['guest'] = false;
        $orderData[0]['salesChannelId'] = $salesChannelId;
        $orderData[0]['deepLinkCode'] = Uuid::randomHex();
        $orderData[0]['customerComment'] = 'Leave the parcel at the garage';
        static::getContainer()->get('order.repository')->create([$orderData[0]], $context);

        $browser = $this->login($customer->getEmail());
        $crawler = $browser->request('GET', '/account/order/edit/' . $orderId);

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        static::assertCount(0, $crawler->filter('textarea[name="' . OrderService::CUSTOMER_COMMENT_KEY . '"]'));
        static::assertStringContainsString('Leave the parcel at the garage', $crawler->filter('.checkout-customer-comment-control')->text());
    }

    public function testEditOrderPageShowsThePaymentMethodTheCustomerSelected(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);
        $salesChannelId = $this->getStorefrontSalesChannelId($context);

        $paymentMethodId = $this->createAfterOrderPaymentMethod($context, $salesChannelId, 'Payment method of the order');
        $selectedPaymentMethodId = $this->createAfterOrderPaymentMethod($context, $salesChannelId, 'Payment method of the customer');
        $orderId = $this->createOrderWithTransaction($context, $customer, $salesChannelId, $paymentMethodId);

        $browser = $this->login($customer->getEmail());
        $browser->followRedirects();

        $crawler = $browser->request(
            'POST',
            '/account/order/payment/' . $orderId,
            $this->tokenize('frontend.account.edit-order.change-payment-method', ['paymentMethodId' => $selectedPaymentMethodId])
        );

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());

        static::assertSame('checked', $crawler->filter('#paymentMethod' . $selectedPaymentMethodId)->attr('checked'));
        static::assertSame($selectedPaymentMethodId, $crawler->filter('#confirmOrderForm input[name="paymentMethodId"]')->attr('value'));
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed without replacement
     */
    public function testAccountOrderDetailPageLoadedScriptsAreExecuted(): void
    {
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);

        $orderId = Uuid::randomHex();
        $orderData = $this->getOrderData($orderId, $context);
        $orderData[0]['orderCustomer']['customer']['id'] = $customer->getId();
        $orderData[0]['orderCustomer']['customer']['guest'] = false;

        $criteria = new Criteria();
        $criteria
            ->addFilter(new EqualsFilter('typeId', Defaults::SALES_CHANNEL_TYPE_STOREFRONT))
            ->addFilter(new EqualsFilter('active', true))
            ->addFilter(new EqualsFilter('domains.url', $_SERVER['APP_URL']));

        $salesChannel = $this->salesChannelRepository->search($criteria, $context)->getEntities()->first();
        static::assertNotNull($salesChannel);
        $orderData[0]['salesChannelId'] = $salesChannel->getId();

        $this->orderRepository->create($orderData, $context);
        $browser = $this->login($customer->getEmail());
        $browser->request(
            'GET',
            '/widgets/account/order/detail/' . $orderData[0]['id']
        );
        $response = $browser->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $traces = $browser->getContainer()->get(ScriptTraces::class)->getTraces();

        static::assertArrayHasKey(AccountOrderDetailPageLoadedHook::HOOK_NAME, $traces);
    }

    public function testAccountOrderEditPageLoadedScriptsAreExecuted(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);

        $orderId = Uuid::randomHex();
        $orderData = $this->getOrderData($orderId, $context);
        $orderData[0]['orderCustomer']['customer']['id'] = $customer->getId();
        $orderData[0]['orderCustomer']['customer']['guest'] = false;

        $criteria = new Criteria();
        $criteria
            ->addFilter(new EqualsFilter('typeId', Defaults::SALES_CHANNEL_TYPE_STOREFRONT))
            ->addFilter(new EqualsFilter('active', true))
            ->addFilter(new EqualsFilter('domains.url', $_SERVER['APP_URL']));

        $salesChannel = $this->salesChannelRepository->search($criteria, $context)->getEntities()->first();
        static::assertNotNull($salesChannel);
        $orderData[0]['salesChannelId'] = $salesChannel->getId();

        $this->orderRepository->create($orderData, $context);

        $browser = $this->login($customer->getEmail());
        $url = '/account/order/edit/' . $orderData[0]['id'];

        $browser->request(
            'GET',
            $url
        );
        $response = $browser->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), $url . $response->getContent());

        $traces = $browser->getContainer()->get(ScriptTraces::class)->getTraces();

        static::assertArrayHasKey(AccountEditOrderPageLoadedHook::HOOK_NAME, $traces);
    }

    public function testOrderPageRendersWithMalformedTrackingUrl(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);

        $orderId = Uuid::randomHex();
        $orderData = $this->getOrderData($orderId, $context);
        $orderData[0]['orderCustomer']['customer']['id'] = $customer->getId();
        $orderData[0]['orderCustomer']['customer']['guest'] = false;
        $orderData[0]['salesChannelId'] = $this->getStorefrontSalesChannelId($context);

        $this->orderRepository->create([$orderData[0]], $context);

        // Malformed tracking URL: a stray "%" that is not a valid sprintf specifier
        static::getContainer()->get('shipping_method.repository')->update([
            [
                'id' => $orderData[0]['deliveries'][0]['shippingMethodId'],
                'trackingUrl' => 'https://tracking.com/test?t=%',
            ],
        ], $context);

        $browser = $this->login($customer->getEmail());
        $browser->request('GET', '/account/order');

        $response = $browser->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testOrderOverviewHidesLinksForUnavailableProducts(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);
        $salesChannelId = $this->getStorefrontSalesChannelId($context);

        static::getContainer()->get(SystemConfigService::class)->set('core.cart.wishlistEnabled', true);

        $availableProductId = $this->createProduct($context, 'Available product', $salesChannelId);
        $deactivatedProductId = $this->createProduct($context, 'Deactivated product', $salesChannelId);
        $deletedProductId = $this->createProduct($context, 'Deleted product', $salesChannelId);

        $this->createOrderWithProducts($context, $customer, $salesChannelId, [
            $availableProductId => 'Available product',
            $deactivatedProductId => 'Deactivated product',
            $deletedProductId => 'Deleted product',
        ]);

        $this->productRepository->update([
            ['id' => $deactivatedProductId, 'active' => false],
        ], $context);
        $this->productRepository->delete([
            ['id' => $deletedProductId],
        ], $context);

        $browser = $this->login($customer->getEmail());
        $browser->request('GET', '/account/order');

        $response = $browser->getResponse();
        $content = (string) $response->getContent();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), $content);

        // only an available product gets a link, and only a link carries `title`
        static::assertStringContainsString('title="Available product"', $content);
        static::assertStringNotContainsString('title="Deactivated product"', $content);
        static::assertStringNotContainsString('title="Deleted product"', $content);

        static::assertStringContainsString('product-wishlist-' . $availableProductId, $content);
        static::assertStringNotContainsString('product-wishlist-' . $deactivatedProductId, $content);
        static::assertStringNotContainsString('product-wishlist-' . $deletedProductId, $content);
    }

    public function testAccountOverviewHidesLinksForUnavailableProducts(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);
        $salesChannelId = $this->getStorefrontSalesChannelId($context);

        $availableProductId = $this->createProduct($context, 'Available product', $salesChannelId);
        $deactivatedProductId = $this->createProduct($context, 'Deactivated product', $salesChannelId);

        $this->createOrderWithProducts($context, $customer, $salesChannelId, [
            $availableProductId => 'Available product',
            $deactivatedProductId => 'Deactivated product',
        ]);

        $this->productRepository->update([
            ['id' => $deactivatedProductId, 'active' => false],
        ], $context);

        $browser = $this->login($customer->getEmail());
        $browser->request('GET', '/account');

        $response = $browser->getResponse();
        $content = (string) $response->getContent();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), $content);

        // the overview renders the newest order through the same template
        static::assertStringContainsString('title="Available product"', $content);
        static::assertStringNotContainsString('title="Deactivated product"', $content);
    }

    public function testReorderPostsTheOrderIdAndIsHiddenWhenNoProductIsAvailable(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);
        $salesChannelId = $this->getStorefrontSalesChannelId($context);

        $availableProductId = $this->createProduct($context, 'Available product', $salesChannelId);
        $reorderableOrderId = $this->createOrderWithProducts($context, $customer, $salesChannelId, [
            $availableProductId => 'Available product',
        ]);

        $unavailableProductId = $this->createProduct($context, 'Deactivated product', $salesChannelId);
        $unavailableOrderId = $this->createOrderWithProducts($context, $customer, $salesChannelId, [
            $unavailableProductId => 'Deactivated product',
        ]);

        // a plugin can re-add its own line item types
        $pluginLineItemOrderId = $this->createOrderWithProducts($context, $customer, $salesChannelId, [
            $unavailableProductId => 'Engraving',
        ], 'engraving');

        // a custom position needs the price overwrite permission, which a storefront context never has
        $customLineItemOrderId = $this->createOrderWithProducts($context, $customer, $salesChannelId, [
            $unavailableProductId => 'Custom position',
        ], LineItem::CUSTOM_LINE_ITEM_TYPE);

        // an order that still has at least one buyable product keeps its reorder entry
        $goneProductId = $this->createProduct($context, 'Gone product', $salesChannelId);
        $partlyAvailableProductId = $this->createProduct($context, 'Second product', $salesChannelId);
        $partlyAvailableOrderId = $this->createOrderWithProducts($context, $customer, $salesChannelId, [
            $goneProductId => 'Gone product',
            $partlyAvailableProductId => 'Second product',
        ]);

        $this->productRepository->update([
            ['id' => $unavailableProductId, 'active' => false],
            ['id' => $goneProductId, 'active' => false],
        ], $context);

        $browser = $this->login($customer->getEmail());
        $browser->request('GET', '/account/order');

        $content = (string) $browser->getResponse()->getContent();

        // the form posts the order id instead of every line item
        static::assertStringContainsString('/checkout/cart/reorder/' . $reorderableOrderId, $content);
        // one unavailable product does not remove the entry
        static::assertStringContainsString('/checkout/cart/reorder/' . $partlyAvailableOrderId, $content);
        // nothing buyable left, so no form at all
        static::assertStringNotContainsString('/checkout/cart/reorder/' . $unavailableOrderId, $content);
        static::assertStringContainsString('/checkout/cart/reorder/' . $pluginLineItemOrderId, $content);
        static::assertStringNotContainsString('/checkout/cart/reorder/' . $customLineItemOrderId, $content);
        // the route resolves the products from the order, so nothing is posted any more
        static::assertStringNotContainsString('lineItems[', $content);
    }

    public function testReorderAddsTheOrderProductsToTheCartThroughTheStorefrontRoute(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);
        $salesChannelId = $this->getStorefrontSalesChannelId($context);

        $availableProductId = $this->createProduct($context, 'Available product', $salesChannelId);
        $deactivatedProductId = $this->createProduct($context, 'Deactivated product', $salesChannelId);

        $orderId = $this->createOrderWithProducts($context, $customer, $salesChannelId, [
            $availableProductId => 'Available product',
            $deactivatedProductId => 'Deactivated product',
        ]);

        $this->productRepository->update([
            ['id' => $deactivatedProductId, 'active' => false],
        ], $context);

        $browser = $this->login($customer->getEmail());
        $browser->request('POST', '/checkout/cart/reorder/' . $orderId);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $browser->request('GET', '/checkout/cart');
        $cartContent = (string) $browser->getResponse()->getContent();

        // the deactivated product was skipped by the cart pipeline
        static::assertStringContainsString($availableProductId, $cartContent);
        static::assertStringNotContainsString($deactivatedProductId, $cartContent);
    }

    public function testReorderOfAnotherCustomersOrderIsRejected(): void
    {
        $context = Context::createDefaultContext();
        $customer = $this->createCustomer($context);
        $salesChannelId = $this->getStorefrontSalesChannelId($context);

        $productId = $this->createProduct($context, 'Foreign product', $salesChannelId);

        $foreignCustomer = $this->createCustomer($context, false, Uuid::randomHex() . '@example.com');

        $foreignOrderId = $this->createOrderWithProducts($context, $foreignCustomer, $salesChannelId, [
            $productId => 'Foreign product',
        ]);

        $browser = $this->login($customer->getEmail());
        $browser->request('POST', '/checkout/cart/reorder/' . $foreignOrderId);

        // not the logged-in customer's order, so nothing is added
        $browser->request('GET', '/checkout/cart');
        static::assertStringNotContainsString($productId, (string) $browser->getResponse()->getContent());
    }

    /**
     * @param array<string, string> $products product id => label
     */
    private function createOrderWithProducts(
        Context $context,
        CustomerEntity $customer,
        string $salesChannelId,
        array $products,
        string $type = LineItem::PRODUCT_LINE_ITEM_TYPE
    ): string {
        $orderId = Uuid::randomHex();
        $orderData = $this->getOrderData($orderId, $context);
        $orderData[0]['orderCustomer']['customer']['id'] = $customer->getId();
        $orderData[0]['orderCustomer']['customer']['email'] = $customer->getEmail();
        $orderData[0]['orderCustomer']['customer']['guest'] = false;
        $orderData[0]['salesChannelId'] = $salesChannelId;
        $orderData[0]['deepLinkCode'] = Uuid::randomHex();
        $orderData[0]['deliveries'] = [];

        $lineItems = [];
        foreach ($products as $productId => $label) {
            $lineItems[] = [
                'id' => Uuid::randomHex(),
                'identifier' => $productId,
                'referencedId' => $productId,
                'productId' => $productId,
                'quantity' => 1,
                'type' => $type,
                'label' => $label,
                'payload' => ['productNumber' => $productId],
                'price' => new CalculatedPrice(10, 10, new CalculatedTaxCollection(), new TaxRuleCollection()),
                'priceDefinition' => new QuantityPriceDefinition(10, new TaxRuleCollection()),
                'priority' => 100,
                'good' => true,
                'position' => 1,
            ];
        }

        $orderData[0]['lineItems'] = $lineItems;

        $this->orderRepository->create([$orderData[0]], $context);

        return $orderId;
    }

    private function login(string $email): KernelBrowser
    {
        $browser = KernelLifecycleManager::createBrowser($this->getKernel());
        $browser->request(
            'POST',
            $_SERVER['APP_URL'] . '/account/login',
            $this->tokenize('frontend.account.login', [
                'username' => $email,
                'password' => 'shopware',
            ])
        );
        $response = $browser->getResponse();
        static::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $browser;
    }

    private function createCustomer(Context $context, bool $guest = false, ?string $email = null): CustomerEntity
    {
        $customerId = Uuid::randomHex();
        $addressId = Uuid::randomHex();

        $customer = [
            'id' => $customerId,
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'boundSalesChannelId' => null,
            'defaultShippingAddress' => [
                'id' => $addressId,
                'firstName' => 'Max',
                'lastName' => 'Mustermann',
                'street' => 'Musterstraße 1',
                'city' => 'Schöppingen',
                'zipcode' => '12345',
                'salutationId' => $this->getValidSalutationId(),
                'countryId' => $this->getValidCountryId(),
            ],
            'defaultBillingAddressId' => $addressId,
            'guest' => $guest,
            'groupId' => TestDefaults::FALLBACK_CUSTOMER_GROUP,
            'email' => $email ?? 'test@example.com',
            'password' => TestDefaults::HASHED_PASSWORD,
            'firstName' => 'Max',
            'lastName' => 'Mustermann',
            'salutationId' => $this->getValidSalutationId(),
            'customerNumber' => $email === null ? '12345' : Uuid::randomHex(),
        ];

        /** @var EntityRepository<CustomerCollection> $repo */
        $repo = static::getContainer()->get('customer.repository');
        $repo->create([$customer], $context);

        $customer = $repo->search(new Criteria([$customerId]), $context)->getEntities()->first();

        static::assertNotNull($customer);

        return $customer;
    }

    private function createProduct(
        Context $context,
        string $name = 'Test Product',
        ?string $salesChannelId = null
    ): string {
        $productId = Uuid::randomHex();

        $productNumber = Uuid::randomHex();
        $data = [
            'id' => $productId,
            'productNumber' => $productNumber,
            'stock' => 1,
            'name' => $name,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10.99, 'net' => 11.99, 'linked' => false]],
            'manufacturer' => ['name' => 'create'],
            'taxId' => $this->getValidTaxId(),
            'active' => true,
            'visibilities' => [
                ['salesChannelId' => $salesChannelId ?? TestDefaults::SALES_CHANNEL, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
            ],
        ];
        $this->productRepository->create([$data], $context);

        return $productId;
    }

    private function createAfterOrderPaymentMethod(Context $context, string $salesChannelId, string $name): string
    {
        $paymentMethodId = Uuid::randomHex();

        static::getContainer()->get('payment_method.repository')->create([
            [
                'id' => $paymentMethodId,
                'name' => $name,
                'technicalName' => 'payment_test_' . $paymentMethodId,
                'active' => true,
                'afterOrderEnabled' => true,
                'salesChannels' => [
                    ['id' => $salesChannelId],
                ],
            ],
        ], $context);

        return $paymentMethodId;
    }

    private function createOrderWithTransaction(
        Context $context,
        CustomerEntity $customer,
        string $salesChannelId,
        string $paymentMethodId,
        ?string $shippingMethodId = null
    ): string {
        $orderId = Uuid::randomHex();
        $transactionId = Uuid::randomHex();

        $orderData = $this->getOrderData($orderId, $context);
        $orderData[0]['orderCustomer']['customer']['id'] = $customer->getId();
        $orderData[0]['orderCustomer']['customer']['guest'] = false;
        $orderData[0]['salesChannelId'] = $salesChannelId;
        $orderData[0]['primaryOrderTransactionId'] = $transactionId;
        $orderData[0]['transactions'] = [
            [
                'id' => $transactionId,
                'paymentMethodId' => $paymentMethodId,
                'stateId' => $this->getStateMachineState(OrderTransactionStates::STATE_MACHINE, OrderTransactionStates::STATE_OPEN),
                'amount' => new CalculatedPrice(10, 10, new CalculatedTaxCollection(), new TaxRuleCollection()),
            ],
        ];

        if ($shippingMethodId !== null) {
            $orderData[0]['deliveries'][0]['shippingMethodId'] = $shippingMethodId;
            $orderData[0]['primaryOrderDeliveryId'] = $orderData[0]['deliveries'][0]['id'];
            // the page only shows the shipping method of orders with physical products
            $orderData[0]['lineItems'][0]['states'] = [State::IS_PHYSICAL];
            $orderData[0]['lineItems'][0]['payload'] = ['productType' => ProductDefinition::TYPE_PHYSICAL];
        }

        $this->orderRepository->create([$orderData[0]], $context);

        return $orderId;
    }

    private function createShippingMethodWithoutSalesChannel(Context $context, string $name): string
    {
        $shippingMethodId = Uuid::randomHex();

        static::getContainer()->get('shipping_method.repository')->create([
            [
                'id' => $shippingMethodId,
                'name' => $name,
                'technicalName' => 'shipping_test_' . $shippingMethodId,
                'active' => true,
                'deliveryTimeId' => static::getContainer()->get('delivery_time.repository')->searchIds(new Criteria(), $context)->firstId(),
            ],
        ], $context);

        return $shippingMethodId;
    }

    private function getStorefrontSalesChannelId(Context $context): string
    {
        $criteria = new Criteria();
        $criteria
            ->addFilter(new EqualsFilter('typeId', Defaults::SALES_CHANNEL_TYPE_STOREFRONT))
            ->addFilter(new EqualsFilter('active', true))
            ->addFilter(new EqualsFilter('domains.url', $_SERVER['APP_URL']));

        $salesChannel = $this->salesChannelRepository->search($criteria, $context)->getEntities()->first();
        static::assertNotNull($salesChannel);

        return $salesChannel->getId();
    }
}
