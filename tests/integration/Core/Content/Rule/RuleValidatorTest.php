<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Rule;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Rule\AlwaysValidRule;
use Shopware\Core\Checkout\Cart\Rule\CartAmountRule;
use Shopware\Core\Checkout\Cart\Rule\CartPositionPriceRule;
use Shopware\Core\Checkout\Cart\Rule\CartShippingCostRule;
use Shopware\Core\Checkout\Cart\Rule\CartTotalPurchasePriceRule;
use Shopware\Core\Checkout\Cart\Rule\CartVolumeRule;
use Shopware\Core\Checkout\Cart\Rule\CartWeightRule;
use Shopware\Core\Checkout\Cart\Rule\GoodsPriceRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemDimensionHeightRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemDimensionLengthRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemDimensionLongestAndGirthRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemDimensionLongestAndShortestRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemDimensionVolumeRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemDimensionWeightRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemDimensionWidthRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemListPriceRatioRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemListPriceRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemPurchasePriceRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemScope;
use Shopware\Core\Checkout\Cart\Rule\LineItemTotalPriceRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemUnitPriceRule;
use Shopware\Core\Checkout\Customer\Rule\CustomerAgeRule;
use Shopware\Core\Checkout\Customer\Rule\CustomerGroupRule;
use Shopware\Core\Checkout\Customer\Rule\DaysSinceFirstLoginRule;
use Shopware\Core\Checkout\Customer\Rule\DaysSinceLastLoginRule;
use Shopware\Core\Checkout\Customer\Rule\DaysSinceLastOrderRule;
use Shopware\Core\Checkout\Customer\Rule\OrderTotalAmountRule;
use Shopware\Core\Checkout\Promotion\Rule\PromotionValueRule;
use Shopware\Core\Content\Flow\Rule\OrderDaysSincePlacedRule;
use Shopware\Core\Content\Rule\Aggregate\RuleCondition\RuleConditionCollection;
use Shopware\Core\Content\Rule\Aggregate\RuleCondition\RuleConditionEntity;
use Shopware\Core\Content\Rule\RuleCollection;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Framework\Api\Sync\SyncBehavior;
use Shopware\Core\Framework\Api\Sync\SyncOperation;
use Shopware\Core\Framework\Api\Sync\SyncService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Container\AndRule;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Assert\WriteViolations;
use Shopware\Core\Test\Checkout\CartRuleFixture;
use Symfony\Component\Validator\Constraints\AtLeastOneOf;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
class RuleValidatorTest extends TestCase
{
    use IntegrationTestBehaviour;

    private Context $context;

    /**
     * @var EntityRepository<RuleConditionCollection>
     */
    private EntityRepository $ruleConditionRepository;

