<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\SalesChannel;

use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceContainer;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

#[Package('inventory')]
class HiddenCloseoutVariantLoader extends AbstractHiddenCloseoutVariantLoader
{
    public function getDecorated(): AbstractHiddenCloseoutVariantLoader
    {
        throw new DecorationPatternException(self::class);
    }

    public function load(array $containers, SalesChannelContext $context): array
    {
        return array_map(
            static fn (CheapestPriceContainer $container): array => $container->getHiddenCloseoutVariantIds(),
            $containers
        );
    }
}
