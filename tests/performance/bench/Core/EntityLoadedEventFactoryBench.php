<?php declare(strict_types=1);

namespace Shopware\Tests\Bench\Core;

use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityLoadedEventFactory;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityWriterGateway;
use Symfony\Component\Validator\Validation;

/**
 * @internal - only for performance benchmarks
 *
 * The shape of a read of line items with the association "order.lineItems.product": the DAL assigns one order object to
 * all line items of that order.
 */
class EntityLoadedEventFactoryBench
{
    private const ORDER_COUNT = 25;

    private const LINE_ITEMS_PER_ORDER = 100;

    private EntityLoadedEventFactory $factory;

    private OrderLineItemCollection $lineItems;

    public function setUp(): void
    {
        $this->factory = new EntityLoadedEventFactory(new StaticDefinitionInstanceRegistry(
            [new OrderDefinition(), new OrderLineItemDefinition(), new ProductDefinition()],
            Validation::createValidator(),
            new StaticEntityWriterGateway(),
        ));

        $this->lineItems = new OrderLineItemCollection();
        for ($orderIndex = 0; $orderIndex < self::ORDER_COUNT; ++$orderIndex) {
            $order = self::entity(new OrderEntity(), 'order');
            $orderLineItems = new OrderLineItemCollection();
            for ($lineItemIndex = 0; $lineItemIndex < self::LINE_ITEMS_PER_ORDER; ++$lineItemIndex) {
                $orderLineItems->add(self::entity(new OrderLineItemEntity(), 'order_line_item', [
                    'product' => self::entity(new ProductEntity(), 'product'),
                ]));
            }
            $order->setLineItems($orderLineItems);

            foreach ($orderLineItems as $orderLineItem) {
                $this->lineItems->add(self::entity(new OrderLineItemEntity(), 'order_line_item', [
                    'id' => $orderLineItem->getId(),
                    '_uniqueIdentifier' => $orderLineItem->getId() . '-list',
                    'order' => $order,
                ]));
            }
        }
    }

    #[BeforeMethods(['setUp'])]
    #[Revs(5)]
    #[Iterations(5)]
    public function bench_create_events_for_line_items_sharing_their_order(): void
    {
        $this->factory->create([$this->lineItems], Context::createDefaultContext());
    }

    /**
     * @template TEntity of \Shopware\Core\Framework\DataAbstractionLayer\Entity
     *
     * @param TEntity $entity
     * @param array<string, mixed> $data
     *
     * @return TEntity
     */
    private static function entity(object $entity, string $entityName, array $data = []): object
    {
        $id = Uuid::randomHex();
        $entity->assign(['id' => $id, '_uniqueIdentifier' => $id, '_entityName' => $entityName, ...$data]);

        return $entity;
    }
}
