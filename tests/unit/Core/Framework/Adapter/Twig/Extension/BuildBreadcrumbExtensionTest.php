<?php

declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig\Extension;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Category\SalesChannel\SalesChannelCategoryEntity;
use Shopware\Core\Content\Category\Service\CategoryBreadcrumbBuilder;
use Shopware\Core\Framework\Adapter\Twig\Extension\BuildBreadcrumbExtension;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\FieldVisibility;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticSalesChannelRepository;

/**
 * @internal
 *
 * @deprecated tag:v6.8.0 - Will be removed
 */
#[Package('framework')]
#[CoversClass(BuildBreadcrumbExtension::class)]
class BuildBreadcrumbExtensionTest extends TestCase
{
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetFunctions(): void
    {
        $functions = $this->getBuildBreadcrumbExtension()->getFunctions();

        static::assertSame('sw_breadcrumb_full', $functions[0]->getName());
        static::assertSame('sw_breadcrumb_full_by_id', $functions[1]->getName());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetFullBreadcrumbNoSeoBreadCrumb(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        $breadCrumb = $this->getBuildBreadcrumbExtension()
            ->getFullBreadcrumb([], new CategoryEntity(), $salesChannelContext);

        static::assertSame([], $breadCrumb);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetFullBreadcrumbWithEmptySeoBreadCrumb(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        $categoryBreadcrumbBuilder = static::createStub(CategoryBreadcrumbBuilder::class);
        $categoryBreadcrumbBuilder->method('build')->willReturn([]);

        $breadCrumb = $this->getBuildBreadcrumbExtension($categoryBreadcrumbBuilder)
            ->getFullBreadcrumb([], new CategoryEntity(), $salesChannelContext);

        static::assertSame([], $breadCrumb);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetFullBreadcrumbWithSeoBreadCrumb(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $categoryId = Uuid::randomHex();
        $notConsideredCategoryId = Uuid::randomHex();

        $categoryBreadcrumbBuilder = static::createStub(CategoryBreadcrumbBuilder::class);
        $categoryBreadcrumbBuilder->method('build')->willReturn([$categoryId => 'Home', $notConsideredCategoryId => 'Not considered']);

        $breadCrumb = $this->getBuildBreadcrumbExtension($categoryBreadcrumbBuilder, $categoryId)
            ->getFullBreadcrumb([], new CategoryEntity(), $salesChannelContext);

        static::assertArrayHasKey($categoryId, $breadCrumb);
        static::assertInstanceOf(SalesChannelCategoryEntity::class, $breadCrumb[$categoryId]);
        static::assertArrayNotHasKey($notConsideredCategoryId, $breadCrumb);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetFullBreadcrumbUsesSalesChannelContextFallback(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $category = new CategoryEntity();

        $categoryBreadcrumbBuilder = $this->createMock(CategoryBreadcrumbBuilder::class);
        $categoryBreadcrumbBuilder
            ->expects($this->once())
            ->method('build')
            ->with($category, $salesChannelContext->getSalesChannel())
            ->willReturn([]);

        $breadCrumb = $this->getBuildBreadcrumbExtension($categoryBreadcrumbBuilder)
            ->getFullBreadcrumb([
                'context' => Context::createDefaultContext(),
                'salesChannelContext' => $salesChannelContext,
            ], $category, Context::createDefaultContext());

        static::assertSame([], $breadCrumb);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetFullBreadcrumbByIdWithNonExistingCategoryId(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        $breadCrumb = $this->getBuildBreadcrumbExtension()
            ->getFullBreadcrumbById([], Uuid::randomHex(), $salesChannelContext);

        static::assertSame([], $breadCrumb);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetFullBreadcrumbById(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $categoryId = Uuid::randomHex();
        $notConsideredCategoryId = Uuid::randomHex();

        $categoryBreadcrumbBuilder = static::createStub(CategoryBreadcrumbBuilder::class);
        $categoryBreadcrumbBuilder->method('build')->willReturn([$categoryId => 'Home', $notConsideredCategoryId => 'Not considered']);

        $breadCrumb = $this->getBuildBreadcrumbExtension($categoryBreadcrumbBuilder, $categoryId)
            ->getFullBreadcrumbById([], $categoryId, $salesChannelContext);

        static::assertArrayHasKey($categoryId, $breadCrumb);
        static::assertInstanceOf(SalesChannelCategoryEntity::class, $breadCrumb[$categoryId]);
        static::assertArrayNotHasKey($notConsideredCategoryId, $breadCrumb);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetFullBreadcrumbMemoizesPerContextAndResets(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $otherSalesChannelContext = Generator::generateSalesChannelContext(
            baseContext: new Context(
                $salesChannelContext->getContext()->getSource(),
                [],
                $salesChannelContext->getCurrencyId(),
                [Uuid::randomHex()],
            ),
        );
        $categoryId = Uuid::randomHex();

        $categoryBreadcrumbBuilder = static::createStub(CategoryBreadcrumbBuilder::class);
        $categoryBreadcrumbBuilder->method('build')->willReturn([$categoryId => 'Home']);

        $firstResult = $this->createCategorySearchResult($categoryId);
        $secondResult = $this->createCategorySearchResult($categoryId);
        $thirdResult = $this->createCategorySearchResult($categoryId);

        /** @var StaticSalesChannelRepository<EntityCollection<SalesChannelCategoryEntity>> $salesChannelCategoryRepository */
        $salesChannelCategoryRepository = new StaticSalesChannelRepository([$firstResult, $secondResult, $thirdResult]);

        $extension = new BuildBreadcrumbExtension(
            $categoryBreadcrumbBuilder,
            $salesChannelCategoryRepository,
            new StaticEntityRepository([]),
        );

        $first = $extension->getFullBreadcrumb([], new CategoryEntity(), $salesChannelContext);
        $second = $extension->getFullBreadcrumb([], new CategoryEntity(), $salesChannelContext);
        static::assertSame($first, $second);

        $other = $extension->getFullBreadcrumb([], new CategoryEntity(), $otherSalesChannelContext);
        static::assertNotSame($first, $other);

        $extension->reset();
        $afterReset = $extension->getFullBreadcrumb([], new CategoryEntity(), $salesChannelContext);
        static::assertNotSame($first, $afterReset);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetFullBreadcrumbByIdMemoizesCategoryAndBreadcrumb(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $categoryId = Uuid::randomHex();

        $categoryBreadcrumbBuilder = static::createStub(CategoryBreadcrumbBuilder::class);
        $categoryBreadcrumbBuilder->method('build')->willReturn([$categoryId => 'Home']);

        $categoryLookupResult = $this->createCategorySearchResult($categoryId);
        $breadcrumbLookupResult = $this->createCategorySearchResult($categoryId);

        /** @var StaticSalesChannelRepository<EntityCollection<SalesChannelCategoryEntity>> $salesChannelCategoryRepository */
        $salesChannelCategoryRepository = new StaticSalesChannelRepository([$categoryLookupResult, $breadcrumbLookupResult]);

        $extension = new BuildBreadcrumbExtension(
            $categoryBreadcrumbBuilder,
            $salesChannelCategoryRepository,
            new StaticEntityRepository([]),
        );

        $first = $extension->getFullBreadcrumbById([], $categoryId, $salesChannelContext);
        $second = $extension->getFullBreadcrumbById([], $categoryId, $salesChannelContext);

        static::assertSame($first, $second);
        static::assertArrayHasKey($categoryId, $first);
    }

    /**
     * @return EntitySearchResult<EntityCollection<SalesChannelCategoryEntity>>
     */
    private function createCategorySearchResult(string $categoryId): EntitySearchResult
    {
        $category = new SalesChannelCategoryEntity();
        $category->setUniqueIdentifier($categoryId);
        $category->internalSetEntityData(CategoryDefinition::ENTITY_NAME, new FieldVisibility([]));

        return new EntitySearchResult(
            CategoryDefinition::ENTITY_NAME,
            1,
            new EntityCollection([$category]),
            null,
            new Criteria(),
            Context::createDefaultContext(),
        );
    }

    private function getBuildBreadcrumbExtension(?CategoryBreadcrumbBuilder $categoryBreadcrumbBuilder = null, ?string $categoryId = null): BuildBreadcrumbExtension
    {
        $categoryBreadcrumbBuilder ??= static::createStub(CategoryBreadcrumbBuilder::class);

        $categories = new CategoryCollection();
        if ($categoryId !== null) {
            $category = new SalesChannelCategoryEntity();
            $category->setUniqueIdentifier($categoryId);
            $category->internalSetEntityData(CategoryDefinition::ENTITY_NAME, new FieldVisibility([]));
            $categories->add($category);
        }

        $entitySearchResult = new EntitySearchResult(
            CategoryDefinition::ENTITY_NAME,
            1,
            $categories,
            null,
            new Criteria(),
            Context::createDefaultContext(),
        );

        /** @var StaticSalesChannelRepository<EntityCollection<SalesChannelCategoryEntity>> $salesChannelCategoryRepository */
        $salesChannelCategoryRepository = new StaticSalesChannelRepository([
            $entitySearchResult, clone $entitySearchResult,
        ]);

        $categoryRepository = new StaticEntityRepository([]);

        return new BuildBreadcrumbExtension($categoryBreadcrumbBuilder, $salesChannelCategoryRepository, $categoryRepository);
    }
}
