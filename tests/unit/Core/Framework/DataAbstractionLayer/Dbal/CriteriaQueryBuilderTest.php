<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\CriteriaQueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityReader;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\FieldResolver\CriteriaPartResolver;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\FieldResolver\OneToManyAssociationFieldResolver;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\JoinGroupBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\QueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Parser\SqlQueryParser;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\EntityScoreQueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\SearchTermInterpreter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CriteriaQueryBuilder::class)]
class CriteriaQueryBuilderTest extends TestCase
{
    public function testInvalidSortingDirectionException(): void
    {
        $queryBuilder = new QueryBuilder(static::createStub(Connection::class));

        $definition = $this->returnMockDefinition();
        $definition->compile(static::createStub(DefinitionInstanceRegistry::class));

        $criteria = new Criteria();
        $criteria->addSorting(new FieldSorting('name', 'foo'));

        $builder = new CriteriaQueryBuilder(
            static::createStub(SqlQueryParser::class),
            static::createStub(EntityDefinitionQueryHelper::class),
            static::createStub(SearchTermInterpreter::class),
            static::createStub(EntityScoreQueryBuilder::class),
            static::createStub(JoinGroupBuilder::class),
            static::createStub(CriteriaPartResolver::class)
        );

        $this->expectExceptionObject(DataAbstractionLayerException::invalidSortingDirection('foo'));

        $builder->build($queryBuilder, $definition, $criteria, Context::createDefaultContext());
    }

    public function testToManyAssociationLimitQueryKeepsSortingUnaggregated(): void
    {
        $definition = $this->returnMockDefinition();
        $criteria = new Criteria();
        $sorting = new FieldSorting('name', FieldSorting::ASCENDING);
        $criteria->addSorting($sorting);

        $helper = $this->createMock(EntityDefinitionQueryHelper::class);
        $helper->expects($this->exactly(2))
            ->method('getFieldAccessor')
            ->willReturn('`order`.`name`');

        $builder = new CriteriaQueryBuilder(
            static::createStub(SqlQueryParser::class),
            $helper,
            static::createStub(SearchTermInterpreter::class),
            static::createStub(EntityScoreQueryBuilder::class),
            static::createStub(JoinGroupBuilder::class),
            static::createStub(CriteriaPartResolver::class)
        );

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $groupedQuery = new QueryBuilder($connection);
        $groupedQuery->addState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN);

        $builder->addSortings($definition, $criteria, [$sorting], $groupedQuery, Context::createDefaultContext());

        static::assertSame(['MIN(`order`.`name`) ASC'], $groupedQuery->getOrderByParts());

