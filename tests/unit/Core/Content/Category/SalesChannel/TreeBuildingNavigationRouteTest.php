<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Category\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Category\SalesChannel\AbstractNavigationRoute;
use Shopware\Core\Content\Category\SalesChannel\NavigationRouteResponse;
use Shopware\Core\Content\Category\SalesChannel\TreeBuildingNavigationRoute;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(TreeBuildingNavigationRoute::class)]
class TreeBuildingNavigationRouteTest extends TestCase
{
    public function testBuildsTreeSortedByPositionAndSkipsHiddenCategories(): void
    {
        $tree = $this->loadNavigationTree([
            $this->createCategory('b', 'root', afterCategoryId: 'a'),
            $this->createCategory('b1', 'b'),
            $this->createCategory('a', 'root'),
            $this->createCategory('a2', 'a', afterCategoryId: 'a1'),
            $this->createCategory('a1', 'a'),
            $this->createCategory('a1x', 'a1'),
            $this->createCategory('inactive', 'root', afterCategoryId: 'b', active: false),
            $this->createCategory('inactive-child', 'inactive'),
            $this->createCategory('invisible', 'a', afterCategoryId: 'a2', visible: false),
            $this->createCategory('invisible-child', 'invisible'),
            $this->createCategory('orphan', 'unknown'),
            $this->createCategory('self-reference', 'self-reference'),
            $this->createCategory('root', 'b1'),
        ]);

        static::assertSame(
            [
                'a' => [
                    'a1' => ['a1x' => []],
                    'a2' => [],
                ],
                'b' => ['b1' => ['root' => []]],
            ],
            $this->convertToNestedIdArray($tree)
        );
    }

    public function testLooksUpEachParentIdOnlyOnce(): void
    {
        $parentIdLookups = 0;
        $categories = [];
        for ($i = 0; $i < 100; ++$i) {
            $categories[] = $this->createCategory('child-' . $i, 'root', parentIdLookups: $parentIdLookups);
            $categories[] = $this->createCategory('grandchild-' . $i, 'child-' . $i, parentIdLookups: $parentIdLookups);
        }

        $tree = $this->loadNavigationTree($categories);

        static::assertCount(100, $tree);
        static::assertSame(\count($categories), $parentIdLookups);
    }

    /**
     * @param list<CategoryEntity> $categories
     */
    private function loadNavigationTree(array $categories): CategoryCollection
    {
        $decorated = static::createStub(AbstractNavigationRoute::class);
        $decorated->method('load')->willReturn(new NavigationRouteResponse(new CategoryCollection($categories)));

        return (new TreeBuildingNavigationRoute($decorated))
            ->load('root', 'root', new Request(), Generator::generateSalesChannelContext(), new Criteria())
            ->getCategories();
    }

    private function createCategory(
        string $id,
        string $parentId,
        ?string $afterCategoryId = null,
        bool $active = true,
        bool $visible = true,
        ?int &$parentIdLookups = null,
    ): CategoryEntity {
        $category = new class extends CategoryEntity {
            public ?int $parentIdLookups = null;

            public function getParentId(): ?string
            {
                if ($this->parentIdLookups !== null) {
                    ++$this->parentIdLookups;
                }

                return parent::getParentId();
            }
        };

        $category->setId($id);
        $category->setParentId($parentId);
        if ($afterCategoryId !== null) {
            $category->setAfterCategoryId($afterCategoryId);
        }
        $category->setActive($active);
        $category->setVisible($visible);

        if ($parentIdLookups !== null) {
            $category->parentIdLookups = &$parentIdLookups;
        }

        return $category;
    }

    /**
     * @return array<string, mixed>
     */
    private function convertToNestedIdArray(CategoryCollection $categories): array
    {
        $tree = [];
        foreach ($categories as $category) {
            $tree[$category->getId()] = $this->convertToNestedIdArray($category->getChildren() ?? new CategoryCollection());
        }

        return $tree;
    }
}
