<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Dbal\Common;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryTranslation\CategoryTranslationDefinition;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IteratorFactory;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityTranslationDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AutoIncrementField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(IteratorFactory::class)]
class IteratorFactoryTest extends TestCase
{
    /**
     * @param positive-int $configuredSize
     */
    #[DataProvider('batchSizeCases')]
    public function testUsesConfiguredBatchSizeUnlessLimitIsExplicit(int $configuredSize, ?int $limit, int $expected, bool $autoIncrement): void
    {
        $definition = new class extends EntityDefinition {
            public bool $autoIncrement = false;

            public function getEntityName(): string
            {
                return 'test_entity';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection($this->autoIncrement ? [new AutoIncrementField()] : []);
            }
        };
        $definition->autoIncrement = $autoIncrement;
        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $definition->compile($registry);
        $factory = new IteratorFactory(static::createStub(Connection::class), $registry, $configuredSize);

        $iterator = $limit === null ? $factory->createIterator($definition) : $factory->createIterator($definition, limit: $limit);

        static::assertSame($expected, $iterator->getQuery()->getMaxResults());
    }

    public static function batchSizeCases(): \Generator
    {
        yield 'default keyset batch' => [500, null, 500, true];
        yield 'default offset batch' => [500, null, 500, false];
        yield 'custom configured batch' => [250, null, 250, true];
        yield 'previous size can be configured' => [50, null, 50, false];
        yield 'explicit previous limit is preserved' => [500, 50, 50, true];
        yield 'storefront search limit stays separate' => [500, 100, 100, true];
        yield 'admin search limit stays separate' => [50, 1000, 1000, false];
        yield 'explicit zero limit is preserved' => [500, 0, 0, false];
    }

    public function testDefaultBatchSizeAlsoAppliesWithNamedVersionArgument(): void
    {
        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $definition = new CategoryDefinition();
        $definition->compile($registry);
        $factory = new IteratorFactory(static::createStub(Connection::class), $registry);

        $iterator = $factory->createIterator($definition, versionId: Defaults::LIVE_VERSION);

        static::assertSame(500, $iterator->getQuery()->getMaxResults());
        static::assertSame(Uuid::fromHexToBytes(Defaults::LIVE_VERSION), $iterator->getQuery()->getParameters()['versionId']);
    }

    public function testCreateIteratorAddsVersionFilterWhenVersionAwareAndProvided(): void
    {
        $connection = static::createStub(Connection::class);
        $registry = static::createStub(DefinitionInstanceRegistry::class);

        $definition = new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'order';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([]);
            }

            public function isVersionAware(): bool
            {
                return true;
            }
        };

        $definition->compile($registry);

        $factory = new IteratorFactory($connection, $registry);

        $iterator = $factory->createIterator($definition, null, 50, Defaults::LIVE_VERSION);

        $params = $iterator->getQuery()->getParameters();
        static::assertArrayHasKey('versionId', $params);
        static::assertSame(50, $iterator->getQuery()->getMaxResults());
    }

    public function testIteratesTranslationsByTheIdOfTheirEntity(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [CategoryDefinition::class, CategoryTranslationDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );

        $connection = static::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());

        $iterator = (new IteratorFactory($connection, $registry))->createIterator($registry->get(CategoryTranslationDefinition::class), null, 50, Defaults::LIVE_VERSION);
        $sql = $iterator->getQuery()->getSQL();

        static::assertSame(
            ['`category_translation`.`category_id`', 'LOWER(HEX(`category_translation`.`category_id`))'],
            $iterator->getQuery()->getSelectParts()
        );
        static::assertStringStartsWith('SELECT DISTINCT', $sql, 'a translation of several languages is iterated once');
        static::assertStringContainsString('WHERE `category_translation`.`category_version_id` = :versionId', $sql, 'the version of the entity the translation belongs to is filtered');
        static::assertStringContainsString('ORDER BY `category_translation`.`category_id`', $sql, 'the offset pagination needs a stable order');
    }

    public function testFailsForTranslationsOfEntitiesWithoutTranslations(): void
    {
        $registry = static::createStub(DefinitionInstanceRegistry::class);

        $parent = new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'broken';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([(new IdField('id', 'id'))->addFlags(new PrimaryKey())]);
            }
        };

        $translation = new class extends EntityTranslationDefinition {
            public EntityDefinition $parent;

            public function getEntityName(): string
            {
                return 'broken_translation';
            }

            public function getParentDefinition(): EntityDefinition
            {
                return $this->parent;
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([]);
            }
        };
        $translation->parent = $parent;
        $parent->compile($registry);
        $translation->compile($registry);

        $this->expectExceptionObject(DataAbstractionLayerException::missingParentForeignKey('broken'));

        (new IteratorFactory(static::createStub(Connection::class), $registry))->createIterator($translation);
    }
}
