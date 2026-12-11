<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Customer\Rule;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Rule\ShippingStateRule;
use Shopware\Core\Content\Rule\Aggregate\RuleCondition\RuleConditionCollection;
use Shopware\Core\Content\Rule\RuleCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\Constraint\ArrayOfUuid;
use Shopware\Core\Test\Assert\WriteViolations;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Type;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[Group('rules')]
class ShippingStateRuleTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    /**
     * @var EntityRepository<RuleCollection>
     */
    private EntityRepository $ruleRepository;

    /**
     * @var EntityRepository<RuleConditionCollection>
     */
    private EntityRepository $conditionRepository;

    private Context $context;

    protected function setUp(): void
    {
        $this->ruleRepository = static::getContainer()->get('rule.repository');
        $this->conditionRepository = static::getContainer()->get('rule_condition.repository');
        $this->context = Context::createDefaultContext();
    }

    public function testValidationWithMissingStateIds(): void
    {
        WriteViolations::assertRejectedAt(
            [
                '/0/value/operator' => NotBlank::IS_BLANK_ERROR,
                '/0/value/stateIds' => NotBlank::IS_BLANK_ERROR,
            ],
            fn (): EntityWrittenContainerEvent => $this->conditionRepository->create([
                [
                    'type' => (new ShippingStateRule())->getName(),
                    'ruleId' => Uuid::randomHex(),
                ],
            ], $this->context)
        );
    }

    public function testValidationWithEmptyStateIds(): void
    {
        WriteViolations::assertRejectedAt(
            ['/0/value/stateIds' => NotBlank::IS_BLANK_ERROR],
            fn (): EntityWrittenContainerEvent => $this->conditionRepository->create([
                [
                    'type' => (new ShippingStateRule())->getName(),
                    'ruleId' => Uuid::randomHex(),
                    'value' => [
                        'stateIds' => [],
                        'operator' => ShippingStateRule::OPERATOR_EQ,
                    ],
                ],
            ], $this->context)
        );
    }

    public function testValidationWithStringStateIds(): void
    {
        WriteViolations::assertRejectedAt(
            ['/0/value/stateIds' => Type::INVALID_TYPE_ERROR],
            fn (): EntityWrittenContainerEvent => $this->conditionRepository->create([
                [
                    'type' => (new ShippingStateRule())->getName(),
                    'ruleId' => Uuid::randomHex(),
                    'value' => [
                        'stateIds' => 'STATE-ID-1',
                        'operator' => ShippingStateRule::OPERATOR_EQ,
                    ],
                ],
            ], $this->context)
        );
    }

    public function testValidationWithArrayOfInvalidStateIdTypes(): void
    {
        WriteViolations::assertRejectedAt(
            ['/0/value/stateIds' => [ArrayOfUuid::INVALID_TYPE_CODE, ArrayOfUuid::INVALID_TYPE_CODE, ArrayOfUuid::INVALID_TYPE_CODE]],
            fn (): EntityWrittenContainerEvent => $this->conditionRepository->create([
                [
                    'type' => (new ShippingStateRule())->getName(),
                    'ruleId' => Uuid::randomHex(),
                    'value' => [
                        'stateIds' => ['STATE-ID-1', true, 3, Uuid::randomHex()],
                        'operator' => ShippingStateRule::OPERATOR_EQ,
                    ],
                ],
            ], $this->context)
        );
    }

    public function testIfRuleIsConsistent(): void
    {
        $ruleId = Uuid::randomHex();
        $this->ruleRepository->create(
            [['id' => $ruleId, 'name' => 'Demo rule', 'priority' => 1]],
            $this->context
        );

        $id = Uuid::randomHex();
        $this->conditionRepository->create([
            [
                'id' => $id,
                'type' => (new ShippingStateRule())->getName(),
                'ruleId' => $ruleId,
                'value' => [
                    'stateIds' => [Uuid::randomHex(), Uuid::randomHex()],
                    'operator' => ShippingStateRule::OPERATOR_EQ,
                ],
            ],
        ], $this->context);

        static::assertNotNull($this->conditionRepository->search(new Criteria([$id]), $this->context)->getEntities()->get($id));
        $this->ruleRepository->delete([['id' => $ruleId]], $this->context);
        $this->conditionRepository->delete([['id' => $id]], $this->context);
    }
}
