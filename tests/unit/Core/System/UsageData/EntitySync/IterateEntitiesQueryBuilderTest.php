<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\UsageData\EntitySync;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Query\Expression\CompositeExpression;
use Doctrine\DBAL\Query\Expression\ExpressionBuilder;
use Doctrine\DBAL\Query\QueryBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\MappingEntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\UsageData\EntitySync\IterateEntitiesQueryBuilder;
use Shopware\Core\System\UsageData\EntitySync\Operation;
use Shopware\Core\System\UsageData\Services\EntityDefinitionService;
use Shopware\Core\System\UsageData\Services\UsageDataAllowListService;
use Shopware\Core\System\UsageData\UsageDataException;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('data-services')]
#[CoversClass(IterateEntitiesQueryBuilder::class)]
class IterateEntitiesQueryBuilderTest extends TestCase
{
    private IterateEntitiesQueryBuilder $iteratorFactory;

    protected function setUp(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())
            ->method('createQueryBuilder');
        $connection->method('createExpressionBuilder')
            ->willReturn(new ExpressionBuilder($connection));
        $connection->method('getDatabasePlatform')
            ->willReturn(new MySQLPlatform());

        $entityDefinitions = [
            new IterableTestEntityDefinition(),
            new VersionAwareTestDefinition(),
            new TestMappingEntityDefinition(),
            new TestOrderDefinition(),
            new TestOrderTransactionDefinition(),
            new TestOrderTransactionCaptureDefinition(),
            new TestUncollectedOrderChildDefinition(),
            new TestEntityBehindAnUncollectedOrderChildDefinition(),
        ];

        new StaticDefinitionInstanceRegistry(
            $entityDefinitions,
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );

