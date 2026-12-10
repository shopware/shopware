<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Cart\Promotion\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionDiscount\PromotionDiscountEntity;
use Shopware\Core\Checkout\Promotion\Cart\Error\PromotionNotEligibleError;
use Shopware\Core\Checkout\Promotion\Cart\PromotionProcessor;
use Shopware\Core\Checkout\Promotion\PromotionCollection;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\CountryAddToSalesChannelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionActions;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Shopware\Core\Test\Integration\Traits\Promotion\PromotionIntegrationTestBehaviour;
use Shopware\Core\Test\Integration\Traits\Promotion\PromotionTestFixtureBehaviour;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('checkout')]
class PromotionAlreadyRedeemedTest extends TestCase
{
    use CountryAddToSalesChannelTestBehaviour;
    use IntegrationTestBehaviour;
    use PromotionIntegrationTestBehaviour;
    use PromotionTestFixtureBehaviour;

    /**
     * @var EntityRepository<PromotionCollection>
     */
    private EntityRepository $promotionRepository;

    private CartService $cartService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->promotionRepository = static::getContainer()->get('promotion.repository');
        $this->cartService = static::getContainer()->get(CartService::class);
        $this->addCountriesToSalesChannel();
    }

    /**
     * Reproduces the reported issue: a promotion with a code that is redeemable only
     * once per customer. After the customer redeems it and submits the order, applying
     * the same code again in a new checkout must report a clear "already redeemed"
     * reason instead of the misleading "promotion could not be found" error.
     */
    #[Group('promotions')]
    #[DataProvider('storedCustomerCountProvider')]
    public function testReapplyingAOnceRedeemedCodeReportsAlreadyRedeemed(bool $clearStoredCustomerCount): void
    {
        if ($clearStoredCustomerCount) {
            Feature::skipTestIfActive('PROMOTION_REDEMPTION_OPTIMIZATION', $this);
        }

        $productId = Uuid::randomHex();
        $promotionCode = 'TESTCODE';
        $customerId = $this->createCustomer();
        $promotionId = $this->createOncePerCustomerPromotion($promotionCode);

        // 1) first checkout: redeem the code and submit the order
        $firstContext = $this->createCustomerContext($customerId);
        $this->createTestFixtureProduct($productId, 119, 19, static::getContainer(), $firstContext);

        $cart = $this->cartService->getCart($firstContext->getToken(), $firstContext);
        $cart = $this->addProduct($productId, 1, $cart, $this->cartService, $firstContext);
        $cart = $this->addPromotionCode($promotionCode, $cart, $this->cartService, $firstContext);

        // the promotion is eligible and applied on the first redemption
        static::assertCount(
            1,
            $cart->getLineItems()->filterType(PromotionProcessor::LINE_ITEM_TYPE),
            'Promotion should be applied on the first redemption'
        );

        $this->cartService->order($cart, $firstContext, new RequestDataBag());

        if ($clearStoredCustomerCount) {
            static::getContainer()->get(Connection::class)->executeStatement(
                'UPDATE promotion SET orders_per_customer_count = NULL WHERE id = :id',
                ['id' => Uuid::fromHexToBytes($promotionId)]
            );
        }

        // 2) new checkout with the same customer: applying the same code again is rejected clearly
        $secondContext = $this->createCustomerContext($customerId);
        $secondCart = $this->cartService->getCart($secondContext->getToken(), $secondContext);
        $secondCart = $this->addProduct($productId, 1, $secondCart, $this->cartService, $secondContext);
        $secondCart = $this->addPromotionCode($promotionCode, $secondCart, $this->cartService, $secondContext);

        $error = $secondCart->getErrors()->get('promotion-not-eligible');
        static::assertInstanceOf(
            PromotionNotEligibleError::class,
            $error,
            'Expected a "not eligible" error on the second redemption attempt'
        );
        static::assertSame(
            'promotion-not-eligible-already-redeemed',
            $error->getMessageKey(),
            'The error must carry the "already redeemed" reason'
        );

        static::assertFalse(
            $secondCart->getErrors()->has('promotion-not-found'),
            'The misleading "promotion not found" error must no longer be used for a redeemed code'
        );

        static::assertCount(
            0,
            $secondCart->getLineItems()->filterType(PromotionProcessor::LINE_ITEM_TYPE),
            'The exhausted promotion must not be applied again'
        );
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function storedCustomerCountProvider(): iterable
    {
        yield 'stored per-customer count holds the redemption' => [false];
        yield 'redemption is counted from the orders when the stored per-customer count is empty' => [true];
    }

    /**
     * @param list<string> $orderTransitions
     */
    #[Group('promotions')]
    #[DataProvider('orderTransitionProvider')]
    public function testOnlyACancelledOrderStopsCountingAgainstThePerCustomerLimit(array $orderTransitions, bool $redeemableAgain): void
    {
        $productId = Uuid::randomHex();
        $promotionCode = 'TESTCODE';
        $customerId = $this->createCustomer();
        $this->createOncePerCustomerPromotion($promotionCode);

        $firstContext = $this->createCustomerContext($customerId);
        $this->createTestFixtureProduct($productId, 119, 19, static::getContainer(), $firstContext);

        $cart = $this->cartService->getCart($firstContext->getToken(), $firstContext);
        $cart = $this->addProduct($productId, 1, $cart, $this->cartService, $firstContext);
        $cart = $this->addPromotionCode($promotionCode, $cart, $this->cartService, $firstContext);
        $orderId = $this->cartService->order($cart, $firstContext, new RequestDataBag());

        foreach ($orderTransitions as $orderTransition) {
            static::getContainer()->get(StateMachineRegistry::class)->transition(
                new Transition(OrderDefinition::ENTITY_NAME, $orderId, $orderTransition, 'stateId'),
                Context::createDefaultContext()
            );
        }

        $secondContext = $this->createCustomerContext($customerId);
        $secondCart = $this->cartService->getCart($secondContext->getToken(), $secondContext);
        $secondCart = $this->addProduct($productId, 1, $secondCart, $this->cartService, $secondContext);
        $secondCart = $this->addPromotionCode($promotionCode, $secondCart, $this->cartService, $secondContext);

        static::assertSame(!$redeemableAgain, $secondCart->getErrors()->has('promotion-not-eligible'));
        static::assertCount($redeemableAgain ? 1 : 0, $secondCart->getLineItems()->filterType(PromotionProcessor::LINE_ITEM_TYPE));
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function orderTransitionProvider(): iterable
    {
        yield 'cancelled order' => [[StateMachineTransitionActions::ACTION_CANCEL], true];
        yield 'cancelled and reopened order' => [[StateMachineTransitionActions::ACTION_CANCEL, StateMachineTransitionActions::ACTION_REOPEN], false];
        yield 'order in progress' => [[StateMachineTransitionActions::ACTION_PROCESS], false];
    }

    /**
     * @param array{maxRedemptionsPerCustomer?: int, maxRedemptionsGlobal?: int, useIndividualCodes?: bool, individualCodes?: list<array{code: string}>} $limit
     */
    #[Group('promotions')]
    #[DataProvider('redemptionLimitProvider')]
    public function testATestOrderDoesNotUseUpTheRedemptionLimit(array $limit): void
    {
        $productId = Uuid::randomHex();
        $promotionCode = 'TESTCODE';
        $customerId = $this->createCustomer();
        $this->createLimitedPromotion($promotionCode, $limit);

        $testContext = $this->createCustomerContext($customerId);
        $testContext->addState(CheckoutTestMode::STATE);
        $this->createTestFixtureProduct($productId, 119, 19, static::getContainer(), $testContext);

        $testCart = $this->cartService->getCart($testContext->getToken(), $testContext);
        $testCart = $this->addProduct($productId, 1, $testCart, $this->cartService, $testContext);
        $testCart = $this->addPromotionCode($promotionCode, $testCart, $this->cartService, $testContext);
        static::assertCount(1, $testCart->getLineItems()->filterType(PromotionProcessor::LINE_ITEM_TYPE));
        $this->cartService->order($testCart, $testContext, new RequestDataBag());

        $liveContext = $this->createCustomerContext($customerId);
        $liveCart = $this->cartService->getCart($liveContext->getToken(), $liveContext);
        $liveCart = $this->addProduct($productId, 1, $liveCart, $this->cartService, $liveContext);
        $liveCart = $this->addPromotionCode($promotionCode, $liveCart, $this->cartService, $liveContext);

        static::assertFalse($liveCart->getErrors()->has('promotion-not-eligible'));
        static::assertCount(1, $liveCart->getLineItems()->filterType(PromotionProcessor::LINE_ITEM_TYPE));
    }

    /**
     * @return iterable<string, array{array{maxRedemptionsPerCustomer?: int, maxRedemptionsGlobal?: int, useIndividualCodes?: bool, individualCodes?: list<array{code: string}>}}>
     */
    public static function redemptionLimitProvider(): iterable
    {
        yield 'once per customer, counted from the orders of the customer' => [['maxRedemptionsPerCustomer' => 1]];
        yield 'once in total, counted in the order count of the promotion' => [['maxRedemptionsGlobal' => 1]];
        yield 'an individual code, used up by the order that redeems it' => [['useIndividualCodes' => true, 'individualCodes' => [['code' => 'TESTCODE']]]];
    }

    private function createOncePerCustomerPromotion(string $code): string
    {
        return $this->createLimitedPromotion($code, ['maxRedemptionsPerCustomer' => 1]);
    }

    /**
     * @param array{maxRedemptionsPerCustomer?: int, maxRedemptionsGlobal?: int, useIndividualCodes?: bool, individualCodes?: list<array{code: string}>} $limit
     */
    private function createLimitedPromotion(string $code, array $limit): string
    {
        $promotionId = Uuid::randomHex();

        $this->promotionRepository->create([[
            'id' => $promotionId,
            'name' => 'Limited redemptions',
            'active' => true,
            'code' => $code,
            'useCodes' => true,
            'useIndividualCodes' => false,
            'salesChannels' => [
                ['salesChannelId' => TestDefaults::SALES_CHANNEL, 'priority' => 1],
            ],
            'discounts' => [
                [
                    'scope' => PromotionDiscountEntity::SCOPE_CART,
                    'type' => PromotionDiscountEntity::TYPE_ABSOLUTE,
                    'value' => 10,
                    'considerAdvancedRules' => false,
                ],
            ],
            ...$limit,
        ]], Context::createDefaultContext());

        return $promotionId;
    }

    private function createCustomerContext(string $customerId): SalesChannelContext
    {
        return static::getContainer()->get(SalesChannelContextFactory::class)->create(
            Uuid::randomHex(),
            TestDefaults::SALES_CHANNEL,
            [SalesChannelContextService::CUSTOMER_ID => $customerId]
        );
    }

    private function createCustomer(): string
    {
        $customerId = Uuid::randomHex();
        $addressId = Uuid::randomHex();

        $customer = [
            'id' => $customerId,
            'number' => '1337',
            'salutationId' => $this->getValidSalutationId(),
            'firstName' => 'Max',
            'lastName' => 'Mustermann',
            'customerNumber' => '1337',
            'email' => Uuid::randomHex() . '@example.com',
            'password' => TestDefaults::HASHED_PASSWORD,
            'groupId' => TestDefaults::FALLBACK_CUSTOMER_GROUP,
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'defaultBillingAddressId' => $addressId,
            'defaultShippingAddressId' => $addressId,
            'addresses' => [
                [
                    'id' => $addressId,
                    'customerId' => $customerId,
                    'countryId' => $this->getValidCountryId(),
                    'salutationId' => $this->getValidSalutationId(),
                    'firstName' => 'Max',
                    'lastName' => 'Mustermann',
                    'street' => 'Ebbinghoff 10',
                    'zipcode' => '48624',
                    'city' => 'Schöppingen',
                ],
            ],
        ];

        static::getContainer()
            ->get('customer.repository')
            ->upsert([$customer], Context::createDefaultContext());

        return $customerId;
    }
}
