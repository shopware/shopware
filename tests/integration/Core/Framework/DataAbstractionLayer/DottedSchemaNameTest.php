<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\SchemaBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\MigrationQueryGenerator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

/**
 * @internal
 */
#[Package('framework')]
class DottedSchemaNameTest extends TestCase
{
    use KernelTestBehaviour;

    public static function names(): \Generator
    {
        yield 'unquoted dotted identifiers' => [false];
        yield 'quoted dotted identifiers' => [true];
    }

    #[DataProvider('names')]
    public function testDottedNamesInMigrationSql(bool $quoted): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $manager = $connection->createSchemaManager();
        $platform = $connection->getDatabasePlatform();
        $index = 'idx.sw_dotted_child.parent_id';
        $fk = 'fk.sw_dotted_child.parent_id';

        $base = Table::editor()->setUnquotedName('sw_dotted_child')
            ->addColumn(new Column('parent_id', Types::INTEGER))->create();
        $table = $base->edit()->addIndex(Index::editor()
            ->setName($quoted ? UnqualifiedName::quoted($index) : UnqualifiedName::unquoted($index))
            ->setUnquotedColumnNames('parent_id')->create())
            ->addForeignKeyConstraint(ForeignKeyConstraint::editor()
                ->setName($quoted ? UnqualifiedName::quoted($fk) : UnqualifiedName::unquoted($fk))
                ->setUnquotedReferencingColumnNames('parent_id')
                ->setUnquotedReferencedTableName('sw_dotted_parent')
                ->setUnquotedReferencedColumnNames('id')->create())->create();

        $indexName = $table->getIndex($index)->getObjectName()->getIdentifier();
        $fkName = $table->getForeignKey($fk)->getObjectName()?->getIdentifier();
        static::assertSame($index, $indexName->getValue());
        static::assertSame($quoted, $indexName->isQuoted());
        static::assertSame($fk, $fkName?->getValue());
        static::assertSame($quoted, $fkName->isQuoted());

        $builder = static::createStub(SchemaBuilder::class);
        $builder->method('buildSchemaOfDefinition')->willReturnCallback(static fn (): Table => clone $table);
        $definition = static::createStub(EntityDefinition::class);
        $definition->method('getEntityName')->willReturn('sw_dotted_child');
        $generator = new MigrationQueryGenerator($connection, $builder);

        $connection->executeStatement('CREATE TABLE sw_dotted_parent (id INT NOT NULL PRIMARY KEY)');
        try {
            $queries = $generator->generateQueries($definition);
            static::assertStringContainsString('CONSTRAINT `' . $fk . '` FOREIGN KEY', implode("\n", $queries));
            static::assertStringNotContainsString($index, implode("\n", $queries));
            foreach ($queries as $query) {
                $connection->executeStatement($query);
            }
            static::assertSame($fk, $manager->introspectTableByUnquotedName('sw_dotted_child')->getForeignKey($fk)->getObjectName()?->getIdentifier()->getValue());
            $this->assertSchemaIsUpToDate($generator, $definition);
            $connection->executeStatement('DROP TABLE sw_dotted_child');

            $queries = $platform->getCreateTableSQL($table);
            static::assertStringContainsString('INDEX `' . $index . '`', implode("\n", $queries));
            foreach ($queries as $query) {
                $connection->executeStatement($query);
            }
            $actual = $manager->introspectTableByUnquotedName('sw_dotted_child');
            static::assertSame($index, $actual->getIndex($index)->getObjectName()->getIdentifier()->getValue());
            static::assertSame($fk, $actual->getForeignKey($fk)->getObjectName()?->getIdentifier()->getValue());

            $queries = $platform->getAlterTableSQL($manager->createComparator()->compareTables($actual, $base));
            $sql = implode("\n", $queries);
            static::assertStringContainsString('DROP FOREIGN KEY `' . $fk . '`', $sql);
            static::assertStringContainsString('DROP INDEX `' . $index . '`', $sql);
            foreach ($queries as $query) {
                $connection->executeStatement($query);
            }
            $actual = $manager->introspectTableByUnquotedName('sw_dotted_child');
            static::assertFalse($actual->hasIndex($index));
            static::assertSame([], $actual->getForeignKeys());

            $queries = $generator->generateQueries($definition);
            static::assertStringContainsString('ADD CONSTRAINT `' . $fk . '` FOREIGN KEY', implode("\n", $queries));
            foreach ($queries as $query) {
                $connection->executeStatement($query);
            }
            $this->assertSchemaIsUpToDate($generator, $definition);
        } finally {
            $connection->executeStatement('DROP TABLE IF EXISTS sw_dotted_child');
            $connection->executeStatement('DROP TABLE sw_dotted_parent');
        }
    }

    private function assertSchemaIsUpToDate(MigrationQueryGenerator $generator, EntityDefinition $definition): void
    {
        static::assertSame([], $generator->generateQueries($definition));
    }
}
