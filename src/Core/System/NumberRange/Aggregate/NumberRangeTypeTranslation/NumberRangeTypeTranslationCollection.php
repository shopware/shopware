<?php declare(strict_types=1);

namespace Shopware\Core\System\NumberRange\Aggregate\NumberRangeTypeTranslation;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<NumberRangeTypeTranslationEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('framework')]
class NumberRangeTypeTranslationCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getNumberRangeTypeIds(): array
    {
        return $this->fmap(static fn (NumberRangeTypeTranslationEntity $numberRangeTypeTranslation): string => $numberRangeTypeTranslation->getNumberRangeTypeId());
    }

    public function filterByNumberRangeTypeId(string $id): self
    {
        return $this->filter(static fn (NumberRangeTypeTranslationEntity $numberRangeTypeTranslation): bool => $numberRangeTypeTranslation->getNumberRangeTypeId() === $id);
    }

    /**
     * @return array<string>
     */
    public function getLanguageIds(): array
    {
        return $this->fmap(static fn (NumberRangeTypeTranslationEntity $numberRangeTypeTranslation): string => $numberRangeTypeTranslation->getLanguageId());
    }

    public function filterByLanguageId(string $id): self
    {
        return $this->filter(static fn (NumberRangeTypeTranslationEntity $numberRangeTypeTranslation): bool => $numberRangeTypeTranslation->getLanguageId() === $id);
    }

    public function getApiAlias(): string
    {
        return 'number_range_type_translation_collection';
    }

    protected function getExpectedClass(): string
    {
        return NumberRangeTypeTranslationEntity::class;
    }
}
