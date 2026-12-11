<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Promotion\Cart;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Container\OrRule;

#[Package('checkout')]
class PromotionPersonaRule extends OrRule
{
    public function getApiAlias(): string
    {
        return 'rule_promotionPersona';
    }
}
