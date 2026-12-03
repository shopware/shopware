<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel\Rule;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\CheckoutRuleScope;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Rule\RuleConstraints;
use Shopware\Core\Framework\Rule\RuleScope;
use Shopware\Core\Framework\Rule\SalesChannelRule;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Generator;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(SalesChannelRule::class)]
class SalesChannelRuleTest extends TestCase
{
    /**
     * @param list<string> $salesChannelIds
     */
    #[DataProvider('provideTestData')]
    public function testMatchesWithCorrectSalesChannel(string $operator, string $currentSalesChannel, ?array $salesChannelIds, bool $expected): void
    {
        $ruleScope = $this->createRuleScope($currentSalesChannel);

        $salesChannelRule = new SalesChannelRule($operator, $salesChannelIds);

        static::assertSame($expected, $salesChannelRule->match($ruleScope));
    }

    public static function provideTestData(): \Generator
    {
        yield 'matches with correct sales channel' => [
            Rule::OPERATOR_EQ,
            Uuid::fromStringToHex('test'),
            [Uuid::fromStringToHex('test')],
            true,
        ];

        yield 'matches with wrong sales channel' => [
            Rule::OPERATOR_EQ,
            Uuid::fromStringToHex('test'),
            [Uuid::fromStringToHex('test1')],
            false,
        ];

        yield 'matches with multiple sales channel' => [
            Rule::OPERATOR_EQ,
            Uuid::fromStringToHex('test'),
            [Uuid::fromStringToHex('test1'), Uuid::fromStringToHex('test'), Uuid::fromStringToHex('test2')],
            true,
        ];

        yield 'matches not equal with valid sales channel' => [
            Rule::OPERATOR_NEQ,
            Uuid::fromStringToHex('test'),
            [Uuid::fromStringToHex('test1')],
            true,
        ];

        yield 'matches not equal with invalid sales channel' => [
            Rule::OPERATOR_NEQ,
            Uuid::fromStringToHex('test'),
            [Uuid::fromStringToHex('test')],
            false,
        ];

        yield 'matches with empty sales channel ids' => [
            Rule::OPERATOR_EQ,
            Uuid::fromStringToHex('test'),
            [],
            false,
        ];

        yield 'matches with null channel ids' => [
            Rule::OPERATOR_EQ,
            Uuid::fromStringToHex('test'),
            null,
            false,
        ];
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed, the Agentic Commerce sales channel type moves to SwagAgenticCommerce.
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testItGetsConfig(): void
    {
        $config = (new SalesChannelRule(Rule::OPERATOR_EQ, []))->getConfig();

        static::assertSame(
            $this->expectedConfig([Defaults::SALES_CHANNEL_TYPE_PRODUCT_COMPARISON, Defaults::SALES_CHANNEL_TYPE_AGENTIC_COMMERCE]),
            $config->getData()
        );
    }

    public function testItGetsConfigWithoutTheAgenticCommerceTypeInTheMajor(): void
    {
        $config = (new SalesChannelRule(Rule::OPERATOR_EQ, []))->getConfig();

        static::assertSame(
            $this->expectedConfig([Defaults::SALES_CHANNEL_TYPE_PRODUCT_COMPARISON]),
            $config->getData()
        );
    }

    public function testProvidesConstraints(): void
    {
        $salesChannelRule = new SalesChannelRule(Rule::OPERATOR_EQ, []);
        $constraints = $salesChannelRule->getConstraints();

        static::assertArrayHasKey('salesChannelIds', $constraints);
        static::assertEquals(RuleConstraints::uuids(), $constraints['salesChannelIds']);

        static::assertArrayHasKey('operator', $constraints);
        static::assertEquals(RuleConstraints::uuidOperators(false), $constraints['operator']);
    }

    /**
     * @param list<string> $excludedTypeIds
     *
     * @return array<string, mixed>
     */
    private function expectedConfig(array $excludedTypeIds): array
    {
        return [
            'operatorSet' => [
                'operators' => [
                    '=',
                    '!=',
                ],
                'isMatchAny' => false,
            ],
            'fields' => [
                'salesChannelIds' => [
                    'name' => 'salesChannelIds',
                    'type' => 'multi-entity-id-select',
                    'config' => [
                        'entity' => 'sales_channel',
                        'criteria' => [
                            'associations' => [
                                'type',
                            ],
                            'filters' => [
                                [
                                    'type' => 'not',
                                    'operator' => 'AND',
                                    'queries' => [
                                        [
                                            'type' => 'equalsAny',
                                            'field' => 'type.id',
                                            'value' => $excludedTypeIds,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function createRuleScope(string $salesChannelId): RuleScope
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($salesChannelId);

        $salesChannelContext = Generator::generateSalesChannelContext(
            salesChannel: $salesChannel
        );

        return new CheckoutRuleScope(
            $salesChannelContext
        );
    }
}
