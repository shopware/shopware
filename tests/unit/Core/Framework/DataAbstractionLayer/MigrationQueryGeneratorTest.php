<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQL\CharsetMetadataProvider;
use Doctrine\DBAL\Platforms\MySQL\CollationMetadataProvider;
use Doctrine\DBAL\Platforms\MySQL\Comparator;
use Doctrine\DBAL\Platforms\MySQL\DefaultTableOptions;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\MySQLSchemaManager;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\SchemaBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\MigrationQueryGenerator;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MigrationQueryGenerator::class)]
class MigrationQueryGeneratorTest extends TestCase
{
    private SchemaBuilder&Stub $schemaBuilder;

    private MySQLSchemaManager&Stub $schemaManager;

    private Connection&Stub $connection;

    private MigrationQueryGenerator $generator;

    protected function setUp(): void
    {
        $platform = new MySQLPlatform();

        $this->schemaBuilder = static::createStub(SchemaBuilder::class);
        $this->schemaManager = static::createStub(MySQLSchemaManager::class);

        $charsetMetadataProvider = static::createStub(CharsetMetadataProvider::class);
        $charsetMetadataProvider->method('getDefaultCharsetCollation')
            ->willReturn('utf8mb4_unicode_ci');

        $collationMetadataProvider = static::createStub(CollationMetadataProvider::class);
        $collationMetadataProvider->method('getCollationCharset')
            ->willReturn('utf8mb4');
        $this->schemaManager->method('createComparator')->willReturn(new Comparator(
            $platform,
            $charsetMetadataProvider,
            $collationMetadataProvider,
            new DefaultTableOptions('utf8mb4', 'utf8mb4_unicode_ci'),
        ));

        $this->connection = static::createStub(Connection::class);
        $this->connection->method('createSchemaManager')->willReturn($this->schemaManager);
        $this->connection->method('getDatabasePlatform')->willReturn($platform);

        $this->generator = new MigrationQueryGenerator($this->connection, $this->schemaBuilder);
    }

    public function testGenerateQueriesForExistingTable(): void
    {
        $entityDefinition = static::createStub(EntityDefinition::class);

        $this->connection->method('fetchNumeric')->willReturn(['shopware', 1]);

        $this->schemaManager->method('introspectTableByUnquotedName')->willReturn($this->getOriginalTable());

        $this->schemaBuilder->method('buildSchemaOfDefinition')->willReturn($this->getNewTable());

        $queries = $this->generator->generateQueries($entityDefinition);

        static::assertCount(2, $queries);
        static::assertStringContainsString('ALTER TABLE test ADD priority INT NOT NULL, ADD test2_id VARCHAR(255) NOT NULL', $queries[0]);
        static::assertStringContainsString('ALTER TABLE test ADD CONSTRAINT fk_column_id FOREIGN KEY (test2_id) REFERENCES test2 (id)', $queries[1]);
    }

    public function testGenerateQueriesForNewTable(): void
    {
        $entityDefinition = static::createStub(EntityDefinition::class);

        $this->connection->method('fetchNumeric')->willReturn(['shopware', 0]);

        $this->schemaBuilder->method('buildSchemaOfDefinition')->willReturn($this->getNewTable());

        $queries = $this->generator->generateQueries($entityDefinition);

        static::assertCount(2, $queries);
        static::assertStringContainsString('CREATE TABLE test (id VARCHAR(255) NOT NULL, name VARCHAR(255) NOT NULL, priority INT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, test2_id VARCHAR(255) NOT NULL, PRIMARY KEY (`id`))', $queries[0]);
        static::assertStringContainsString('ALTER TABLE test ADD CONSTRAINT fk_column_id FOREIGN KEY (test2_id) REFERENCES test2 (id)', $queries[1]);
    }

    private function getOriginalTable(): Table
    {
        return Table::editor()
            ->setUnquotedName('test')
            ->setColumns(
                new Column('id', 'string', ['length' => 255]),
                new Column('name', 'string', ['length' => 255]),
                new Column('created_at', 'datetime'),
                new Column('updated_at', 'datetime'),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setQuotedColumnNames('id')->create())
            ->addIndex(Index::editor()->setUnquotedColumnNames('name'))
            ->create();
    }

    private function getNewTable(): Table
    {
        return Table::editor()
            ->setUnquotedName('test')
            ->setColumns(
                new Column('id', 'string', ['length' => 255]),
                new Column('name', 'string', ['length' => 255]),
                new Column('priority', 'integer'),
                new Column('created_at', 'datetime'),
                new Column('updated_at', 'datetime'),
                new Column('test2_id', 'string', ['length' => 255]),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setQuotedColumnNames('id')->create())
            ->addForeignKeyConstraint(ForeignKeyConstraint::editor()
                ->setUnquotedName('fk_column_id')
                ->setUnquotedReferencingColumnNames('test2_id')
                ->setUnquotedReferencedTableName('test2')
                ->setUnquotedReferencedColumnNames('id')
                ->create())
            ->addIndex(Index::editor()->setUnquotedColumnNames('priority'))
            ->create();
    }
}
