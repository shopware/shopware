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
use Shopware\Core\Framework\Adapter\Twig\TwigEnvironment;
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
use Twig\Environment;
use Twig\Loader\ArrayLoader;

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
    public function testGetFullBreadcrumbMemoizesWithinSingleTwigRenderAndClearsBetweenRenders(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $categoryId = Uuid::randomHex();

        $categoryBreadcrumbBuilder = static::createStub(CategoryBreadcrumbBuilder::class);
        $categoryBreadcrumbBuilder->method('build')->willReturn([$categoryId => 'Home']);

        $salesChannelCategoryRepository = new StaticSalesChannelRepository([
            $this->createSalesChannelCategorySearchResult($categoryId, 'First'),
            $this->createSalesChannelCategorySearchResult($categoryId, 'Second'),
        ]);

        $extension = new BuildBreadcrumbExtension(
            $categoryBreadcrumbBuilder,
            $salesChannelCategoryRepository,
            StaticEntityRepository::of(CategoryCollection::class),
        );

        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{% set a = sw_breadcrumb_full(category, context) %}{% set b = sw_breadcrumb_full(category, context) %}{{ a[id].name }}|{{ b[id].name }}',
        ]));
        $twig->addExtension($extension);

        $params = [
            'category' => new CategoryEntity(),
            'context' => $salesChannelContext,
            'id' => $categoryId,
        ];

        static::assertSame('First|First', $twig->render('test', $params));
        static::assertSame('Second|Second', $twig->render('test', $params));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetFullBreadcrumbSeparatesDifferentContextsWithinSameTwigRender(): void
    {
        $firstContext = Generator::generateSalesChannelContext();
        $secondContext = Generator::generateSalesChannelContext(
            baseContext: new Context(
                $firstContext->getContext()->getSource(),
                [Uuid::randomHex()],
                $firstContext->getCurrencyId(),
                $firstContext->getContext()->getLanguageIdChain(),
            ),
        );
        $categoryId = Uuid::randomHex();

        $categoryBreadcrumbBuilder = static::createStub(CategoryBreadcrumbBuilder::class);
        $categoryBreadcrumbBuilder->method('build')->willReturn([$categoryId => 'Home']);

        $salesChannelCategoryRepository = new StaticSalesChannelRepository([
            $this->createSalesChannelCategorySearchResult($categoryId, 'First'),
            $this->createSalesChannelCategorySearchResult($categoryId, 'Second'),
        ]);

        $extension = new BuildBreadcrumbExtension(
            $categoryBreadcrumbBuilder,
            $salesChannelCategoryRepository,
            StaticEntityRepository::of(CategoryCollection::class),
        );

        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{% set a = sw_breadcrumb_full(category, firstContext) %}{% set b = sw_breadcrumb_full(category, secondContext) %}{{ a[id].name }}|{{ b[id].name }}',
        ]));
        $twig->addExtension($extension);

        $rendered = $twig->render('test', [
            'category' => new CategoryEntity(),
            'firstContext' => $firstContext,
            'secondContext' => $secondContext,
            'id' => $categoryId,
        ]);

        static::assertSame('First|Second', $rendered);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetFullBreadcrumbMemoizesPlainContextWithinSingleTwigRender(): void
    {
        $context = Context::createDefaultContext();
        $categoryId = Uuid::randomHex();

        $categoryBreadcrumbBuilder = static::createStub(CategoryBreadcrumbBuilder::class);
        $categoryBreadcrumbBuilder->method('build')->willReturn([$categoryId => 'Home']);

        $categoryRepository = new StaticEntityRepository([
            $this->createCategorySearchResult($categoryId, 'First'),
            $this->createCategorySearchResult($categoryId, 'Second'),
        ]);

        $extension = new BuildBreadcrumbExtension(
            $categoryBreadcrumbBuilder,
            new StaticSalesChannelRepository([]),
            $categoryRepository,
        );

        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{% set a = sw_breadcrumb_full(category, context) %}{% set b = sw_breadcrumb_full(category, context) %}{{ a[id].name }}|{{ b[id].name }}',
        ]));
        $twig->addExtension($extension);

        $params = [
            'category' => new CategoryEntity(),
            'context' => $context,
            'id' => $categoryId,
        ];

        static::assertSame('First|First', $twig->render('test', $params));
        static::assertSame('Second|Second', $twig->render('test', $params));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetFullBreadcrumbByIdMemoizesCategoryAndBreadcrumbWithinSingleTwigRender(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $categoryId = Uuid::randomHex();

        $categoryBreadcrumbBuilder = static::createStub(CategoryBreadcrumbBuilder::class);
        $categoryBreadcrumbBuilder->method('build')->willReturn([$categoryId => 'Home']);

        $salesChannelCategoryRepository = new StaticSalesChannelRepository([
            $this->createSalesChannelCategorySearchResult($categoryId, 'First'),
            $this->createSalesChannelCategorySearchResult($categoryId, 'First'),
            $this->createSalesChannelCategorySearchResult($categoryId, 'Second'),
            $this->createSalesChannelCategorySearchResult($categoryId, 'Second'),
        ]);

        $extension = new BuildBreadcrumbExtension(
            $categoryBreadcrumbBuilder,
            $salesChannelCategoryRepository,
            StaticEntityRepository::of(CategoryCollection::class),
        );

        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{% set a = sw_breadcrumb_full_by_id(id, context) %}{% set b = sw_breadcrumb_full_by_id(id, context) %}{{ a[id].name }}|{{ b[id].name }}',
        ]));
        $twig->addExtension($extension);

        $params = [
            'id' => $categoryId,
            'context' => $salesChannelContext,
        ];

        static::assertSame('First|First', $twig->render('test', $params));
        static::assertSame('Second|Second', $twig->render('test', $params));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetFullBreadcrumbByIdMemoizesMissingCategoryWithinSingleTwigRender(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $categoryId = Uuid::randomHex();

        $categoryBreadcrumbBuilder = static::createStub(CategoryBreadcrumbBuilder::class);
        $categoryBreadcrumbBuilder->method('build')->willReturn([$categoryId => 'Home']);

        $emptyResult = new EntitySearchResult(
            CategoryDefinition::ENTITY_NAME,
            0,
            new EntityCollection(),
            null,
            new Criteria(),
            Context::createDefaultContext(),
        );

        $salesChannelCategoryRepository = new StaticSalesChannelRepository([
            $emptyResult,
            $this->createSalesChannelCategorySearchResult($categoryId, 'Found'),
            $this->createSalesChannelCategorySearchResult($categoryId, 'Found'),
        ]);

        $extension = new BuildBreadcrumbExtension(
            $categoryBreadcrumbBuilder,
            $salesChannelCategoryRepository,
            StaticEntityRepository::of(CategoryCollection::class),
        );

        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{{ sw_breadcrumb_full_by_id(id, context)|length }}|{{ sw_breadcrumb_full_by_id(id, context)|length }}',
        ]));
        $twig->addExtension($extension);

        $params = [
            'id' => $categoryId,
            'context' => $salesChannelContext,
        ];

        static::assertSame('0|0', $twig->render('test', $params));
        static::assertSame('1|1', $twig->render('test', $params));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetFullBreadcrumbDoesNotCacheOutsideTwigEnvironment(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $categoryId = Uuid::randomHex();

        $categoryBreadcrumbBuilder = static::createStub(CategoryBreadcrumbBuilder::class);
        $categoryBreadcrumbBuilder->method('build')->willReturn([$categoryId => 'Home']);

        $salesChannelCategoryRepository = new StaticSalesChannelRepository([
            $this->createSalesChannelCategorySearchResult($categoryId, 'DirectFirst'),
            $this->createSalesChannelCategorySearchResult($categoryId, 'DirectSecond'),
            $this->createSalesChannelCategorySearchResult($categoryId, 'PlainFirst'),
            $this->createSalesChannelCategorySearchResult($categoryId, 'PlainSecond'),
        ]);

        $extension = new BuildBreadcrumbExtension(
            $categoryBreadcrumbBuilder,
            $salesChannelCategoryRepository,
            StaticEntityRepository::of(CategoryCollection::class),
        );

        $first = $extension->getFullBreadcrumb([], new CategoryEntity(), $salesChannelContext);
        $second = $extension->getFullBreadcrumb([], new CategoryEntity(), $salesChannelContext);

        static::assertSame('DirectFirst', $first[$categoryId]->getName());
        static::assertSame('DirectSecond', $second[$categoryId]->getName());

        $plainTwig = new Environment(new ArrayLoader([
            'test' => '{% set a = sw_breadcrumb_full(category, context) %}{% set b = sw_breadcrumb_full(category, context) %}{{ a[id].name }}|{{ b[id].name }}',
        ]));
        $plainTwig->addExtension($extension);

        static::assertSame('PlainFirst|PlainSecond', $plainTwig->render('test', [
            'category' => new CategoryEntity(),
            'context' => $salesChannelContext,
            'id' => $categoryId,
        ]));
    }

    /**
     * @return EntitySearchResult<EntityCollection<SalesChannelCategoryEntity>>
     */
    private function createSalesChannelCategorySearchResult(string $categoryId, string $name): EntitySearchResult
    {
        $category = new SalesChannelCategoryEntity();
        $category->setUniqueIdentifier($categoryId);
        $category->setName($name);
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

    /**
     * @return EntitySearchResult<CategoryCollection>
     */
    private function createCategorySearchResult(string $categoryId, string $name): EntitySearchResult
    {
        $category = new CategoryEntity();
        $category->setUniqueIdentifier($categoryId);
        $category->setName($name);
        $category->internalSetEntityData(CategoryDefinition::ENTITY_NAME, new FieldVisibility([]));

        return new EntitySearchResult(
            CategoryDefinition::ENTITY_NAME,
            1,
            new CategoryCollection([$category]),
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
