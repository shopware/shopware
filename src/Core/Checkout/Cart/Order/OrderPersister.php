<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Cart\Order;

use Doctrine\DBAL\Connection;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\CartSerializationCleaner;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Cart\Exception\InvalidCartException;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\CheckoutPermissions;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Content\Product\Cart\ProductOutOfStockError;
use Shopware\Core\Content\Product\Stock\AbstractStockStorage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableWriteTransaction;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InconsistentCriteriaIdsException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

#[Package('checkout')]
class OrderPersister implements OrderPersisterInterface
{
    /**
     * @internal
     *
     * @param EntityRepository<OrderCollection> $orderRepository
     */
    public function __construct(
        private readonly EntityRepository $orderRepository,
        private readonly OrderConverter $converter,
        private readonly CartSerializationCleaner $cartSerializationCleaner,
        private readonly Connection $connection,
        private readonly AbstractStockStorage $stockStorage,
    ) {
    }

    /**
     * @throws CartException
     * @throws OrderException
     * @throws InvalidCartException
     * @throws InconsistentCriteriaIdsException
     */
    public function persist(Cart $cart, SalesChannelContext $context): string
    {
        if ($cart->getErrors()->blockOrder()) {
            throw CartException::invalidCart($cart->getErrors());
        }

        if (!$context->getCustomer()) {
            throw CartException::customerNotLoggedIn();
        }

        if ($cart->getLineItems()->count() <= 0) {
            throw CartException::cartEmpty();
        }

        // cleanup cart before converting it to an order
        $this->cartSerializationCleaner->cleanupCart($cart);

        $order = $this->converter->convertToOrder($cart, $context, new OrderConversionContext());

        // The stock decrement runs in the write success callback. Only notify order listeners after commit.
        $dispatch = RetryableWriteTransaction::retryable($this->connection, function () use ($order, $cart, $context): \Closure {
            $this->assertStock($cart, $context);

            return $context->getContext()->scope(Context::SYSTEM_SCOPE, fn (Context $context): \Closure => $this->orderRepository->createWithDeferredEvents([$order], $context));
        });
        $dispatch();

        return $order['id'];
    }

    private function assertStock(Cart $cart, SalesChannelContext $context): void
    {
        $quantities = [];
        $labels = [];
        foreach ($cart->getLineItems()->filterFlatByType(LineItem::PRODUCT_LINE_ITEM_TYPE) as $lineItem) {
            $productId = $lineItem->getReferencedId();
            if ($productId === null || !Uuid::isValid($productId)) {
                continue;
            }
            $productId = strtolower($productId);
            $quantities[$productId] = ($quantities[$productId] ?? 0) + $lineItem->getQuantity();
            $labels[$productId] = (string) $lineItem->getLabel();
        }

        if ($quantities === []) {
            return;
        }

        $insufficient = $this->stockStorage->lockForOrder($quantities, $context);
        if ($context->hasPermission(CheckoutPermissions::SKIP_PRODUCT_STOCK_VALIDATION)) {
            return;
        }

        $errors = new ErrorCollection();
        foreach ($insufficient as $productId) {
            $errors->add(new ProductOutOfStockError($productId, $labels[$productId] ?? $productId));
        }

        if ($errors->count() > 0) {
            throw CartException::invalidCart($errors);
        }
    }
}
