<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Category;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CategoryCollection::class)]
class CategoryCollectionTest extends TestCase
{
    public function testSortByNameUsesNaturalCaseInsensitiveOrder(): void
    {
        $collection = new CategoryCollection([
            $this->createCategoryEntity('c', 'Shoes 10'),
            $this->createCategoryEntity('a', 'shoes 2'),
            $this->createCategoryEntity('b', 'Bags'),
        ]);

        static::assertSame($collection, $collection->sortByName());

        static::assertSame(['b', 'a', 'c'], array_keys($collection->getElements()));
    }

    public function testSortByNamePreservesTheExistingOrderAndEntities(): void
    {
        $names = ['Shoes 10', 'shoes 2', 'SHOES 2', 'Äpfel', 'äpfel', '', '  Shoes 2', 'Shoes 02', '10', '2'];
        $categories = [];
        foreach ($names as $index => $name) {
            $categories[] = $this->createCategoryEntity('category-' . $index, $name);
        }

        $collection = new CategoryCollection($categories);
        $expected = $collection->getElements();
        uasort($expected, static fn (CategoryEntity $a, CategoryEntity $b): int => strnatcasecmp((string) $a->getTranslated()['name'], (string) $b->getTranslated()['name']));

        $collection->sortByName();

        static::assertSame($expected, $collection->getElements());
    }

    public function testSortByNameAcceptsEmptyAndSingleCollections(): void
    {
        $collection = new CategoryCollection();

        static::assertSame($collection, $collection->sortByName());
        static::assertSame([], $collection->getElements());

        $category = $this->createCategoryEntity('single', 'Only');
        $single = new CategoryCollection([$category]);

        static::assertSame($single, $single->sortByName());
        static::assertSame(['single' => $category], $single->getElements());
    }

    public function testIdAccessorsAndFilters(): void
    {
        $root = $this->createCategoryEntity('root', 'Root');
        $root->setMediaId('media-a');
        $child = $this->createCategoryEntity('child', 'Child');
        $child->setParentId('root');
        $child->setMediaId('media-b');
        $other = $this->createCategoryEntity('other', 'Other');
        $other->setParentId('elsewhere');

        $collection = new CategoryCollection([$root, $child, $other]);

        static::assertSame(['root', 'elsewhere'], array_values($collection->getParentIds()));
        static::assertSame(['media-a', 'media-b'], array_values($collection->getMediaIds()));
        static::assertSame(['child'], array_keys($collection->filterByParentId('root')->getElements()));
        static::assertSame(['root'], array_keys($collection->filterByMediaId('media-a')->getElements()));
    }

    public function testSortByPositionFollowsTheAfterCategoryChain(): void
    {
        $first = $this->createCategoryEntity('first', 'First');
        $first->setId('first');
        $second = $this->createCategoryEntity('second', 'Second');
        $second->setId('second');
        $second->setAfterCategoryId('first');
        $third = $this->createCategoryEntity('third', 'Third');
        $third->setId('third');
        $third->setAfterCategoryId('second');

        $collection = new CategoryCollection([$third, $first, $second]);

        static::assertSame($collection, $collection->sortByPosition());
        static::assertSame(['first', 'second', 'third'], array_keys($collection->getElements()));
    }

    public function testApiAlias(): void
    {
        static::assertSame('category_collection', (new CategoryCollection())->getApiAlias());
    }

    private function createCategoryEntity(string $id, string $name): CategoryEntity
    {
        $category = new CategoryEntity();
        $category->setUniqueIdentifier($id);
        $category->setTranslated(['name' => $name]);

        return $category;
    }
}
