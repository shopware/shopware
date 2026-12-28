<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Customer\Rule;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Rule\CustomerGroupRule;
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
class CustomerGroupRuleTest extends TestCase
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

    public function testValidateWithMissingCustomerGroupIds(): void
    {
        WriteViolations::assertRejectedAt(
            [
                '/0/value/customerGroupIds' => NotBlank::IS_BLANK_ERROR,
                '/0/value/operator' => NotBlank::IS_BLANK_ERROR,
            ],
            fn (): EntityWrittenContainerEvent => $this->conditionRepository->create([
                [
                    'type' => (new CustomerGroupRule())->getName(),
                    'ruleId' => Uuid::randomHex(),
                ],
            ], $this->context)
        );
    }

    public function testValidateWithEmptyCustomerGroupIds(): void
    {
        WriteViolations::assertRejectedAt(
            ['/0/value/customerGroupIds' => NotBlank::IS_BLANK_ERROR],
            fn (): EntityWrittenContainerEvent => $this->conditionRepository->create([
                [
                    'type' => (new CustomerGroupRule())->getName(),
                    'ruleId' => Uuid::randomHex(),
                    'value' => [
                        'customerGroupIds' => [],
                        'operator' => CustomerGroupRule::OPERATOR_EQ,
                    ],
                ],
            ], $this->context)
        );
    }

    public function testValidateWithInvalidCustomerGroupIdsType(): void
    {
        WriteViolations::assertRejectedAt(
            ['/0/value/customerGroupIds' => Type::INVALID_TYPE_ERROR],
            fn (): EntityWrittenContainerEvent => $this->conditionRepository->create([
                [
                    'type' => (new CustomerGroupRule())->getName(),
                    'ruleId' => Uuid::randomHex(),
                    'value' => [
                        'customerGroupIds' => 'GROUP-ID',
                        'operator' => CustomerGroupRule::OPERATOR_EQ,
                    ],
                ],
            ], $this->context)
        );
    }

    public function testValidateWithInvalidCustomerGroupIdsUuid(): void
    {
        WriteViolations::assertRejectedAt(
            ['/0/value/customerGroupIds' => ArrayOfUuid::INVALID_TYPE_CODE],
            fn (): EntityWrittenContainerEvent => $this->conditionRepository->create([
                [
                    'type' => (new CustomerGroupRule())->getName(),
                    'ruleId' => Uuid::randomHex(),
                    'value' => [
                        'customerGroupIds' => ['GROUP-ID'],
                        'operator' => CustomerGroupRule::OPERATOR_EQ,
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
                'type' => (new CustomerGroupRule())->getName(),
                'ruleId' => $ruleId,
                'value' => [
                    'customerGroupIds' => [Uuid::randomHex(), Uuid::randomHex()],
                    'operator' => CustomerGroupRule::OPERATOR_EQ,
                ],
            ],
        ], $this->context);

        static::assertNotNull($this->conditionRepository->search(new Criteria([$id]), $this->context)->getEntities()->get($id));
        $this->ruleRepository->delete([['id' => $ruleId]], $this->context);
        $this->conditionRepository->delete([['id' => $id]], $this->context);
    }
}
