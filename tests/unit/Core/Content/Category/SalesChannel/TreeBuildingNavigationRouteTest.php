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
        $tree = $this->loadTree([
            $this->category('b', 'root', afterCategoryId: 'a'),
            $this->category('b1', 'b'),
            $this->category('a', 'root'),
            $this->category('a2', 'a', afterCategoryId: 'a1'),
            $this->category('a1', 'a'),
            $this->category('a1x', 'a1'),
            $this->category('inactive', 'root', afterCategoryId: 'b', active: false),
            $this->category('inactive-child', 'inactive'),
            $this->category('invisible', 'a', afterCategoryId: 'a2', visible: false),
            $this->category('invisible-child', 'invisible'),
            $this->category('orphan', 'unknown'),
            $this->category('self-reference', 'self-reference'),
            $this->category('root', 'b1'),
        ]);

        static::assertSame(
            [
                'a' => [
                    'a1' => ['a1x' => []],
                    'a2' => [],
                ],
                'b' => ['b1' => ['root' => []]],
            ],
            $this->toArray($tree)
        );
    }

    public function testLooksUpEachParentIdOnlyOnce(): void
    {
        $lookups = 0;
        $categories = [];
        for ($i = 0; $i < 100; ++$i) {
            $categories[] = $this->category('child-' . $i, 'root', lookups: $lookups);
            $categories[] = $this->category('grandchild-' . $i, 'child-' . $i, lookups: $lookups);
        }

        $tree = $this->loadTree($categories);

        static::assertCount(100, $tree);
        static::assertSame(\count($categories), $lookups);
    }

    /**
     * @param list<CategoryEntity> $categories
     */
    private function loadTree(array $categories): CategoryCollection
    {
        $decorated = static::createStub(AbstractNavigationRoute::class);
        $decorated->method('load')->willReturn(new NavigationRouteResponse(new CategoryCollection($categories)));

        return (new TreeBuildingNavigationRoute($decorated))
            ->load('root', 'root', new Request(), Generator::generateSalesChannelContext(), new Criteria())
            ->getCategories();
    }

    private function category(
        string $id,
        string $parentId,
        ?string $afterCategoryId = null,
        bool $active = true,
        bool $visible = true,
        ?int &$lookups = null,
    ): CategoryEntity {
        $category = new class extends CategoryEntity {
            public ?int $lookups = null;

            public function getParentId(): ?string
            {
                if ($this->lookups !== null) {
                    ++$this->lookups;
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

        if ($lookups !== null) {
            $category->lookups = &$lookups;
        }

        return $category;
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(CategoryCollection $categories): array
    {
        $tree = [];
        foreach ($categories as $category) {
            $tree[$category->getId()] = $this->toArray($category->getChildren() ?? new CategoryCollection());
        }

        return $tree;
    }
}
