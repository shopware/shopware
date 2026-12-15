<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Promotion\Subscriber;

use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEvents;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionIndividualCode\PromotionIndividualCodeCollection;
use Shopware\Core\Checkout\Promotion\Cart\PromotionProcessor;
use Shopware\Core\Checkout\Promotion\PromotionException;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 */
#[Package('checkout')]
class PromotionIndividualCodeRedeemer implements EventSubscriberInterface
{
    /**
     * @internal
     *
     * @param EntityRepository<PromotionIndividualCodeCollection> $codesRepository
     * @param EntityRepository<OrderCustomerCollection> $orderCustomerRepository
     */
    public function __construct(
        private readonly EntityRepository $codesRepository,
        private readonly EntityRepository $orderCustomerRepository
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            OrderEvents::ORDER_LINE_ITEM_WRITTEN_EVENT => 'onOrderLineItemWritten',
        ];
    }

    public function onOrderLineItemWritten(EntityWrittenEvent $event): void
    {
        if ($event->getContext()->getVersionId() !== Defaults::LIVE_VERSION) {
            return;
        }

        $orderLineItems = $this->collectLineItems($event);

        if ($orderLineItems->count() === 0) {
            return;
        }

        $orderCustomers = $this->getOrderCustomers($orderLineItems, $event);

        // a test order redeems nothing, so its individual codes stay available for real orders
        $orderLineItems = $orderLineItems->filter(
            static fn (OrderLineItemEntity $item): bool => !$orderCustomers[$item->getOrderId()]->getOrder()?->isTest()
        );

        $this->redeemCode($orderLineItems, $orderCustomers, $event->getContext());
    }

    /**
     * @param array<string, OrderCustomerEntity> $customers
     */
    private function redeemCode(OrderLineItemCollection $lineItems, array $customers, Context $context): void
    {
        $update = [];
        $codes = \array_values(\array_filter(\array_map(
            static fn (OrderLineItemEntity $item): mixed => $item->getPayload()['code'] ?? '',
            \iterator_to_array($lineItems)
        )));

        if ($codes === []) {
            return;
        }

        $promotions = $this->getIndividualCodePromotions($codes, $context);

        foreach ($lineItems as $item) {
            /** @var string $code */
            $code = $item->getPayload()['code'] ?? '';
            $customer = $customers[$item->getOrderId()];

            foreach ($promotions as $promotion) {
                if (mb_strtolower($code) !== mb_strtolower($promotion->getCode())) {
                    continue;
                }

                $promotion->setRedeemed(
                    $item->getOrderId(),
                    $customer->getCustomerId() ?? '',
                    $customer->getDisplayName()
                );

                // save in database
                $update[] = [
                    'id' => $promotion->getId(),
                    'payload' => $promotion->getPayload(),
                ];
            }
        }

        if ($update !== []) {
            $this->codesRepository->update($update, $context);
        }
    }

    /**
     * @param list<string> $codes
     */
    private function getPromotions(array $codes, Context $context): PromotionIndividualCodeCollection
    {
        $criteria = (new Criteria())
            ->addFilter(new EqualsAnyFilter('code', $codes));

        $promotions = $this->codesRepository->search($criteria, $context)->getEntities();
        if ($promotions->count() === 0) {
            throw PromotionException::promotionCodesNotFound($codes);
        }

        return $promotions;
    }

    private function collectLineItems(EntityWrittenEvent $event): OrderLineItemCollection
    {
        $orderLineItems = new OrderLineItemCollection();

        foreach ($event->getWriteResults() as $result) {
            if (($result->getPayload()['type'] ?? '') !== PromotionProcessor::LINE_ITEM_TYPE) {
                continue;
            }
            $orderLineItems->add((new OrderLineItemEntity())->assign($result->getPayload()));
        }

        return $orderLineItems;
    }

    /**
     * One write through the Admin or Sync API can carry the line items of several orders.
     *
     * @return array<string, OrderCustomerEntity> the customer of each order, by order id
     */
    private function getOrderCustomers(OrderLineItemCollection $orderLineItems, EntityWrittenEvent $event): array
    {
        $orderIds = \array_values(\array_unique($orderLineItems->getOrderIds()));

        $criteria = (new Criteria())
            ->addFilter(new EqualsAnyFilter('orderId', $orderIds))
            ->addAssociation('order');

        $orderCustomers = [];
        foreach ($this->orderCustomerRepository->search($criteria, $event->getContext())->getEntities() as $orderCustomer) {
            $orderCustomers[$orderCustomer->getOrderId()] = $orderCustomer;
        }

        \assert(\array_diff($orderIds, \array_keys($orderCustomers)) === []);

        return $orderCustomers;
    }

    /**
     * @param list<string> $codes
     */
    private function getIndividualCodePromotions(array $codes, Context $context): PromotionIndividualCodeCollection
    {
        try {
            $promotions = $this->getPromotions($codes, $context);
        } catch (PromotionException) {
            $promotions = new PromotionIndividualCodeCollection();
        }

        return $promotions;
    }
}
