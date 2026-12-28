<?php declare(strict_types=1);

namespace Shopware\Core\Content\Seo\SeoUrl\SalesChannel;

use Shopware\Core\Content\Seo\SeoUrl\SeoUrlDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelDefinitionInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

#[Package('inventory')]
class SalesChannelSeoUrlDefinition extends SeoUrlDefinition implements SalesChannelDefinitionInterface
{
    public function processCriteria(Criteria $criteria, SalesChannelContext $context): void
    {
        $criteria->addFilter(new EqualsFilter('languageId', $context->getLanguageId()));
        $criteria->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
            new EqualsFilter('salesChannelId', $context->getSalesChannelId()),
            new EqualsFilter('salesChannelId', null),
        ]));
        if (!$criteria->hasFilter(EqualsFilter::class, 'isCanonical') && !$criteria->hasFilter(EqualsFilter::class, self::ENTITY_NAME . '.isCanonical')) {
            $criteria->addFilter(new EqualsFilter('isCanonical', true));
        }
        if (!$criteria->hasFilter(EqualsFilter::class, 'isDeleted') && !$criteria->hasFilter(EqualsFilter::class, self::ENTITY_NAME . '.isDeleted')) {
            $criteria->addFilter(new EqualsFilter('isDeleted', false));
        }
    }
}
