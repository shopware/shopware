<?php declare(strict_types=1);

namespace Shopware\Core\Content\Property\Aggregate\PropertyGroupTranslation;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<PropertyGroupTranslationEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('inventory')]
class PropertyGroupTranslationCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getPropertyGroupIds(): array
    {
        return $this->fmap(static fn (PropertyGroupTranslationEntity $propertyGroupTranslation): string => $propertyGroupTranslation->getPropertyGroupId());
    }

    public function filterByPropertyGroupId(string $id): self
    {
        return $this->filter(static fn (PropertyGroupTranslationEntity $propertyGroupTranslation): bool => $propertyGroupTranslation->getPropertyGroupId() === $id);
    }

    /**
     * @return array<string>
     */
    public function getLanguageIds(): array
    {
        return $this->fmap(static fn (PropertyGroupTranslationEntity $propertyGroupTranslation): string => $propertyGroupTranslation->getLanguageId());
    }

    public function filterByLanguageId(string $id): self
    {
        return $this->filter(static fn (PropertyGroupTranslationEntity $propertyGroupTranslation): bool => $propertyGroupTranslation->getLanguageId() === $id);
    }

    public function getApiAlias(): string
    {
        return 'product_group_translation_collection';
    }

    protected function getExpectedClass(): string
    {
        return PropertyGroupTranslationEntity::class;
    }
}
