<?php declare(strict_types=1);

namespace Shopware\Core\Content\Category;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Util\AfterSort;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<CategoryEntity>
 */
#[Package('discovery')]
class CategoryCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getParentIds(): array
    {
        return $this->fmap(static fn (CategoryEntity $category): ?string => $category->getParentId());
    }

    public function filterByParentId(string $id): self
    {
        return $this->filter(static fn (CategoryEntity $category): bool => $category->getParentId() === $id);
    }

    /**
     * @return array<string>
     */
    public function getMediaIds(): array
    {
        return $this->fmap(static fn (CategoryEntity $category): ?string => $category->getMediaId());
    }

    public function filterByMediaId(string $id): self
    {
        return $this->filter(static fn (CategoryEntity $category): bool => $category->getMediaId() === $id);
    }

    public function sortByPosition(): self
    {
        $this->elements = AfterSort::sort($this->elements, 'afterCategoryId');

        return $this;
    }

    public function sortByName(): self
    {
        $this->sortBy(
            static fn (CategoryEntity $category): string => (string) $category->getTranslated()['name'],
            \SORT_NATURAL | \SORT_FLAG_CASE,
        );

        return $this;
    }

    public function getApiAlias(): string
    {
        return 'category_collection';
    }

    protected function getExpectedClass(): string
    {
        return CategoryEntity::class;
    }
}
