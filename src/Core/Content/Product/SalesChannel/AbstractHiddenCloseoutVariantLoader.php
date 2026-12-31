<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\SalesChannel;

use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceContainer;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

#[Package('inventory')]
abstract class AbstractHiddenCloseoutVariantLoader
{
    abstract public function getDecorated(): AbstractHiddenCloseoutVariantLoader;

    /**
     * @param array<string, CheapestPriceContainer> $containers keyed by product id
     *
     * @return array<string, array<string, true>> hidden variant ids, keyed by product id
     */
    abstract public function load(array $containers, SalesChannelContext $context): array;
}
