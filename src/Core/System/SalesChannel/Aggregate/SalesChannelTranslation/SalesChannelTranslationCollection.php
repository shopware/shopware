<?php declare(strict_types=1);

namespace Shopware\Core\System\SalesChannel\Aggregate\SalesChannelTranslation;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<SalesChannelTranslationEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('discovery')]
class SalesChannelTranslationCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getSalesChannelIds(): array
    {
        return $this->fmap(static fn (SalesChannelTranslationEntity $salesChannelTranslation): string => $salesChannelTranslation->getSalesChannelId());
    }

    public function filterBySalesChannelId(string $id): self
    {
        return $this->filter(static fn (SalesChannelTranslationEntity $salesChannelTranslation): bool => $salesChannelTranslation->getSalesChannelId() === $id);
    }

    /**
     * @return array<string>
     */
    public function getLanguageIds(): array
    {
        return $this->fmap(static fn (SalesChannelTranslationEntity $salesChannelTranslation): string => $salesChannelTranslation->getLanguageId());
    }

    public function filterByLanguageId(string $id): self
    {
        return $this->filter(static fn (SalesChannelTranslationEntity $salesChannelTranslation): bool => $salesChannelTranslation->getLanguageId() === $id);
    }

    public function getApiAlias(): string
    {
        return 'sales_channel_translation_collection';
    }

    protected function getExpectedClass(): string
    {
        return SalesChannelTranslationEntity::class;
    }
}