        $this->iteratorFactory = new IterateEntitiesQueryBuilder(
            new EntityDefinitionService(
                $entityDefinitions,
                new UsageDataAllowListService(),
            ),
            $connection,
            12,
        );
    }

    public function testThrowsEntityDoesNotHaveCreatedAndUpdatedAtFields(): void
    {
        $this->expectExceptionObject(UsageDataException::entityNotAllowed('test_mapping_entity'));
        $this->iteratorFactory->create(TestMappingEntityDefinition::ENTITY_NAME, Operation::CREATE, new \DateTimeImmutable(), null);
    }

    public function testCreateThrowsExceptionIfEntityDoesNotExist(): void
    {
        $this->expectExceptionObject(UsageDataException::entityNotAllowed('no_entity'));
        $this->iteratorFactory->create('no_entity', Operation::CREATE, new \DateTimeImmutable(), null);
    }

    public function testCreateReturnsQueryForFetchingAllEntities(): void
    {
        $queryBuilder = $this->iteratorFactory->create(IterableTestEntityDefinition::ENTITY_NAME, Operation::CREATE, new \DateTimeImmutable(), null);

        static::assertStringContainsString(
            'FROM ' . EntityDefinitionQueryHelper::escape(IterableTestEntityDefinition::ENTITY_NAME),
            $queryBuilder->getSQL()
        );
        static::assertSame(12, $queryBuilder->getMaxResults());
    }

    public function testCreateAddsLastRunConditionIfGiven(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('createQueryBuilder')
            ->willReturn(new QueryBuilder($connection));

        $expressionBuilder = new ExpressionBuilder($connection);
        $connection->method('createExpressionBuilder')->willReturn($expressionBuilder);

        $queryBuilderMock = static::createStub(QueryBuilder::class);
        $connection->method('createQueryBuilder')->willReturn($queryBuilderMock);

        $lastRun = new \DateTimeImmutable('2023-08-11');
        $queryBuilder = $this->iteratorFactory->create(IterableTestEntityDefinition::ENTITY_NAME, Operation::CREATE, new \DateTimeImmutable(), $lastRun);

        static::assertStringContainsString(
            'FROM ' . EntityDefinitionQueryHelper::escape(IterableTestEntityDefinition::ENTITY_NAME),
            $queryBuilder->getSQL()
        );
        static::assertSame(12, $queryBuilder->getMaxResults());
        static::assertStringContainsString(
            '(created_at > :lastRun) AND (created_at <= :currentRun) AND ((updated_at IS NULL) OR (updated_at <= :currentRun))',
            $queryBuilder->getSQL()
        );
        static::assertSame('2023-08-11 00:00:00.000', $queryBuilder->getParameter('lastRun'));
    }

    public function testCreateThrowsForUpdatesIfLastRunIsNotSet(): void
    {
        static::expectException(UsageDataException::class);
        $this->iteratorFactory->create(IterableTestEntityDefinition::ENTITY_NAME, Operation::UPDATE, new \DateTimeImmutable(), null);
    }

    public function testCreateFetchesAllEntitiesUpdatedButNotCreatedSinceLastRun(): void
    {
        $lastRun = new \DateTimeImmutable('2023-08-11');
        $queryBuilder = $this->iteratorFactory->create(IterableTestEntityDefinition::ENTITY_NAME, Operation::UPDATE, new \DateTimeImmutable(), $lastRun);

        static::assertStringContainsString(
            'FROM ' . EntityDefinitionQueryHelper::escape(IterableTestEntityDefinition::ENTITY_NAME),
            $queryBuilder->getSQL()
        );
        static::assertSame(12, $queryBuilder->getMaxResults());

        static::assertStringContainsString(
            '(created_at <= :lastRun) AND (updated_at > :lastRun) AND (updated_at <= :currentRun)',
            $queryBuilder->getSQL()
        );
        static::assertSame('2023-08-11 00:00:00.000', $queryBuilder->getParameter('lastRun'));
    }

    public function testCreateThrowsExceptionForDeletionsIfLastRunIsNotSet(): void
    {
        static::expectException(UsageDataException::class);
        $this->iteratorFactory->create(IterableTestEntityDefinition::ENTITY_NAME, Operation::DELETE, new \DateTimeImmutable(), null);
    }

    public function testCreateReturnsIteratorForDeletions(): void
    {
        $lastRun = new \DateTimeImmutable('2023-08-11');
        $queryBuilder = $this->iteratorFactory->create(
            IterableTestEntityDefinition::ENTITY_NAME,
            Operation::DELETE,
            new \DateTimeImmutable(),
            $lastRun,
        );

        static::assertStringContainsString(
            'FROM ' . EntityDefinitionQueryHelper::escape('usage_data_entity_deletion'),
            $queryBuilder->getSQL()
        );
        static::assertSame(12, $queryBuilder->getMaxResults());
        static::assertStringContainsString(
            '(`entity_name` = :entityName) AND (`deleted_at` <= :currentRunDate)',
            $queryBuilder->getSQL(),
        );
        static::assertSame(IterableTestEntityDefinition::ENTITY_NAME, $queryBuilder->getParameter('entityName'));
    }

    /**
     * It filters non-live version entities. And it will exclude the version fields and non storage aware
     * fields from the select clause.
     */
    public function testFiltersNonLiveVersionEntities(): void
    {
        $queryBuilder = $this->iteratorFactory->create(
            VersionAwareTestDefinition::ENTITY_NAME,
            Operation::CREATE,
            new \DateTimeImmutable(),
            null,
        );

        static::assertStringContainsString(
            \sprintf(
                'LOWER(HEX(%s.%s)) as %s',
                EntityDefinitionQueryHelper::escape('category'),
                EntityDefinitionQueryHelper::escape('id'),
                EntityDefinitionQueryHelper::escape('id')
            ),
            $queryBuilder->getSQL()
        );

        static::assertStringContainsString(
            (string) CompositeExpression::and(
                EntityDefinitionQueryHelper::escape('version_id') . ' = :versionId',
                EntityDefinitionQueryHelper::escape('version_aware_test_version_id') . ' = :versionId',
            ),
            $queryBuilder->getSQL()
        );

        static::assertSame(Uuid::fromHexToBytes(Defaults::LIVE_VERSION), $queryBuilder->getParameter('versionId'));
    }

    public function testLeavesOutTestOrders(): void
    {
        $queryBuilder = $this->iteratorFactory->create(TestOrderDefinition::ENTITY_NAME, Operation::CREATE, new \DateTimeImmutable(), null);

        static::assertStringContainsString('(`order`.`is_test` = 0)', $queryBuilder->getSQL());
    }

    public function testLeavesOutRowsThatBelongToATestOrderThroughTheirParents(): void
    {
        $queryBuilder = $this->iteratorFactory->create(TestOrderTransactionCaptureDefinition::ENTITY_NAME, Operation::CREATE, new \DateTimeImmutable(), null);

        static::assertStringContainsString(
            '(NOT EXISTS (SELECT 1 FROM `order_transaction` test_order_path_0'
            . ' INNER JOIN `order` test_order_path_1 ON test_order_path_1.`id` = test_order_path_0.`order_id` AND test_order_path_1.`version_id` = :testOrderVersionId'
            . ' WHERE (test_order_path_0.`id` = `order_transaction_capture`.`order_transaction_id` AND test_order_path_0.`version_id` = :testOrderVersionId)'
            . ' AND (test_order_path_1.`is_test` = 1)))',
            $queryBuilder->getSQL()
        );
        static::assertSame(Uuid::fromHexToBytes(Defaults::LIVE_VERSION), $queryBuilder->getParameter('testOrderVersionId'));
    }

    /**
     * MariaDB checks the conditions in the order they are written, and the lookup of the order is the most expensive one.
     */
    #[DataProvider('operationSinceTheLastRunProvider')]
    public function testLooksUpTheOrderAfterTheConditionsOfTheOperation(Operation $operation): void
    {
        $sql = $this->iteratorFactory
            ->create(TestOrderTransactionCaptureDefinition::ENTITY_NAME, $operation, new \DateTimeImmutable(), new \DateTimeImmutable('2023-08-11'))
            ->getSQL();

        static::assertGreaterThan(strrpos($sql, ':currentRun'), strpos($sql, 'NOT EXISTS'));
    }

    /**
     * @return iterable<string, array{Operation}>
     */
    public static function operationSinceTheLastRunProvider(): iterable
    {
        yield 'rows created since the last run' => [Operation::CREATE];
        yield 'rows updated since the last run' => [Operation::UPDATE];
    }

    public function testKeepsEveryRowOfAnEntityThatDoesNotBelongToAnOrder(): void
    {
        $queryBuilder = $this->iteratorFactory->create(VersionAwareTestDefinition::ENTITY_NAME, Operation::CREATE, new \DateTimeImmutable(), null);

        static::assertStringNotContainsString('is_test', $queryBuilder->getSQL());
    }

    /**
     * No collected core entity reaches its order only through an entity that is not collected,
     * so this pins the documented limit of the path search rather than a case that occurs today.
     */
    public function testLooksForTheOrderOnlyThroughCollectedEntities(): void
    {
        $queryBuilder = $this->iteratorFactory->create(TestEntityBehindAnUncollectedOrderChildDefinition::ENTITY_NAME, Operation::CREATE, new \DateTimeImmutable(), null);

        static::assertStringNotContainsString('is_test', $queryBuilder->getSQL());
    }
}

