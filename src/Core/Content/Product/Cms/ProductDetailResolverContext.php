<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\Cms;

use Shopware\Core\Content\Cms\DataResolver\ResolverContext\EntityResolverContext;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Property\PropertyGroupCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('discovery')]
class ProductDetailResolverContext extends EntityResolverContext
{
    public function __construct(
        SalesChannelContext $context,
        Request $request,
        SalesChannelProductDefinition $definition,
        private readonly SalesChannelProductEntity $product,
        public readonly ?PropertyGroupCollection $configurator = null,
    ) {
        parent::__construct($context, $request, $definition, $product);
    }

    public function getEntity(): SalesChannelProductEntity
    {
        return $this->product;
    }
}