    /**
     * @var EntityRepository<RuleCollection>
     */
    private EntityRepository $ruleRepository;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
        $this->ruleRepository = static::getContainer()->get('rule.repository');
        $this->ruleConditionRepository = static::getContainer()->get('rule_condition.repository');
    }

    /**
     * @param array<array<string, string|array<string, mixed>>> $conditions
     */
    #[DataProvider('providerRuleCases')]
    public function testItCanCreateRulesOnValidInput(string $conditionId, array $conditions): void
    {
        $ruleId = Uuid::randomHex();

        $this->ruleRepository->create([
            [
                'id' => $ruleId,
                'name' => 'super rule',
                'priority' => 15,
                'conditions' => $conditions,
            ],
        ], $this->context);

        $criteria = new Criteria([$ruleId]);
        $criteria->addAssociation('conditions');

        $rule = $this->ruleRepository->search($criteria, $this->context)->getEntities()->get($ruleId);
        static::assertInstanceOf(RuleEntity::class, $rule);

        /** @var RuleConditionCollection $ruleConditions */
        $ruleConditions = $rule->getConditions();
        static::assertCount(1, $ruleConditions);
        static::assertNotNull($ruleConditions->get($conditionId));
    }

    /**
     * @param array<string, string> $additionalValues
     */
    #[DataProvider('provideFloatRuleConditions')]
    public function testAcceptsNumbersInFloatRuleConditions(string $type, string $field, array $additionalValues = []): void
    {
        WriteViolations::assertAccepted(fn (): string => $this->createRuleWithFloatCondition($type, $field, value: 12, additionalValues: $additionalValues));
        WriteViolations::assertAccepted(fn (): string => $this->createRuleWithFloatCondition($type, $field, value: 12.5, additionalValues: $additionalValues));
    }

    /**
     * @deprecated tag:v6.8.0 - Remove with the v6.8.0.0 feature flag
     *
     * @param array<string, string> $additionalValues
     */
    #[DataProvider('provideFloatRuleConditions')]
    public function testAcceptsNumericStringsInLegacyFloatRuleConditions(string $type, string $field, array $additionalValues = []): void
    {
        Feature::skipTestIfActive('v6.8.0.0', $this);

        WriteViolations::assertAccepted(fn (): string => $this->createRuleWithFloatCondition($type, $field, value: '12.5', additionalValues: $additionalValues));
    }

    /**
     * @deprecated tag:v6.8.0 - Remove with the v6.8.0.0 feature flag
     */
    public function testLegacyNumericStringAmountLoadsAsNullAndDoesNotMatch(): void
    {
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $ruleId = $this->createRuleWithFloatCondition(LineItemTotalPriceRule::RULE_NAME, field: 'amount', value: '12.5', additionalValues: []);
        $condition = $this->loadLineItemTotalPriceCondition($ruleId);

        $values = $condition->getVars();
        static::assertArrayHasKey('amount', $values);
        static::assertNull($values['amount']);

        $lineItem = CartRuleFixture::createLineItemWithPrice(type: LineItem::PRODUCT_LINE_ITEM_TYPE, price: 12.5);
        $scope = new LineItemScope($lineItem, static::createStub(SalesChannelContext::class));
        static::assertFalse($condition->match($scope));
    }

    #[TestWith([12], 'integer amount')]
    #[TestWith([12.5], 'float amount')]
    public function testNumericAmountLoadsAndMatches(int|float $amount): void
    {
        $ruleId = $this->createRuleWithFloatCondition(LineItemTotalPriceRule::RULE_NAME, field: 'amount', value: $amount, additionalValues: []);
        $condition = $this->loadLineItemTotalPriceCondition($ruleId);

        $values = $condition->getVars();
        static::assertArrayHasKey('amount', $values);
        static::assertSame((float) $amount, $values['amount']);

        $lineItem = CartRuleFixture::createLineItemWithPrice(type: LineItem::PRODUCT_LINE_ITEM_TYPE, price: $amount);
        $scope = new LineItemScope($lineItem, static::createStub(SalesChannelContext::class));
        static::assertTrue($condition->match($scope));
    }

    /**
     * @param array<string, string> $additionalValues
     */
    #[DataProvider('provideFloatRuleConditions')]
    public function testRejectsNumericStringsInFloatRuleConditions(string $type, string $field, array $additionalValues = []): void
    {
        Feature::skipTestIfInActive('v6.8.0.0', $this);

        WriteViolations::assertRejected(
            [AtLeastOneOf::AT_LEAST_ONE_OF_ERROR],
            fn (): string => $this->createRuleWithFloatCondition($type, $field, value: '12.5', additionalValues: $additionalValues),
        );
    }

    public function testItThrowsIfTypeIsMissing(): void
    {
        $ruleData = [
            [
                'name' => 'super rule',
                'priority' => 15,
                'conditions' => [
                    [
                        'type' => 'customerOrderCount',
                        'value' => [
                            'operator' => '=',
                            'count' => 6,
                        ],
                    ], [
                        'value' => [
                            'operator' => '=',
                            'count' => 6,
                        ],
                    ],
                ],
            ],
        ];

        try {
            $this->ruleRepository->create($ruleData, $this->context);
        } catch (WriteException $we) {
            $violations = iterator_to_array($we->getErrors());

            static::assertCount(1, $violations);
            static::assertSame('/0/conditions/1/type', $violations[0]['source']['pointer']);
        }
    }

    public function testWithChildren(): void
    {
        $ruleData = [
            [
                'name' => 'super rule',
                'priority' => 15,
                'conditions' => [
                    [
                        'type' => 'customerOrderCount',
                        'value' => [
                            'operator' => '=',
                            'count' => 6,
                        ],
                        'children' => [
                            [
                                'value' => [
                                    'operator' => '=',
                                    'count' => 6,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        try {
            $this->ruleRepository->create($ruleData, $this->context);
        } catch (WriteException $we) {
            $violations = iterator_to_array($we->getErrors());

            static::assertCount(1, $violations);
            static::assertSame('/0/conditions/0/children/0/type', $violations[0]['source']['pointer']);
        }
    }

    public function testItThrowsIfTypeIsInvalid(): void
    {
        $ruleData = [
            [
                'name' => 'super rule',
                'priority' => 15,
                'conditions' => [
                    [
                        'type' => 'someTypeThatIsHopefullyNotRegistered',
                        'value' => [
                            'operator' => '=',
                            'count' => 6,
                        ],
                    ],
                ],
            ],
        ];

        try {
            $this->ruleRepository->create($ruleData, $this->context);
        } catch (WriteException $we) {
            $violations = iterator_to_array($we->getErrors());

            static::assertCount(1, $violations);
            static::assertSame('/0/conditions/0/type', $violations[0]['source']['pointer']);
        }
    }

    public function testItThrowsIfValueIsMissing(): void
    {
        $ruleData = [
            [
                'name' => 'super rule',
                'priority' => 15,
                'conditions' => [
                    [
                        'type' => 'customerOrderCount',
                    ],
                ],
            ],
        ];

        try {
            $this->ruleRepository->create($ruleData, $this->context);
        } catch (WriteException $we) {
            $violations = iterator_to_array($we->getErrors());

            static::assertCount(2, $violations);
            static::assertSame('/0/conditions/0/value/count', $violations[0]['source']['pointer']);
            static::assertSame('/0/conditions/0/value/operator', $violations[1]['source']['pointer']);
        }
    }

    public function testItThrowsIfValueContainsInvalidField(): void
    {
        $ruleData = [
            [
                'name' => 'super rule',
                'priority' => 15,
                'conditions' => [
                    [
                        'type' => 'customerOrderCount',
                        'value' => [
                            'operator' => '=',
                            'count' => 6,
                            'thisFieldIsNotValid' => true,
                        ],
                    ],
                ],
            ],
        ];

        try {
            $this->ruleRepository->create($ruleData, $this->context);
        } catch (WriteException $we) {
            $violations = iterator_to_array($we->getErrors());

            static::assertCount(1, $violations);
            static::assertSame('/0/conditions/0/value/thisFieldIsNotValid', $violations[0]['source']['pointer']);
        }
    }

    public function testItCanUpdateValueOnly(): void
    {
        $customerOderCountId = Uuid::randomHex();

        $this->ruleRepository->create([
            [
                'name' => 'super rule',
                'priority' => 15,
                'conditions' => [
                    [
                        'id' => $customerOderCountId,
                        'type' => 'customerOrderCount',
                        'value' => [
                            'operator' => '=',
                            'count' => 6,
                        ],
                    ],
                ],
            ],
        ], $this->context);

        $newValue = [
            'count' => 12,
            'operator' => '=',
        ];

        $this->ruleConditionRepository->update([
            [
                'id' => $customerOderCountId,
                'value' => $newValue,
            ],
        ], $this->context);

        $updatedCondition = $this->ruleConditionRepository->search(new Criteria([$customerOderCountId]), $this->context)
            ->getEntities()->get($customerOderCountId);
        static::assertInstanceOf(RuleConditionEntity::class, $updatedCondition);

        static::assertSame('customerOrderCount', $updatedCondition->getType());
        static::assertSame($newValue, $updatedCondition->getValue());
    }

    public function testItThrowsIfNewTypeMismatchesValue(): void
    {
        $customerOrderCountId = Uuid::randomHex();

        $this->ruleRepository->create([
            [
                'name' => 'super rule',
                'priority' => 15,
                'conditions' => [
                    [
                        'id' => $customerOrderCountId,
                        'type' => 'customerOrderCount',
                        'value' => [
                            'operator' => '=',
                            'count' => 6,
                        ],
                    ],
                ],
            ],
        ], $this->context);

        try {
            $this->ruleConditionRepository->update([
                [
                    'id' => $customerOrderCountId,
                    'type' => 'orContainer',
                ],
            ], $this->context);
        } catch (WriteException $we) {
            $violations = iterator_to_array($we->getErrors());
            $pointer = array_column(array_column($violations, 'source'), 'pointer');

            static::assertCount(2, $pointer);
            static::assertContains('/0/value/count', $pointer);
            static::assertContains('/0/value/operator', $pointer);
        }
    }

    public function testItCanClearValueWhenConditionTypeChanges(): void
    {
        $customerGroupConditionId = Uuid::randomHex();

        $this->ruleRepository->create([
            [
                'name' => 'super rule',
                'priority' => 15,
                'conditions' => [
                    [
                        'id' => $customerGroupConditionId,
                        'type' => CustomerGroupRule::RULE_NAME,
                        'value' => [
                            'customerGroupIds' => [Uuid::randomHex()],
                            'operator' => CustomerGroupRule::OPERATOR_EQ,
                        ],
                    ],
                ],
            ],
        ], $this->context);

        $this->ruleConditionRepository->update([
            [
                'id' => $customerGroupConditionId,
                'type' => AlwaysValidRule::RULE_NAME,
                'value' => null,
            ],
        ], $this->context);

        $updatedCondition = $this->ruleConditionRepository->search(new Criteria([$customerGroupConditionId]), $this->context)
            ->getEntities()->get($customerGroupConditionId);

        static::assertInstanceOf(RuleConditionEntity::class, $updatedCondition);
        static::assertSame(AlwaysValidRule::RULE_NAME, $updatedCondition->getType());
        static::assertNull($updatedCondition->getValue());
    }

    public function testATypeAndAValueWrittenInTwoWritesOfOneRequestAreCheckedTogether(): void
    {
        $conditionId = Uuid::randomHex();

        $this->ruleRepository->create([
            [
                'name' => 'super rule',
                'priority' => 15,
                'conditions' => [
                    [
                        'id' => $conditionId,
                        'type' => 'customerOrderCount',
                        'value' => [
                            'operator' => '=',
                            'count' => 6,
                        ],
                    ],
                ],
            ],
        ], $this->context);

        try {
            static::getContainer()->get(SyncService::class)->sync([
                new SyncOperation('type', 'rule_condition', SyncOperation::ACTION_UPSERT, [[
                    'id' => $conditionId,
                    'type' => CustomerGroupRule::RULE_NAME,
                    'value' => ['customerGroupIds' => [Uuid::randomHex()], 'operator' => CustomerGroupRule::OPERATOR_EQ],
                ]]),
                new SyncOperation('value', 'rule_condition', SyncOperation::ACTION_UPSERT, [[
                    'id' => $conditionId,
                    'value' => ['operator' => '=', 'count' => 6],
                ]]),
            ], $this->context, new SyncBehavior());
            static::fail('Expected the write to be rejected.');
        } catch (WriteException $exception) {
            static::assertSame(
                ['/value/0/value/count', '/value/0/value/customerGroupIds'],
                array_column(array_column(iterator_to_array($exception->getErrors()), 'source'), 'pointer')
            );
        }
    }

    /**
     * @return iterable<string, array{string, array<array<string, string|array<string, mixed>>>}>
     */
    public static function providerRuleCases(): iterable
    {
        $conditionId = Uuid::randomHex();
        yield 'customerOrderCount rule' => [$conditionId, [
            [
                'id' => $conditionId,
                'type' => 'customerOrderCount',
                'value' => [
                    'operator' => '=',
                    'count' => 6,
                ],
            ],
        ]];

        yield 'orderCustomField rule' => [$conditionId, [
            [
                'id' => $conditionId,
                'type' => 'orderCustomField',
                'value' => [
                    'operator' => '=',
                    'selectedField' => Uuid::randomHex(),
                    'selectedFieldSet' => Uuid::randomHex(),
                    'renderedFieldValue' => 'string',
                    'renderedField' => [
                        'type' => 'text',
                    ],
                ],
            ],
        ]];

        yield 'customerCustomField rule' => [$conditionId, [
            [
                'id' => $conditionId,
                'type' => 'orderCustomField',
                'value' => [
                    'operator' => '=',
                    'selectedField' => Uuid::randomHex(),
                    'selectedFieldSet' => Uuid::randomHex(),
                    'renderedFieldValue' => 'string',
                    'renderedField' => [
                        'type' => 'text',
                    ],
                ],
            ],
        ]];
    }

    /**
     * @return iterable<string, array{string, string, 2?: array<string, string>}>
     */
    public static function provideFloatRuleConditions(): iterable
    {
        yield 'cart amount' => [CartAmountRule::RULE_NAME, 'amount'];
        yield 'cart position price' => [CartPositionPriceRule::RULE_NAME, 'amount'];
        yield 'cart shipping cost' => [CartShippingCostRule::RULE_NAME, 'cartShippingCost'];
        yield 'cart total purchase price' => [CartTotalPurchasePriceRule::RULE_NAME, 'amount', ['type' => CartPrice::TAX_STATE_GROSS]];
        yield 'cart volume' => [CartVolumeRule::RULE_NAME, 'volume'];
        yield 'cart weight' => [CartWeightRule::RULE_NAME, 'weight'];
        yield 'goods price' => [GoodsPriceRule::RULE_NAME, 'amount'];
        yield 'item height' => [LineItemDimensionHeightRule::RULE_NAME, 'amount'];
        yield 'item length' => [LineItemDimensionLengthRule::RULE_NAME, 'amount'];
        yield 'item longest side and girth' => [LineItemDimensionLongestAndGirthRule::RULE_NAME, 'amount'];
        yield 'item longest and shortest side' => [LineItemDimensionLongestAndShortestRule::RULE_NAME, 'amount'];
        yield 'item volume' => [LineItemDimensionVolumeRule::RULE_NAME, 'amount'];
        yield 'item weight' => [LineItemDimensionWeightRule::RULE_NAME, 'amount'];
        yield 'item width' => [LineItemDimensionWidthRule::RULE_NAME, 'amount'];
        yield 'item list price' => [LineItemListPriceRule::RULE_NAME, 'amount'];
        yield 'item list price ratio' => [LineItemListPriceRatioRule::RULE_NAME, 'amount'];
        yield 'item purchase price' => [LineItemPurchasePriceRule::RULE_NAME, 'amount', ['type' => CartPrice::TAX_STATE_GROSS]];
        yield 'item total price' => [LineItemTotalPriceRule::RULE_NAME, 'amount'];
        yield 'item unit price' => [LineItemUnitPriceRule::RULE_NAME, 'amount'];
        yield 'customer age' => [CustomerAgeRule::RULE_NAME, 'age'];
        yield 'days since first login' => [DaysSinceFirstLoginRule::RULE_NAME, 'daysPassed'];
        yield 'days since last login' => [DaysSinceLastLoginRule::RULE_NAME, 'daysPassed'];
        yield 'days since last order' => [DaysSinceLastOrderRule::RULE_NAME, 'daysPassed'];
        yield 'order total amount' => [OrderTotalAmountRule::RULE_NAME, 'amount'];
        yield 'promotion value' => [PromotionValueRule::RULE_NAME, 'amount'];
        yield 'days since order was placed' => [OrderDaysSincePlacedRule::RULE_NAME, 'daysPassed'];
    }

    /**
     * @param array<string, string> $additionalValues
     */
    private function createRuleWithFloatCondition(
        string $type,
        string $field,
        int|float|string $value,
        array $additionalValues
    ): string {
        $ruleId = Uuid::randomHex();
        $this->ruleRepository->create([[
            'id' => $ruleId,
            'name' => 'Float condition',
            'priority' => 1,
        ]], $this->context);

        $this->ruleConditionRepository->create([[
            'id' => Uuid::randomHex(),
            'ruleId' => $ruleId,
            'type' => $type,
            'value' => [
                'operator' => Rule::OPERATOR_EQ,
                $field => $value,
                ...$additionalValues,
            ],
        ]], $this->context);

        return $ruleId;
    }

    private function loadLineItemTotalPriceCondition(string $ruleId): LineItemTotalPriceRule
    {
        $rule = $this->ruleRepository->search(new Criteria([$ruleId]), $this->context)->getEntities()->get($ruleId);
        static::assertInstanceOf(RuleEntity::class, $rule);

        $payload = $rule->getPayload();
        static::assertInstanceOf(AndRule::class, $payload);
        $condition = $payload->getRules()[0] ?? null;
        static::assertInstanceOf(LineItemTotalPriceRule::class, $condition);

        return $condition;
    }
}
