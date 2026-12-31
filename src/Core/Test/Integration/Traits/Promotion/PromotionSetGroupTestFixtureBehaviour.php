<?php declare(strict_types=1);

namespace Shopware\Core\Test\Integration\Traits\Promotion;

use Shopware\Core\Checkout\Cart\Rule\LineItemRule;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionSetGroup\PromotionSetGroupEntity;
use Shopware\Core\Content\Rule\RuleCollection;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * @internal
 */
#[Package('checkout')]
trait PromotionSetGroupTestFixtureBehaviour
{
    /**
     * @param RuleEntity[] $rules
     */
    private function createSetGroup(string $packagerKey, float $value, string $sorterKey, array $rules): PromotionSetGroupEntity
    {
        $group = new PromotionSetGroupEntity();
        $group->setId(Uuid::randomBytes());

        $group->setPackagerKey($packagerKey);
        $group->setValue($value);
        $group->setSorterKey($sorterKey);
        $group->setSetGroupRules(new RuleCollection($rules));

        return $group;
    }

    private function createSetGroupWithRuleFixture(string $groupId, string $packagerKey, float $value, string $sorterKey, string $promotionId, string $ruleId, ContainerInterface $container): string
    {
        $repository = $container->get('promotion_setgroup.repository');

        $data = [
            'id' => $groupId,
            'promotionId' => $promotionId,
            'packagerKey' => $packagerKey,
            'sorterKey' => $sorterKey,
            'value' => $value,
            'setGroupRules' => [
                ['id' => $ruleId],
            ],
        ];

        $repository->create([$data], Context::createDefaultContext());

        return $groupId;
    }

    /**
     * @param array<string> $lineItemIds
     */
    private function createRule(string $name, array $lineItemIds, ContainerInterface $container): string
    {
        $ruleRepository = $container->get('rule.repository');

        $ruleId = Uuid::randomHex();
        $ruleRepository->create(
            [[
                'id' => $ruleId,
                'name' => $name,
                'priority' => 1,
                'conditions' => [[
                    'id' => Uuid::randomHex(),
                    'type' => (new LineItemRule())->getName(),
                    'value' => [
                        'identifiers' => $lineItemIds,
                        'operator' => Rule::OPERATOR_EQ,
                    ],
                ]],
            ]],
            Context::createDefaultContext()
        );

        return $ruleId;
    }
}
