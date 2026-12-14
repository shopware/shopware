<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Promotion\Cart\Stub;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Promotion\Cart\PromotionExclusionTrait;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * @internal
 */
class ExclusionTraitUser
{
    use PromotionExclusionTrait {
        buildExclusions as public;
        isExcluded as public;
    }

    /**
     * @param array<string, bool> $requirements requirement check result per line item id
     */
    public function __construct(private readonly array $requirements = [])
    {
    }

    protected function isRequirementValid(LineItem $lineItem, Cart $calculated, SalesChannelContext $context): bool
    {
        return $this->requirements[$lineItem->getId()] ?? true;
    }
}
