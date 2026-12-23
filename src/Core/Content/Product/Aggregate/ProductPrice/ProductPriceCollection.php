<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\Aggregate\ProductPrice;

use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<ProductPriceEntity>
 */
#[Package('inventory')]
class ProductPriceCollection extends EntityCollection
{
    public function getApiAlias(): string
    {
        return 'product_price_collection';
    }

    public function filterByRuleId(string $ruleId): self
    {
        return $this->filter(static fn (ProductPriceEntity $price): bool => $ruleId === $price->getRuleId());
    }

    public function sortByQuantity(): void
    {
        $this->sort(static fn (ProductPriceEntity $a, ProductPriceEntity $b): int => $a->getQuantityStart() <=> $b->getQuantityStart());
    }

    public function sortByPrice(Context $context): void
    {
        $gross = $context->getTaxState() === CartPrice::TAX_STATE_GROSS;
        $this->sortBy(static function (ProductPriceEntity $entity) use ($gross): float {
            $price = $entity->getPrice()->first();

            return $price === null ? 0.0 : ($gross ? $price->getGross() : $price->getNet());
        });
    }

    protected function getExpectedClass(): string
    {
        return ProductPriceEntity::class;
    }
}
