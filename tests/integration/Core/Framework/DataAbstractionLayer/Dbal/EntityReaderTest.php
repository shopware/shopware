<?php

declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\DataAbstractionLayer\Dbal;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Shopware\Core\Checkout\DocumentV2\DocumentDefinition;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Media\DataAbstractionLayer\ThumbnailReadProjection;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductCrossSelling\ProductCrossSellingDefinition;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\CriteriaFieldsResolver;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\CriteriaQueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityHydrator;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityReader;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Grouping\FieldGrouping;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Parser\SqlQueryParser;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Test\Integration\Builder\Order\OrderBuilder;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\DependencyInjection\Container;

/**
 * @internal
 */
#[Package('framework')]
class EntityReaderTest extends TestCase
{
    use IntegrationTestBehaviour;

    private EntityReader $entityReader;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entityReader = new EntityReader(
            static::getContainer()->get(Connection::class),
            static::getContainer()->get(EntityHydrator::class),
            static::getContainer()->get(EntityDefinitionQueryHelper::class),
            static::getContainer()->get(SqlQueryParser::class),
            static::getContainer()->get(CriteriaQueryBuilder::class),
            static::getContainer()->get('logger'),
            static::getContainer()->get(CriteriaFieldsResolver::class)
        );
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        static::getContainer()->get(Connection::class)->executeQuery('SET FOREIGN_KEY_CHECKS=1;');
    }

    #[DataProvider('invalidProjectionProvider')]
    public function testReadRejectsInvalidProjectionService(?ContainerInterface $projections): void
    {
        $reader = new EntityReader(
            static::getContainer()->get(Connection::class),
            static::getContainer()->get(EntityHydrator::class),
            static::getContainer()->get(EntityDefinitionQueryHelper::class),
            static::getContainer()->get(SqlQueryParser::class),
            static::getContainer()->get(CriteriaQueryBuilder::class),
            static::getContainer()->get('logger'),
            static::getContainer()->get(CriteriaFieldsResolver::class),
            $projections,
        );

        $this->expectExceptionObject(DataAbstractionLayerException::invalidProjection(ThumbnailReadProjection::class));

        $reader->read(static::getContainer()->get(MediaDefinition::class), new Criteria(), Context::createDefaultContext());
    }

    /**
     * @return iterable<string, array{ContainerInterface|null}>
     */
    public static function invalidProjectionProvider(): iterable
    {
        yield 'missing locator' => [null];
        yield 'service missing from locator' => [new Container()];

        $projections = new Container();
        $projections->set(ThumbnailReadProjection::class, new \stdClass());

        yield 'service does not implement Projection' => [$projections];
    }

    public function testReadLoadsTranslationsAssociations(): void
    {
        $productId = $this->createProduct(
            deDeTranslation: 'Deutscher Name',
            defaultTranslation: null,
        );

        $criteria = new Criteria();
        $criteria->addAssociations(['translations']);

        $products = $this->entityReader->read(
            static::getContainer()->get(ProductDefinition::class),
            $criteria,
            Context::createDefaultContext(),
        );

        static::assertInstanceOf(ProductCollection::class, $products);
        $translations = $products->get($productId)?->getTranslations();
        static::assertNotNull($translations);
        static::assertCount(2, $translations);
        $deDeTranslation = $translations->filterByLanguageId($this->getDeDeLanguageId())->first();
        static::assertSame('Deutscher Name', $deDeTranslation?->get('name'));
    }

    public function testReadLoadsTranslationsAssociationsWithCriteriaFields(): void
    {
        $productId = $this->createProduct(
            deDeTranslation: 'Deutscher Name',
            defaultTranslation: null,
        );

        $criteria = new Criteria();
        $criteria->addAssociations(['translations']);
        $criteria->addFields(['translations.name']);

        $products = $this->entityReader->read(
            static::getContainer()->get(ProductDefinition::class),
            $criteria,
            Context::createDefaultContext(),
        );

        $translations = $products->get($productId)?->get('translations');
        static::assertInstanceOf(EntityCollection::class, $translations);
        static::assertCount(2, $translations);
        $deDeTranslation = $translations
            ->filter(fn (Entity $entity): bool => $entity->get('languageId') === $this->getDeDeLanguageId())
            ->first();
        static::assertSame('Deutscher Name', $deDeTranslation?->get('name'));
    }

    public function testReadLoadsTranslatedFieldsInCorrectLanguage(): void
    {
        $productId = $this->createProduct(
            deDeTranslation: 'Deutscher Name',
            defaultTranslation: 'Default Name',
        );

        $products = $this->entityReader->read(
            static::getContainer()->get(ProductDefinition::class),
            new Criteria(),
            self::createLocalizedContext([
                $this->getDeDeLanguageId(),
                Defaults::LANGUAGE_SYSTEM,
            ]),
        );

        static::assertInstanceOf(ProductCollection::class, $products);
        $translatedFields = $products->get($productId)?->get('translated');
        static::assertSame('Deutscher Name', $translatedFields['name']);
    }

    public function testReadLoadsTranslatedFieldsInCorrectLanguageWithCriteriaFields(): void
    {
        $productId = $this->createProduct(
            deDeTranslation: 'Deutscher Name',
            defaultTranslation: 'Default name',
        );

        $criteria = new Criteria();
        // Selecting the name field is necessary to include the the translated value in the result
        $criteria->addFields(['name']);

        $products = $this->entityReader->read(
            static::getContainer()->get(ProductDefinition::class),
            $criteria,
            self::createLocalizedContext([
                $this->getDeDeLanguageId(),
                Defaults::LANGUAGE_SYSTEM,
            ]),
        );

        $translatedFields = $products->get($productId)?->get('translated');
        static::assertNotNull($translatedFields);
        static::assertCount(1, $translatedFields);
        static::assertSame('Deutscher Name', $translatedFields['name']);
    }

    public function testReadLoadsTranslatedFieldsByApplyingLanguageOverrides(): void
    {
        $productId = $this->createProduct(
            deDeTranslation: null,
            defaultTranslation: 'Fallback name',
        );

        $criteria = new Criteria();
        // Selecting the name field is necessary to include the the translated value in the result
        $criteria->addFields(['name']);

        $products = $this->entityReader->read(
            static::getContainer()->get(ProductDefinition::class),
            $criteria,
            self::createLocalizedContext([
                $this->getDeDeLanguageId(),
                Defaults::LANGUAGE_SYSTEM,
            ]),
        );

        $translatedFields = $products->get($productId)?->get('translated');
        static::assertNotNull($translatedFields);
        static::assertCount(1, $translatedFields);
        static::assertSame('Fallback name', $translatedFields['name']);
    }

    public function testReadLoadsTranslatedFieldsByApplyingInheritanceAndLanguageOverridesPreferringOwnTranslation(): void
    {
        $ids = new IdsCollection();
        $this->createProduct(
            deDeTranslation: 'Parent: Deutscher Name',
            defaultTranslation: 'Parent: Fallback name',
            productNumber: 'parent-product',
            ids: $ids,
        );
        $productId = $this->createProduct(
            deDeTranslation: 'Deutscher Name',
            defaultTranslation: 'Fallback name',
            parentProductNumber: 'parent-product',
            ids: $ids,
        );

        $criteria = new Criteria();
        // Selecting the name field is necessary to include the the translated value in the result
        $criteria->addFields(['name']);

        $context = self::createLocalizedContext([
            $this->getDeDeLanguageId(),
            Defaults::LANGUAGE_SYSTEM,
        ]);
        $context->setConsiderInheritance(true);

        $products = $this->entityReader->read(
            static::getContainer()->get(ProductDefinition::class),
            $criteria,
            $context,
        );

        $translatedFields = $products->get($productId)?->get('translated');
        static::assertNotNull($translatedFields);
        static::assertCount(1, $translatedFields);
        static::assertSame('Deutscher Name', $translatedFields['name']);
    }

    public function testReadLoadsTranslatedFieldsByApplyingInheritanceAndLanguageOverridesUsingParentTranslationAsFallback(): void
    {
        $ids = new IdsCollection();
        $this->createProduct(
            deDeTranslation: 'Parent: Deutscher Name',
            defaultTranslation: 'Parent: Fallback name',
            productNumber: 'parent-product',
            ids: $ids,
        );
        $productId = $this->createProduct(
            deDeTranslation: null,
            defaultTranslation: 'Fallback name',
            parentProductNumber: 'parent-product',
            ids: $ids,
        );

        $criteria = new Criteria();
        // Selecting the name field is necessary to include the the translated value in the result
        $criteria->addFields(['name']);

        $context = self::createLocalizedContext([
            $this->getDeDeLanguageId(),
            Defaults::LANGUAGE_SYSTEM,
        ]);
        $context->setConsiderInheritance(true);

        $products = $this->entityReader->read(
            static::getContainer()->get(ProductDefinition::class),
            $criteria,
            $context,
        );

        $translatedFields = $products->get($productId)?->get('translated');
        static::assertNotNull($translatedFields);
        static::assertCount(1, $translatedFields);
        static::assertSame('Parent: Deutscher Name', $translatedFields['name']);
    }

    #[TestWith([false], 'associations loaded without pagination')]
    #[TestWith([true], 'associations loaded with pagination')]
    public function testPartialReadOfVariantLoadsInheritedToManyAssociations(bool $restrictAssociations): void
    {
        $ids = new IdsCollection();
        $product = (new ProductBuilder($ids, 'parent'))
            ->price(100)
            ->prices('rule-a', 90, start: 1, end: 9)
            ->prices('rule-a', 80, start: 10)
            ->category('category-a')
            ->variant((new ProductBuilder($ids, 'variant'))->build())
            ->build();

        static::getContainer()->get('product.repository')->create([$product], Context::createDefaultContext());

        $context = Context::createDefaultContext();
        $context->setConsiderInheritance(true);

        $criteria = new Criteria([$ids->get('variant')]);
        $criteria->addFields(['productNumber', 'prices.quantityStart', 'categories.name']);
        if ($restrictAssociations) {
            $criteria->getAssociation('prices')->setLimit(5)->addSorting(new FieldSorting('quantityStart'));
            $criteria->getAssociation('categories')->setLimit(5)->addSorting(new FieldSorting('name'));
        }

        $variant = $this->entityReader->read(static::getContainer()->get(ProductDefinition::class), $criteria, $context)
            ->get($ids->get('variant'));

        static::assertNotNull($variant);

        $prices = $variant->get('prices');
        static::assertInstanceOf(EntityCollection::class, $prices);
        static::assertEqualsCanonicalizing([1, 10], array_values($prices->map(static fn (Entity $price) => $price->get('quantityStart'))));

        $categories = $variant->get('categories');
        static::assertInstanceOf(EntityCollection::class, $categories);
        static::assertSame([$ids->get('category-a')], array_values($categories->getIds()));
    }

    #[TestWith([false], 'associations loaded without pagination')]
    #[TestWith([true], 'associations loaded with pagination')]
    public function testPartialReadOverToOneAssociationLoadsInheritedToManyAssociationsOfVariant(bool $restrictAssociations): void
    {
        $ids = new IdsCollection();
        $product = (new ProductBuilder($ids, 'parent'))
            ->price(100)
            ->prices('rule-a', 90, start: 1, end: 9)
            ->prices('rule-a', 80, start: 10)
            ->category('category-a')
            ->variant((new ProductBuilder($ids, 'variant'))->crossSelling('cross-selling', 'stream')->build())
            ->build();

        static::getContainer()->get('product.repository')->create([$product], Context::createDefaultContext());

        $context = Context::createDefaultContext();
        $context->setConsiderInheritance(true);

        $criteria = new Criteria([$ids->get('cross-selling')]);
        $criteria->addFields(['name', 'product.prices.quantityStart', 'product.categories.name']);
        if ($restrictAssociations) {
            $criteria->getAssociation('product.prices')->setLimit(5)->addSorting(new FieldSorting('quantityStart'));
            $criteria->getAssociation('product.categories')->setLimit(5)->addSorting(new FieldSorting('name'));
        }

        $crossSelling = $this->entityReader->read(static::getContainer()->get(ProductCrossSellingDefinition::class), $criteria, $context)
            ->get($ids->get('cross-selling'));

        static::assertNotNull($crossSelling);

        $variant = $crossSelling->get('product');
        static::assertInstanceOf(Entity::class, $variant);
        static::assertSame($ids->get('variant'), $variant->getUniqueIdentifier());

        $prices = $variant->get('prices');
        static::assertInstanceOf(EntityCollection::class, $prices);
        static::assertEqualsCanonicalizing([1, 10], array_values($prices->map(static fn (Entity $price) => $price->get('quantityStart'))));

        $categories = $variant->get('categories');
        static::assertInstanceOf(EntityCollection::class, $categories);
        static::assertSame([$ids->get('category-a')], array_values($categories->getIds()));
    }

    public function testAssociationWithOrderBy(): void
    {
        $ids = new IdsCollection();
        $productBuilder = (new ProductBuilder($ids, 'test'))
            ->active(true)
            ->price(100)
            ->visibility()
            ->variant(
                (new ProductBuilder($ids, 'test-1'))
                    ->active(true)
                    ->name('foo')
                    ->visibility()
                    ->build()
            );

        /** @var EntityRepository<ProductCollection> $entityRepository */
        $entityRepository = static::getContainer()->get('product.repository');
        $entityRepository->create(
            [$productBuilder->build()],
            Context::createDefaultContext()
        );

        $criteria = new Criteria([$ids->get('test')]);

        $criteria->getAssociation('children')
            ->addSorting(new FieldSorting('purchaseUnit'))
            ->addGroupField(new FieldGrouping('displayGroup'));

        $context = Context::createDefaultContext();
        $context->setConsiderInheritance(true);

        $result = $entityRepository->search($criteria, $context);

        static::assertTrue($result->getEntities()->has($ids->get('test')));
    }

    public function testToOneAssociationKeepsReferencedVersions(): void
    {
        $ids = new IdsCollection();
        $this->createDocumentsForTwoOrderVersions($ids);

        $criteria = new Criteria([$ids->get('first-document'), $ids->get('second-document')]);
        $criteria->addAssociation('order');

        $documents = $this->entityReader->read(
            static::getContainer()->get(DocumentDefinition::class),
            $criteria,
            Context::createDefaultContext(),
        );

        $firstOrder = $documents->get($ids->get('first-document'))?->get('order');
        static::assertInstanceOf(OrderEntity::class, $firstOrder);
        static::assertSame($ids->get('first-version'), $firstOrder->getVersionId());
        static::assertSame(100.0, $firstOrder->getAmountTotal());

        $secondOrder = $documents->get($ids->get('second-document'))?->get('order');
        static::assertInstanceOf(OrderEntity::class, $secondOrder);
        static::assertSame($ids->get('second-version'), $secondOrder->getVersionId());
        static::assertSame(200.0, $secondOrder->getAmountTotal());
    }

    public function testNestedAssociationsAreLoadedForEachReferencedVersion(): void
    {
        $ids = new IdsCollection();
        $this->createDocumentsForTwoOrderVersions($ids);

        $criteria = new Criteria([$ids->get('first-document'), $ids->get('second-document')]);
        $criteria->addAssociation('order.tags');

        $documents = $this->entityReader->read(
            static::getContainer()->get(DocumentDefinition::class),
            $criteria,
            Context::createDefaultContext(),
        );

        $firstOrder = $documents->get($ids->get('first-document'))?->get('order');
        static::assertInstanceOf(OrderEntity::class, $firstOrder);
        static::assertSame($ids->get('first-version'), $firstOrder->getVersionId());
        static::assertSame(100.0, $firstOrder->getAmountTotal());
        static::assertSame([$ids->get('first-tag')], array_values($firstOrder->getTags()?->getIds() ?? []));

        $secondOrder = $documents->get($ids->get('second-document'))?->get('order');
        static::assertInstanceOf(OrderEntity::class, $secondOrder);
        static::assertSame($ids->get('second-version'), $secondOrder->getVersionId());
        static::assertSame(200.0, $secondOrder->getAmountTotal());
        static::assertSame([$ids->get('second-tag')], array_values($secondOrder->getTags()?->getIds() ?? []));
    }

    private function createDocumentsForTwoOrderVersions(IdsCollection $ids): void
    {
        $context = Context::createDefaultContext();
        $orderRepository = static::getContainer()->get('order.repository');

        $orderRepository->create([[
            ...(new OrderBuilder($ids, 'order'))->price(100)->build(),
            'tags' => [['id' => $ids->get('first-tag'), 'name' => 'first-tag']],
        ]], $context);
        $ids->set('first-version', $orderRepository->createVersion($ids->get('order'), $context));

        static::getContainer()->get('order_tag.repository')->delete([[
            'orderId' => $ids->get('order'),
            'orderVersionId' => Defaults::LIVE_VERSION,
            'tagId' => $ids->get('first-tag'),
        ]], $context);
        $orderRepository->update([[
            'id' => $ids->get('order'),
            'price' => (new OrderBuilder($ids, 'order'))->price(200)->build()['price'],
            'tags' => [['id' => $ids->get('second-tag'), 'name' => 'second-tag']],
        ]], $context);
        $ids->set('second-version', $orderRepository->createVersion($ids->get('order'), $context));

        $document = [
            'documentTypeId' => static::getContainer()->get('document_type.repository')->searchIds(new Criteria(), $context)->firstId(),
            'orderId' => $ids->get('order'),
            'config' => [],
        ];
        static::getContainer()->get('document.repository')->create([
            [
                ...$document,
                'id' => $ids->get('first-document'),
                'orderVersionId' => $ids->get('first-version'),
                'deepLinkCode' => $ids->get('first-deep-link'),
            ],
            [
                ...$document,
                'id' => $ids->get('second-document'),
                'orderVersionId' => $ids->get('second-version'),
                'deepLinkCode' => $ids->get('second-deep-link'),
            ],
        ], $context);
    }

    private function createProduct(
        ?string $deDeTranslation,
        ?string $defaultTranslation,
        string $productNumber = 'product-1',
        ?string $parentProductNumber = null,
        ?IdsCollection $ids = null
    ): string {
        $ids ??= new IdsCollection();
        $productBuilder = new ProductBuilder($ids, $productNumber);
        $productBuilder->price(100);
        if ($deDeTranslation !== null) {
            $productBuilder->translation($this->getDeDeLanguageId(), 'name', $deDeTranslation);
        }
        if ($defaultTranslation !== null) {
            $productBuilder->translation(Defaults::LANGUAGE_SYSTEM, 'name', $defaultTranslation);
        }
        if ($parentProductNumber !== null) {
            $productBuilder->parent($parentProductNumber);
        }

        static::getContainer()->get('product.repository')->create(
            [$productBuilder->build()],
            Context::createDefaultContext()
        );

        return $ids->get($productNumber);
    }

    /**
     * @param non-empty-list<string> $languageIdChain
     */
    private static function createLocalizedContext(array $languageIdChain): Context
    {
        return new Context(
            source: new SystemSource(),
            ruleIds: [],
            currencyId: Defaults::CURRENCY,
            languageIdChain: $languageIdChain,
        );
    }
}
