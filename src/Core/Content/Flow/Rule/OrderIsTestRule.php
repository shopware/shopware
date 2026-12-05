<?php declare(strict_types=1);

namespace Shopware\Core\Content\Flow\Rule;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\FlowRule;
use Shopware\Core\Framework\Rule\RuleConfig;
use Shopware\Core\Framework\Rule\RuleConstraints;
use Shopware\Core\Framework\Rule\RuleScope;

/**
 * Matches test orders, so flows can treat them differently from live orders.
 *
 * @final
 */
#[Package('fundamentals@after-sales')]
class OrderIsTestRule extends FlowRule
{
    final public const RULE_NAME = 'orderIsTest';

    /**
     * @internal
     */
    public function __construct(protected bool $isTest = true)
    {
        parent::__construct();
    }

    public function match(RuleScope $scope): bool
    {
        if (!$scope instanceof FlowRuleScope) {
            return false;
        }

        return $this->isTest === $scope->getOrder()->isTest();
    }

    public function getConstraints(): array
    {
        return [
            'isTest' => RuleConstraints::bool(true),
        ];
    }

    public function getConfig(): RuleConfig
    {
        return (new RuleConfig())->booleanField('isTest');
    }
}
