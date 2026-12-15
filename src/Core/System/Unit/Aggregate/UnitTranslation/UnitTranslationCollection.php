<?php declare(strict_types=1);

namespace Shopware\Core\System\Unit\Aggregate\UnitTranslation;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<UnitTranslationEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('inventory')]
class UnitTranslationCollection extends EntityCollection
{
    /**
     * @return array<string, string>
     */
    public function getUnitIds(): array
    {
        return $this->fmap(static fn (UnitTranslationEntity $unitTranslation): string => $unitTranslation->getUnitId());
    }

    public function filterByUnitId(string $id): self
    {
        return $this->filter(static fn (UnitTranslationEntity $unitTranslation): bool => $unitTranslation->getUnitId() === $id);
    }

    /**
     * @return array<string, string>
     */
    public function getLanguageIds(): array
    {
        return $this->fmap(static fn (UnitTranslationEntity $unitTranslation): string => $unitTranslation->getLanguageId());
    }

    public function filterByLanguageId(string $id): self
    {
        return $this->filter(static fn (UnitTranslationEntity $unitTranslation): bool => $unitTranslation->getLanguageId() === $id);
    }

    public function getApiAlias(): string
    {
        return 'unit_translation_collection';
    }

    protected function getExpectedClass(): string
    {
        return UnitTranslationEntity::class;
    }
}