/**
 * @internal
 */
class IterableTestEntityDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'product';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
        ]);
    }
}

/**
 * @internal
 */
class VersionAwareTestDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'category';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new VersionField())->addFlags(new PrimaryKey(), new Required()),
            (new ReferenceVersionField(self::class, 'version_aware_test_version_id'))->addFlags(new PrimaryKey(), new Required()),
            (new OneToManyAssociationField('association_field', self::class, 'id'))->addFlags(new PrimaryKey(), new Required()),
        ]);
    }
}

/**
 * @internal
 */
class TestMappingEntityDefinition extends MappingEntityDefinition
{
    public const ENTITY_NAME = 'test_mapping_entity';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection();
    }
}

/**
 * @internal
 */
class TestOrderDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'order';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new VersionField())->addFlags(new PrimaryKey(), new Required()),
            new BoolField('is_test', 'isTest'),
        ]);
    }
}

/**
 * @internal
 */
class TestOrderTransactionDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'order_transaction';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new VersionField())->addFlags(new PrimaryKey(), new Required()),
            new FkField('order_id', 'orderId', TestOrderDefinition::class),
            new ReferenceVersionField(TestOrderDefinition::class),
        ]);
    }
}

/**
 * @internal
 */
class TestOrderTransactionCaptureDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'order_transaction_capture';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new VersionField())->addFlags(new PrimaryKey(), new Required()),
            new FkField('order_transaction_id', 'orderTransactionId', TestOrderTransactionDefinition::class),
            new ReferenceVersionField(TestOrderTransactionDefinition::class),
        ]);
    }
}

/**
 * Belongs to an order, but is not on the usage data allow list.
 *
 * @internal
 */
class TestUncollectedOrderChildDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'test_uncollected_order_child';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            new FkField('order_id', 'orderId', TestOrderDefinition::class),
        ]);
    }
}

/**
 * Collected, and reaches an order only through an entity that is not collected.
 *
 * @internal
 */
class TestEntityBehindAnUncollectedOrderChildDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'media';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            new FkField('uncollected_order_child_id', 'uncollectedOrderChildId', TestUncollectedOrderChildDefinition::class),
        ]);
    }
}
