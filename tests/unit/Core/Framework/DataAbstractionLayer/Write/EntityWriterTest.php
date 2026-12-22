<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Write;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Sync\SyncOperation;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityForeignKeyResolver;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\MappingEntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\CascadeDeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\SetNullOnDeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteResultFactory;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteCommandExtractor;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageLoaderInterface;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Write\_fixtures\CoverChildDefinition;
use Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Write\_fixtures\CoverParentDefinition;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(EntityWriter::class)]
class EntityWriterTest extends TestCase
{
    private const DELETED_PARENT = '0190a6b2c3d47e8f9a0b1c2d3e4f5a01';
    private const OTHER_PARENT = '0190a6b2c3d47e8f9a0b1c2d3e4f5a02';
    private const CHILD = '0190a6b2c3d47e8f9a0b1c2d3e4f5a03';
    private const OTHER_CHILD = '0190a6b2c3d47e8f9a0b1c2d3e4f5a04';

    /**
     * @param list<string> $coverOf parents whose cover is the cascade-deleted child
     * @param list<string> $expected commands as "<command class>:<entity>:<id>"
     */
    #[DataProvider('cascadeProvider')]
    #[TestDox('A cascade delete sets the cover to null only on parents that stay: $_dataName')]
    public function testCascadeDeleteSetsNullOnlyOnRowsThatStay(array $coverOf, array $expected): void
    {
        $executed = [];
        $gateway = $this->createMock(EntityWriteGatewayInterface::class);
        $gateway->method('getExistence')->willReturnCallback(
            static fn (EntityDefinition $definition, array $primaryKey): EntityExistence => new EntityExistence($definition->getEntityName(), $primaryKey, true, false, false, [])
        );
        $gateway->expects($this->once())->method('execute')->willReturnCallback(
            static function (array $commands) use (&$executed): void {
                $executed = $commands;
            }
        );

        $resolver = static::createStub(EntityForeignKeyResolver::class);
        $resolver->method('getAffectedDeleteRestrictions')->willReturn([]);
        $resolver->method('getAllReverseInherited')->willReturn([]);
        $resolver->method('getAffectedDeletes')->willReturnCallback(
            static fn (EntityDefinition $definition): array => $definition->getEntityName() === CoverParentDefinition::ENTITY_NAME
                ? [CoverChildDefinition::ENTITY_NAME => [self::CHILD]]
                : []
        );
        $resolver->method('getAffectedSetNulls')->willReturnCallback(
            static fn (EntityDefinition $definition): array => $definition->getEntityName() === CoverChildDefinition::ENTITY_NAME
                ? [CoverParentDefinition::ENTITY_NAME . '.cover_id' => $coverOf]
                : []
        );

        $extractor = static::createStub(WriteCommandExtractor::class);
        $extractor->method('normalize')->willReturnArgument(1);

        $registry = new StaticDefinitionInstanceRegistry(
            [CoverParentDefinition::class, CoverChildDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );

        $writer = new EntityWriter(
            $extractor,
            $resolver,
            $gateway,
            static::createStub(LanguageLoaderInterface::class),
            $registry,
            static::createStub(EntityWriteResultFactory::class),
        );

        $writer->delete(
            $registry->getByEntityName(CoverParentDefinition::ENTITY_NAME),
            [['id' => self::DELETED_PARENT]],
            WriteContext::createFromContext(Context::createDefaultContext()),
        );

        $actual = array_map(
            static fn (WriteCommand $command): string => $command::class . ':' . $command->getEntityName() . ':' . Uuid::fromBytesToHex($command->getPrimaryKey()['id']),
            $executed,
        );
        sort($actual);
        sort($expected);

        static::assertSame($expected, $actual);
    }

    public static function cascadeProvider(): \Generator
    {
        $delete = DeleteCommand::class . ':cover_parent:' . self::DELETED_PARENT;
        $cascade = CascadeDeleteCommand::class . ':cover_child:' . self::CHILD;
        $setNullOther = SetNullOnDeleteCommand::class . ':cover_parent:' . self::OTHER_PARENT;

        yield 'cover of the deleted parent' => [
            [self::DELETED_PARENT],
            [$delete, $cascade],
        ];

        yield 'cover of another parent' => [
            [self::OTHER_PARENT],
            [$delete, $cascade, $setNullOther],
        ];

        yield 'cover of both' => [
            [self::DELETED_PARENT, self::OTHER_PARENT],
            [$delete, $cascade, $setNullOther],
        ];
    }

    public function testDeleteReportsParentsOnlyForMappingRowsThatExist(): void
    {
        $registry = $this->createMappingRegistry();

        $result = $this->createMappingWriter($registry)->delete(
            $registry->getByEntityName(CoverMappingDefinition::ENTITY_NAME),
            [
                ['parentId' => self::DELETED_PARENT, 'childId' => self::CHILD],
                ['parentId' => self::OTHER_PARENT, 'childId' => self::OTHER_CHILD],
            ],
            WriteContext::createFromContext(Context::createDefaultContext()),
        );

        $this->assertOnlyExistingMappingIsReported($result);
    }

    public function testSyncReportsParentsOnlyForMappingRowsThatExist(): void
    {
        $result = $this->createMappingWriter($this->createMappingRegistry())->sync(
            [
                new SyncOperation('delete-mapping', CoverMappingDefinition::ENTITY_NAME, SyncOperation::ACTION_DELETE, [
                    ['parentId' => self::DELETED_PARENT, 'childId' => self::CHILD],
                    ['parentId' => self::OTHER_PARENT, 'childId' => self::OTHER_CHILD],
                ]),
            ],
            WriteContext::createFromContext(Context::createDefaultContext()),
        );

        $this->assertOnlyExistingMappingIsReported($result);
    }

    private function assertOnlyExistingMappingIsReported(WriteResult $result): void
    {
        static::assertSame(
            [CoverMappingDefinition::ENTITY_NAME => [['parentId' => self::DELETED_PARENT, 'childId' => self::CHILD]]],
            $this->getPrimaryKeys($result->getDeleted()),
        );
        static::assertSame(
            [CoverMappingDefinition::ENTITY_NAME => [['parentId' => self::OTHER_PARENT, 'childId' => self::OTHER_CHILD]]],
            $this->getPrimaryKeys($result->getNotFound()),
        );
        static::assertEquals(
            [CoverParentDefinition::ENTITY_NAME => [self::DELETED_PARENT], CoverChildDefinition::ENTITY_NAME => [self::CHILD]],
            $this->getPrimaryKeys($result->getWritten()),
            'The parents of the missing mapping row did not change',
        );
    }

    /**
     * @param array<string, array<EntityWriteResult>> $results
     *
     * @return array<string, array<array<string, string>|string>>
     */
    private function getPrimaryKeys(array $results): array
    {
        return array_map(
            static fn (array $entityResults): array => array_map(static fn (EntityWriteResult $result) => $result->getPrimaryKey(), $entityResults),
            $results,
        );
    }

    private function createMappingRegistry(): StaticDefinitionInstanceRegistry
    {
        return new StaticDefinitionInstanceRegistry(
            [CoverParentDefinition::class, CoverChildDefinition::class, CoverMappingDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );
    }

    private function createMappingWriter(StaticDefinitionInstanceRegistry $registry): EntityWriter
    {
        $gateway = static::createStub(EntityWriteGatewayInterface::class);
        $gateway->method('getExistence')->willReturnCallback(
            static fn (EntityDefinition $definition, array $primaryKey): EntityExistence => new EntityExistence(
                $definition->getEntityName(),
                $primaryKey,
                $primaryKey['parent_id'] === Uuid::fromHexToBytes(self::DELETED_PARENT),
                false,
                false,
                [],
            )
        );

        $extractor = static::createStub(WriteCommandExtractor::class);
        $extractor->method('normalize')->willReturnArgument(1);

        return new EntityWriter(
            $extractor,
            static::createStub(EntityForeignKeyResolver::class),
            $gateway,
            static::createStub(LanguageLoaderInterface::class),
            $registry,
            new EntityWriteResultFactory($registry, static::createStub(Connection::class)),
        );
    }
}

/**
 * @internal
 */
class CoverMappingDefinition extends MappingEntityDefinition
{
    final public const ENTITY_NAME = 'cover_mapping';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new FkField('parent_id', 'parentId', CoverParentDefinition::class))->addFlags(new PrimaryKey(), new Required()),
            (new FkField('child_id', 'childId', CoverChildDefinition::class))->addFlags(new PrimaryKey(), new Required()),
        ]);
    }
}