        $limitQuery = new QueryBuilder($connection);
        $limitQuery->addState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN);
        $limitQuery->addState(EntityReader::TO_MANY_ASSOCIATION_LIMIT_QUERY);

        $builder->addSortings($definition, $criteria, [$sorting], $limitQuery, Context::createDefaultContext());

        static::assertSame(['`order`.`name` ASC'], $limitQuery->getOrderByParts());
    }

    public function testNaturalSortingInGroupedQueryAggregatesLength(): void
    {
        $definition = $this->returnMockDefinition();
        $criteria = new Criteria();
        $ascending = new FieldSorting('name', FieldSorting::ASCENDING, true);
        $descending = new FieldSorting('name', FieldSorting::DESCENDING, true);

        $helper = static::createStub(EntityDefinitionQueryHelper::class);
        $helper->method('getFieldAccessor')->willReturn('`order`.`name`');

        $builder = new CriteriaQueryBuilder(
            static::createStub(SqlQueryParser::class),
            $helper,
            static::createStub(SearchTermInterpreter::class),
            static::createStub(EntityScoreQueryBuilder::class),
            static::createStub(JoinGroupBuilder::class),
            static::createStub(CriteriaPartResolver::class)
        );

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $groupedQuery = new QueryBuilder($connection);
        $groupedQuery->addState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN);

        $builder->addSortings($definition, $criteria, [$ascending, $descending], $groupedQuery, Context::createDefaultContext());

        static::assertSame([
            'LENGTH(MIN(`order`.`name`)) ASC',
            'MIN(`order`.`name`) ASC',
            'LENGTH(MAX(`order`.`name`)) DESC',
            'MAX(`order`.`name`) DESC',
        ], $groupedQuery->getOrderByParts());

        $query = new QueryBuilder($connection);

        $builder->addSortings($definition, $criteria, [$ascending], $query, Context::createDefaultContext());

        static::assertSame(['LENGTH(`order`.`name`) ASC', '`order`.`name` ASC'], $query->getOrderByParts());
    }

    public function testNotEqualsAnyOnToManyAssociationBindsParametersWhenBuiltTwice(): void
    {
        $salesChannelId = '0190a0a0a0a0a0a0a0a0a0a0a0a0a0a0';
        $criteria = new Criteria();
        $criteria->addFilter(new NotFilter(NotFilter::CONNECTION_AND, [
            new EqualsAnyFilter('visibilities.salesChannelId', [$salesChannelId]),
        ]));

        [$builder, $definition, $connection] = $this->createNotFilterAssociationBuilder();

        $first = new QueryBuilder($connection);
        $first->select('1');
        $builder->build($first, $definition, $criteria, Context::createDefaultContext());
        $this->assertNamedParametersAreBound($first, $salesChannelId);

        $second = new QueryBuilder($connection);
        $second->select('1');
        $builder->build($second, $definition, $criteria, Context::createDefaultContext());
        $this->assertNamedParametersAreBound($second, $salesChannelId);
    }

    private function assertNamedParametersAreBound(QueryBuilder $query, string $salesChannelId): void
    {
        $sql = $query->getSQL();

        static::assertStringContainsString('NOT (', $sql, $sql);
        static::assertSame(1, substr_count($sql, 'EXISTS'), $sql);

        preg_match_all('/:([A-Za-z_][A-Za-z0-9_]*)/', $sql, $matches);
        static::assertNotEmpty($matches[1], $sql);

        foreach (array_unique($matches[1]) as $name) {
            static::assertArrayHasKey($name, $query->getParameters(), $sql);
        }

        static::assertContains([Uuid::fromHexToBytes($salesChannelId)], array_values($query->getParameters()));
    }

    /**
     * @return array{CriteriaQueryBuilder, NotFilterProductDefinition, Connection}
     */
    private function createNotFilterAssociationBuilder(): array
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $container = new ContainerBuilder();
        $container->set(OneToManyAssociationFieldResolver::class, new OneToManyAssociationFieldResolver());

        $product = new NotFilterProductDefinition();
        new StaticDefinitionInstanceRegistry(
            [
                $product,
                new NotFilterVisibilityDefinition(),
                new NotFilterSalesChannelDefinition(),
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
            $container,
        );

        $helper = new EntityDefinitionQueryHelper();
        $parser = new SqlQueryParser($helper, $connection);

        $builder = new CriteriaQueryBuilder(
            $parser,
            $helper,
            static::createStub(SearchTermInterpreter::class),
            static::createStub(EntityScoreQueryBuilder::class),
            new JoinGroupBuilder(),
            new CriteriaPartResolver($connection, $parser),
        );

        return [$builder, $product, $connection];
    }

    private function returnMockDefinition(): EntityDefinition
    {
        return new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'order';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([
                    (new IdField('id', 'id'))->addFlags(new Required(), new PrimaryKey()),
                    (new TranslatedField('name'))->addFlags(new ApiAware()),
                    new TranslatedField('description'),
                ]);
            }
        };
    }
}

/**
 * @internal
 */
class NotFilterProductDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'not_filter_product';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new Required(), new PrimaryKey()),
            new OneToManyAssociationField('visibilities', NotFilterVisibilityDefinition::class, 'product_id'),
        ]);
    }
}

/**
 * @internal
 */
class NotFilterVisibilityDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'not_filter_visibility';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new Required(), new PrimaryKey()),
            new FkField('product_id', 'productId', NotFilterProductDefinition::class),
            new FkField('sales_channel_id', 'salesChannelId', NotFilterSalesChannelDefinition::class),
        ]);
    }
}

/**
 * @internal
 */
class NotFilterSalesChannelDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'not_filter_sales_channel';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new Required(), new PrimaryKey()),
        ]);
    }
}
