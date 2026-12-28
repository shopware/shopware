<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Order\Listener;

use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryStates;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\Event\OrderDeliveryStateMachineStateChangeEvent;
use Shopware\Core\Checkout\Order\Event\OrderStateChangeCriteriaEvent;
use Shopware\Core\Checkout\Order\Event\OrderStateMachineStateChangeEvent;
use Shopware\Core\Checkout\Order\Event\OrderTransactionStateMachineStateChangeEvent;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Event\BusinessEventCollector;
use Shopware\Core\Framework\Event\BusinessEventCollectorEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateCollection;
use Shopware\Core\System\StateMachine\Event\StateMachineStateChangeEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('checkout')]
class OrderStateChangeEventListener implements EventSubscriberInterface
{
    /**
     * @internal
     *
     * @param EntityRepository<OrderCollection> $orderRepository
     * @param EntityRepository<OrderTransactionCollection> $transactionRepository
     * @param EntityRepository<OrderDeliveryCollection> $deliveryRepository
     * @param EntityRepository<StateMachineStateCollection> $stateRepository
     */
    public function __construct(
        private readonly EntityRepository $orderRepository,
        private readonly EntityRepository $transactionRepository,
        private readonly EntityRepository $deliveryRepository,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly BusinessEventCollector $businessEventCollector,
        private readonly EntityRepository $stateRepository
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'state_machine.order.state_changed' => 'onOrderStateChange',
            'state_machine.order_delivery.state_changed' => 'onOrderDeliveryStateChange',
            'state_machine.order_transaction.state_changed' => 'onOrderTransactionStateChange',
            'state_machine.order_transaction_capture.state_changed' => 'onOrderTransactionCaptureStateChange',
            'state_machine.order_transaction_capture_refund.state_changed' => 'onOrderTransactionCaptureRefundStateChange',
            BusinessEventCollectorEvent::NAME => 'onAddStateEvents',
        ];
    }

    /**
     * @throws OrderException
     */
    public function onOrderDeliveryStateChange(StateMachineStateChangeEvent $event): void
    {
        $orderDeliveryId = $event->getTransition()->getEntityId();

        $criteria = (new Criteria([$orderDeliveryId]))
            ->addAssociations(['order.orderCustomer', 'order.transactions.stateMachineState']);

        $orderDelivery = $this->deliveryRepository->search($criteria, $event->getContext())->getEntities()->first();
        if (!$orderDelivery || !$orderDelivery->getOrder()) {
            throw OrderException::orderDeliveryNotFound($orderDeliveryId);
        }

        $context = $this->getContext($orderDelivery->getOrderId(), $event->getContext());
        $order = $this->getOrder(
            $orderDelivery->getOrderId(),
            $context,
            ['deliveries.stateMachineState', 'deliveries.positions.orderLineItem']
        );

        $changedDelivery = $order->getDeliveries()?->get($orderDeliveryId);
        if (!$changedDelivery) {
            throw OrderException::orderDeliveryNotFound($orderDeliveryId);
        }

        $this->eventDispatcher->dispatch(
            new OrderDeliveryStateMachineStateChangeEvent($event->getStateEventName(), $order, $changedDelivery, $context),
            $event->getStateEventName()
        );
    }

    /**
     * @throws OrderException
     */
    public function onOrderTransactionStateChange(StateMachineStateChangeEvent $event): void
    {
        $orderTransactionId = $event->getTransition()->getEntityId();

        $criteria = (new Criteria([$orderTransactionId]))
            ->addAssociations([
                'paymentMethod',
                'order.orderCustomer',
                'order.transactions.stateMachineState',
            ]);

        $orderTransaction = $this->transactionRepository->search($criteria, $event->getContext())->getEntities()->first();
        if (!$orderTransaction || !$orderTransaction->getOrder() || !$orderTransaction->getPaymentMethod()) {
            throw OrderException::orderTransactionNotFound($orderTransactionId);
        }

        $context = $this->getContext($orderTransaction->getOrderId(), $event->getContext());
        $order = $this->getOrder($orderTransaction->getOrderId(), $context);

        $changedTransaction = $order->getTransactions()?->get($orderTransactionId);
        if (!$changedTransaction) {
            throw OrderException::orderTransactionNotFound($orderTransactionId);
        }

        $this->eventDispatcher->dispatch(
            new OrderTransactionStateMachineStateChangeEvent($event->getStateEventName(), $order, $changedTransaction, $context),
            $event->getStateEventName()
        );
    }

    /**
     * @throws OrderException
     */
    public function onOrderTransactionCaptureStateChange(StateMachineStateChangeEvent $event): void
    {
        $captureId = $event->getTransition()->getEntityId();

        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('transactions.captures.id', $captureId));

        $orderId = $this->orderRepository->searchIds($criteria, $event->getContext())->firstId();
        if ($orderId === null) {
            throw OrderException::orderTransactionCaptureNotFound($captureId);
        }

        $context = $this->getContext($orderId, $event->getContext());
        $order = $this->getOrder($orderId, $context);

        $this->dispatchEvent($event->getStateEventName(), $order, $context);
    }

    /**
     * @throws OrderException
     */
    public function onOrderTransactionCaptureRefundStateChange(StateMachineStateChangeEvent $event): void
    {
        $refundId = $event->getTransition()->getEntityId();

        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('transactions.captures.refunds.id', $refundId));

        $orderId = $this->orderRepository->searchIds($criteria, $event->getContext())->firstId();
        if ($orderId === null) {
            throw OrderException::orderTransactionCaptureRefundNotFound($refundId);
        }

        $context = $this->getContext($orderId, $event->getContext());
        $order = $this->getOrder($orderId, $context);

        $this->dispatchEvent($event->getStateEventName(), $order, $context);
    }

    public function onOrderStateChange(StateMachineStateChangeEvent $event): void
    {
        $orderId = $event->getTransition()->getEntityId();

        $context = $this->getContext($orderId, $event->getContext());
        $order = $this->getOrder($orderId, $context);

        $this->dispatchEvent($event->getStateEventName(), $order, $context);
    }

    public function onAddStateEvents(BusinessEventCollectorEvent $event): void
    {
        $context = $event->getContext();

        $collection = $event->getCollection();

        $criteria = (new Criteria())
            ->addAssociation('stateMachine');

        $states = $this->stateRepository->search($criteria, $context)->getEntities();

        $sides = [
            StateMachineStateChangeEvent::STATE_MACHINE_TRANSITION_SIDE_ENTER,
            StateMachineStateChangeEvent::STATE_MACHINE_TRANSITION_SIDE_LEAVE,
        ];

        foreach ($states as $state) {
            $machine = $state->getStateMachine();
            if (!$machine) {
                continue;
            }

            $eventClass = match ($machine->getTechnicalName()) {
                OrderDeliveryStates::STATE_MACHINE => OrderDeliveryStateMachineStateChangeEvent::class,
                OrderTransactionStates::STATE_MACHINE => OrderTransactionStateMachineStateChangeEvent::class,
                default => OrderStateMachineStateChangeEvent::class,
            };

            foreach ($sides as $side) {
                $name = implode('.', [
                    $side,
                    $machine->getTechnicalName(),
                    $state->getTechnicalName(),
                ]);

                $definition = $this->businessEventCollector->define($eventClass, $name);

                if (!$definition) {
                    continue;
                }

                $collection->set($name, $definition);
            }
        }
    }

    /**
     * @throws OrderException
     */
    private function dispatchEvent(string $stateEventName, OrderEntity $order, Context $context): void
    {
        $this->eventDispatcher->dispatch(
            new OrderStateMachineStateChangeEvent($stateEventName, $order, $context),
            $stateEventName
        );
    }

    private function getContext(string $orderId, Context $context): Context
    {
        $criteria = new Criteria([$orderId]);
        $criteria->addAssociation('language');

        $order = $this->orderRepository->search($criteria, $context)->getEntities()->first();
        if (!$order) {
            throw OrderException::orderNotFound($orderId);
        }

        /** @var CashRoundingConfig $itemRounding */
        $itemRounding = $order->getItemRounding();

        $orderContext = new Context(
            $context->getSource(),
            $order->getRuleIds() ?? [],
            $order->getCurrencyId(),
            array_values(array_unique(array_filter([
                $order->getLanguageId(),
                $order->getLanguage()?->getParentId(),
                Defaults::LANGUAGE_SYSTEM,
            ]))),
            $context->getVersionId(),
            $order->getCurrencyFactor(),
            true,
            $order->getTaxStatus() ?? $order->getPrice()->getTaxStatus(),
            $itemRounding
        );

        $orderContext->addState(...$context->getStates());
        $orderContext->addExtensions($context->getExtensions());

        return $orderContext;
    }

    /**
     * @param list<string> $associations
     *
     * @throws OrderException
     */
    private function getOrder(string $orderId, Context $context, array $associations = []): OrderEntity
    {
        $orderCriteria = $this->getOrderCriteria($orderId, $context, $associations);

        $order = $this->orderRepository->search($orderCriteria, $context)->getEntities()->first();
        if (!$order) {
            throw OrderException::orderNotFound($orderId);
        }

        return $order;
    }

    /**
     * @param list<string> $associations
     */
    private function getOrderCriteria(string $orderId, Context $context, array $associations): Criteria
    {
        $criteria = (new Criteria([$orderId]))
            ->addAssociations([
                'orderCustomer.salutation',
                'orderCustomer.customer',
                'stateMachineState',
                'deliveries.shippingMethod',
                'deliveries.shippingOrderAddress.country',
                'deliveries.shippingOrderAddress.countryState',
                'salesChannel',
                'language.locale',
                'transactions.paymentMethod',
                'transactions.stateMachineState',
                'transactions.captures.refunds',
                'lineItems',
                'lineItems.downloads.media',
                'currency',
                'addresses.country',
                'addresses.countryState',
                'tags',
                ...$associations,
            ]);

        $this->eventDispatcher->dispatch(new OrderStateChangeCriteriaEvent($orderId, $criteria, $context));

        return $criteria;
    }
}
