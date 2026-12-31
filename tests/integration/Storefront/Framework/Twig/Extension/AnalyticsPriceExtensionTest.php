<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Framework\Twig\Extension;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Composition\DiscountCompositionBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\TaxAddToSalesChannelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\Test\Integration\Builder\Customer\CustomerBuilder;
use Shopware\Core\Test\Integration\Traits\Promotion\PromotionIntegrationTestBehaviour;
use Shopware\Core\Test\Integration\Traits\Promotion\PromotionTestFixtureBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Shopware\Storefront\Framework\Twig\Extension\AnalyticsPriceExtension;

/**
 * @internal
 */
#[Package('discovery')]
class AnalyticsPriceExtensionTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use PromotionIntegrationTestBehaviour;
    use PromotionTestFixtureBehaviour;
    use TaxAddToSalesChannelTestBehaviour;

    public function testAllocatesACalculatedPromotionToTheProductsOfTheCartAndTheOrder(): void
    {
        $container = static::getContainer();
        $ids = new IdsCollection();

        $container->get('customer.repository')->create(
            [(new CustomerBuilder($ids, 'customer'))->build()],
            $this->getContext()->getContext(),
        );
        $context = $container->get(SalesChannelContextFactory::class)->create(
            Uuid::randomHex(),
            TestDefaults::SALES_CHANNEL,
            [SalesChannelContextService::CUSTOMER_ID => $ids->get('customer')],
        );

        $this->createTestFixtureProduct($ids->get('shirt'), 50, 19, $container, $context);
        $this->createTestFixturePercentagePromotion($ids->get('promotion'), 'code', 10, null, $container);

        $cartService = $container->get(CartService::class);
        $cart = $cartService->createNew($context->getToken());
        $cart = $this->addProduct($ids->get('shirt'), 2, $cart, $cartService, $context);
        $cart = $this->addPromotionCode('code', $cart, $cartService, $context);

        $extension = new AnalyticsPriceExtension(new DiscountCompositionBuilder());
        static::assertSame([$ids->get('shirt') => 5.0], $extension->getUnitDiscounts($cart->getLineItems()));

        $orderId = $cartService->order($cart, $context, new RequestDataBag());

        /** @var EntityRepository<OrderCollection> $orderRepository */
        $orderRepository = $container->get('order.repository');
        $order = $orderRepository->search((new Criteria([$orderId]))->addAssociation('lineItems'), $context->getContext())
            ->getEntities()
            ->first();
        $lineItems = $order?->getLineItems();
        static::assertNotNull($lineItems);

        $shirt = $lineItems->filterByProperty('identifier', $ids->get('shirt'))->first();
        static::assertNotNull($shirt);
        static::assertSame([$shirt->getId() => 5.0], $extension->getUnitDiscounts($lineItems));
    }
}
