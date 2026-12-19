<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Flow\Rule;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Flow\Rule\OrderIsTestRule;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Container\AndRule;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('after-sales')]
class OrderIsTestRuleTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    public function testASavedConditionKeepsItsValue(): void
    {
        $ruleId = Uuid::randomHex();
        $context = Context::createDefaultContext();
        $ruleRepository = static::getContainer()->get('rule.repository');

        $ruleRepository->create([[
            'id' => $ruleId,
            'name' => 'Live orders',
            'priority' => 1,
            'conditions' => [['type' => OrderIsTestRule::RULE_NAME, 'value' => ['isTest' => false]]],
        ]], $context);

        $rule = $ruleRepository->search(new Criteria([$ruleId]), $context)->getEntities()->first();

        static::assertInstanceOf(RuleEntity::class, $rule);
        static::assertFalse($rule->isInvalid());
        static::assertEquals(new AndRule([new OrderIsTestRule(false)]), $rule->getPayload());
    }
}
