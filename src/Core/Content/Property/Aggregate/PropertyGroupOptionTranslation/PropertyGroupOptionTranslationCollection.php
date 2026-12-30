<?php declare(strict_types=1);

namespace Shopware\Core\Content\Property\Aggregate\PropertyGroupOptionTranslation;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<PropertyGroupOptionTranslationEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('inventory')]
class PropertyGroupOptionTranslationCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getPropertyGroupOptionIds(): array
    {
        return $this->fmap(static fn (PropertyGroupOptionTranslationEntity $propertyGroupOptionTranslation): string => $propertyGroupOptionTranslation->getPropertyGroupOptionId());
    }

    public function filterByPropertyGroupOptionId(string $id): self
    {
        return $this->filter(static fn (PropertyGroupOptionTranslationEntity $propertyGroupOptionTranslation): bool => $propertyGroupOptionTranslation->getPropertyGroupOptionId() === $id);
    }

    /**
     * @return array<string>
     */
    public function getLanguageIds(): array
    {
        return $this->fmap(static fn (PropertyGroupOptionTranslationEntity $propertyGroupOptionTranslation): string => $propertyGroupOptionTranslation->getLanguageId());
    }

    public function filterByLanguageId(string $id): self
    {
        return $this->filter(static fn (PropertyGroupOptionTranslationEntity $propertyGroupOptionTranslation): bool => $propertyGroupOptionTranslation->getLanguageId() === $id);
    }

    public function getApiAlias(): string
    {
        return 'product_group_option_translation_collection';
    }

    protected function getExpectedClass(): string
    {
        return PropertyGroupOptionTranslationEntity::class;
    }
}
