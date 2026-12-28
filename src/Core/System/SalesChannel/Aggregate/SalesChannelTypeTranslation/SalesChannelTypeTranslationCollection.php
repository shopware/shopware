<?php declare(strict_types=1);

namespace Shopware\Core\System\SalesChannel\Aggregate\SalesChannelTypeTranslation;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<SalesChannelTypeTranslationEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('discovery')]
class SalesChannelTypeTranslationCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getSalesChannelTypeIds(): array
    {
        return $this->fmap(static fn (SalesChannelTypeTranslationEntity $salesChannelTypeTranslation): string => $salesChannelTypeTranslation->getSalesChannelTypeId());
    }

    public function filterBySalesChannelId(string $id): self
    {
        return $this->filter(static fn (SalesChannelTypeTranslationEntity $salesChannelTypeTranslation): bool => $salesChannelTypeTranslation->getSalesChannelTypeId() === $id);
    }

    /**
     * @return array<string>
     */
    public function getLanguageIds(): array
    {
        return $this->fmap(static fn (SalesChannelTypeTranslationEntity $salesChannelTranslation): string => $salesChannelTranslation->getLanguageId());
    }

    public function filterByLanguageId(string $id): self
    {
        return $this->filter(static fn (SalesChannelTypeTranslationEntity $salesChannelTranslation): bool => $salesChannelTranslation->getLanguageId() === $id);
    }

    public function getApiAlias(): string
    {
        return 'sales_channel_type_translation_collection';
    }

    protected function getExpectedClass(): string
    {
        return SalesChannelTypeTranslationEntity::class;
    }
}
