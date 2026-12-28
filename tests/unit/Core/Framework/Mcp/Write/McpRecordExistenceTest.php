<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Write;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpRecordExistence::class)]
class McpRecordExistenceTest extends TestCase
{
    private const ID_A = '0190a5f0e5a07b6a8f3e1d2c3b4a5968';
    private const ID_B = '0190a5f0e5a07b6a8f3e1d2c3b4a5969';
    private const DRAFT = '0190a5f0e5a07b6a8f3e1d2c3b4a5980';
    private const CONTEXT_VERSION = '0190a5f0e5a07b6a8f3e1d2c3b4a5990';

    public function testAnEntityIsIdentifiedByItsIdOrItsKeyFields(): void
    {
        $existence = $this->existence();

        static::assertTrue($existence->identifies($this->product()));
        static::assertSame(['id'], $existence->identityFields($this->product()));

        static::assertTrue($existence->identifies($this->translation()));
        static::assertSame(['productId', 'languageId'], $existence->identityFields($this->translation()));

        static::assertFalse($existence->identifies($this->stringKeyed()));
    }

    /**
     * @param array{array<string, string>, array<string, string>}|null $expected identity and version, null for no key
     */
    #[DataProvider('productKeyProvider')]
    public function testTheKeyOfAVersionedRecord(mixed $record, ?array $expected): void
    {
        $key = $this->existence()->keys($this->product(), [$record], self::CONTEXT_VERSION)[0];

        static::assertSame($expected, $key === null ? null : [$key->identity, $key->version]);
    }

    /**
     * @return iterable<string, array{mixed, array{array<string, string>, array<string, string>}|null}>
     */
    public static function productKeyProvider(): iterable
    {
        yield 'the version of the context without one in the record' => [['id' => self::ID_A], [['id' => self::ID_A], ['versionId' => self::CONTEXT_VERSION]]];
        yield 'the version of the record' => [['id' => self::ID_A, 'versionId' => self::DRAFT], [['id' => self::ID_A], ['versionId' => self::DRAFT]]];
        yield 'an upper case version, which the DAL writes as given' => [['id' => self::ID_A, 'versionId' => strtoupper(self::DRAFT)], [['id' => self::ID_A], ['versionId' => self::DRAFT]]];
        yield 'an invalid version falls back to the version of the context' => [['id' => self::ID_A, 'versionId' => 'draft'], [['id' => self::ID_A], ['versionId' => self::CONTEXT_VERSION]]];
        yield 'no id' => [['name' => 'a'], null];
        yield 'an id that is no uuid' => [['id' => 'a'], null];
        yield 'an upper case id, which the DAL rejects' => [['id' => strtoupper(self::ID_A)], null];
        yield 'an id that is no string' => [['id' => 12], null];
        yield 'an id inside extensions, which the DAL does not read as the key' => [['extensions' => ['id' => self::ID_A]], null];
        yield 'no record' => ['a', null];
    }

    /**
     * @param array<array-key, mixed> $record
     * @param array{array<string, string>, array<string, string>}|null $expected identity and version, null for no key
     */
    #[DataProvider('translationKeyProvider')]
    public function testTheKeyOfARecordWithoutAnId(array $record, ?array $expected): void
    {
        $key = $this->existence()->keys($this->translation(), [$record], self::CONTEXT_VERSION)[0];

        static::assertSame($expected, $key === null ? null : [$key->identity, $key->version]);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, array{array<string, string>, array<string, string>}|null}>
     */
    public static function translationKeyProvider(): iterable
    {
        yield 'the live version without a reference version, as the DAL writes it' => [
            ['productId' => self::ID_A, 'languageId' => self::ID_B],
            [['productId' => self::ID_A, 'languageId' => self::ID_B], ['productVersionId' => Defaults::LIVE_VERSION]],
        ];
        yield 'the reference version of the record' => [
            ['productId' => self::ID_A, 'languageId' => self::ID_B, 'productVersionId' => self::DRAFT],
            [['productId' => self::ID_A, 'languageId' => self::ID_B], ['productVersionId' => self::DRAFT]],
        ];
        yield 'an upper case reference version, which the DAL writes as given' => [
            ['productId' => self::ID_A, 'languageId' => self::ID_B, 'productVersionId' => strtoupper(self::DRAFT)],
            [['productId' => self::ID_A, 'languageId' => self::ID_B], ['productVersionId' => self::DRAFT]],
        ];
        yield 'a missing key field' => [['productId' => self::ID_A], null];
        yield 'an id is no key field' => [['id' => self::ID_A, 'languageId' => self::ID_B], null];
    }

    public function testARecordOfAnEntityWithAKeyThatIsNoIdHasNoKey(): void
    {
        $keys = $this->existence()->keys($this->stringKeyed(), [['key' => 'a']], self::CONTEXT_VERSION);

        static::assertSame([null], $keys);
    }

    public function testTheKeysAreLookedUpThroughTheDalWithOneSearchPerVersion(): void
    {
        /** @var list<array{Criteria, string, string}> $searches */
        $searches = [];
        $search = static function (Criteria $criteria, Context $context) use (&$searches): array {
            $searches[] = [$criteria, $context->getVersionId(), $context->getScope()];

            return $context->getVersionId() === self::DRAFT ? [self::ID_B] : [self::ID_A];
        };
        $repository = StaticEntityRepository::of(EntityCollection::class, [$search, $search]);

        $existence = $this->existence($repository);
        $definition = $this->product();
        $keys = array_filter($existence->keys($definition, [
            'a' => ['id' => self::ID_A],
            'b' => ['id' => self::ID_B, 'versionId' => self::DRAFT],
            'c' => ['id' => self::ID_B],
            'd' => ['id' => self::ID_A, 'versionId' => self::DRAFT],
        ], Defaults::LIVE_VERSION));

        static::assertSame(
            ['a' => true, 'b' => true, 'c' => false, 'd' => false],
            $existence->exist($definition, $keys, Context::createDefaultContext(new AdminApiSource(null))),
        );

        static::assertCount(2, $searches);
        [$liveCriteria, $liveVersion, $liveScope] = $searches[0];
        static::assertSame(Defaults::LIVE_VERSION, $liveVersion);
        static::assertSame(Context::SYSTEM_SCOPE, $liveScope, 'a caller without read privileges must still get its keys looked up');
        static::assertEquals(
            [new EqualsFilter('versionId', Defaults::LIVE_VERSION), new EqualsAnyFilter('id', [self::ID_A, self::ID_B])],
            $liveCriteria->getFilters(),
        );

        [$draftCriteria, $draftVersion] = $searches[1];
        static::assertSame(self::DRAFT, $draftVersion);
        static::assertEquals(
            [new EqualsFilter('versionId', self::DRAFT), new EqualsAnyFilter('id', [self::ID_B, self::ID_A])],
            $draftCriteria->getFilters(),
            'in a draft version the DAL also finds records that exist only live, the version filter keeps them out',
        );
    }

    public function testAKeyOfSeveralFieldsIsMatchedOnEveryField(): void
    {
        $repository = StaticEntityRepository::of(EntityCollection::class, [
            static fn (Criteria $criteria, Context $context): IdSearchResult => self::compositeResult(
                [['productId' => self::ID_B, 'languageId' => self::ID_B]],
                $criteria,
                $context,
            ),
        ]);

        $existence = $this->existence($repository);
        $definition = $this->translation();
        $keys = array_filter($existence->keys($definition, [
            ['productId' => self::ID_A, 'languageId' => self::ID_B],
            ['productId' => self::ID_B, 'languageId' => self::ID_B],
            ['productId' => self::ID_A, 'languageId' => self::ID_B],
        ], self::CONTEXT_VERSION));

        static::assertSame([false, true, false], $existence->exist($definition, $keys, Context::createDefaultContext()));

        static::assertCount(1, $repository->searchedCriteria);
        static::assertEquals(
            [
                new EqualsFilter('productVersionId', Defaults::LIVE_VERSION),
                new OrFilter([
                    new AndFilter([new EqualsFilter('productId', self::ID_A), new EqualsFilter('languageId', self::ID_B)]),
                    new AndFilter([new EqualsFilter('productId', self::ID_B), new EqualsFilter('languageId', self::ID_B)]),
                ]),
            ],
            $repository->searchedCriteria[0]->getFilters(),
        );
    }

    public function testALiveLinkOfAVersionedMappingEntityIsLookedUpThroughTheDal(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchFirstColumn');

        $repository = StaticEntityRepository::of(EntityCollection::class, [
            static fn (Criteria $criteria, Context $context): IdSearchResult => self::compositeResult(
                $context->getVersionId() === Defaults::LIVE_VERSION ? [['productId' => self::ID_A, 'categoryId' => self::ID_B]] : [],
                $criteria,
                $context,
            ),
        ]);

        $existence = $this->existence($repository, $connection);
        $definition = $this->productCategory();
        $keys = array_filter($existence->keys($definition, [
            ['productId' => self::ID_A, 'categoryId' => self::ID_B],
            ['productId' => self::ID_B, 'categoryId' => self::ID_A],
        ], self::CONTEXT_VERSION));

        static::assertSame([true, false], $existence->exist($definition, $keys, Context::createDefaultContext()));
        static::assertEquals(
            [new EqualsFilter('productVersionId', Defaults::LIVE_VERSION), new EqualsFilter('categoryVersionId', Defaults::LIVE_VERSION)],
            \array_slice($repository->searchedCriteria[0]->getFilters(), 0, 2),
        );
    }

    public function testADraftLinkOfAVersionedMappingEntityIsReadFromTheTable(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchFirstColumn')
            ->with(
                'SELECT CONCAT_WS(\'|\', LOWER(HEX(`product_id`)), LOWER(HEX(`category_id`))) FROM `product_category` WHERE `product_version_id` = :v0 AND `category_version_id` = :v1 AND ((`product_id` = :k0_0 AND `category_id` = :k0_1) OR (`product_id` = :k1_0 AND `category_id` = :k1_1))',
                [
                    'v0' => hex2bin(self::DRAFT),
                    'v1' => hex2bin(Defaults::LIVE_VERSION),
                    'k0_0' => hex2bin(self::ID_A),
                    'k0_1' => hex2bin(self::ID_B),
                    'k1_0' => hex2bin(self::ID_B),
                    'k1_1' => hex2bin(self::ID_A),
                ],
                [],
            )
            ->willReturn([self::ID_A . '|' . self::ID_B]);

        // The DAL cannot search a version-aware mapping entity in a draft version, see issue 24329.
        $repository = StaticEntityRepository::of(EntityCollection::class, []);

        $existence = $this->existence($repository, $connection);
        $definition = $this->productCategory();
        $keys = array_filter($existence->keys($definition, [
            ['productId' => self::ID_A, 'productVersionId' => self::DRAFT, 'categoryId' => self::ID_B],
            ['productId' => self::ID_B, 'productVersionId' => strtoupper(self::DRAFT), 'categoryId' => self::ID_A],
        ], self::CONTEXT_VERSION));

        static::assertSame([true, false], $existence->exist($definition, $keys, Context::createDefaultContext()));
        static::assertSame([], $repository->searchedCriteria);
    }

    public function testNoLookupRunsWithoutKeys(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchFirstColumn');
        $registry = $this->createMock(DefinitionInstanceRegistry::class);
        $registry->expects($this->never())->method('getRepository');

        static::assertSame([], (new McpRecordExistence($registry, $connection))->exist($this->product(), [], Context::createDefaultContext()));
    }

    /**
     * @param StaticEntityRepository<*>|null $repository
     */
    private function existence(?StaticEntityRepository $repository = null, ?Connection $connection = null): McpRecordExistence
    {
        $registry = static::createStub(DefinitionInstanceRegistry::class);
        if ($repository !== null) {
            $registry->method('getRepository')->willReturn($repository);
        }

        return new McpRecordExistence($registry, $connection ?? static::createStub(Connection::class));
    }

    /**
     * @param list<array<string, string>> $primaryKeys
     *
     * @return IdSearchResult<array<string, string>>
     */
    private static function compositeResult(array $primaryKeys, Criteria $criteria, Context $context): IdSearchResult
    {
        $data = [];
        foreach ($primaryKeys as $primaryKey) {
            $data[implode('-', $primaryKey)] = ['primaryKey' => $primaryKey, 'data' => []];
        }

        return new IdSearchResult(\count($data), $data, $criteria, $context);
    }

    private function product(): EntityDefinition
    {
        $definition = new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'product';
            }

            public function isVersionAware(): bool
            {
                return true;
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([
                    (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
                    (new VersionField())->addFlags(new PrimaryKey(), new Required()),
                ]);
            }
        };
        $definition->compile(static::createStub(DefinitionInstanceRegistry::class));

        return $definition;
    }

    private function translation(): EntityDefinition
    {
        $definition = new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'product_translation';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([
                    (new FkField('product_id', 'productId', 'product'))->addFlags(new PrimaryKey(), new Required()),
                    (new FkField('language_id', 'languageId', 'language'))->addFlags(new PrimaryKey(), new Required()),
                    (new ReferenceVersionField('product'))->addFlags(new PrimaryKey(), new Required()),
                ]);
            }
        };
        $definition->compile(static::createStub(DefinitionInstanceRegistry::class));

        return $definition;
    }

    private function productCategory(): EntityDefinition
    {
        $definition = new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'product_category';
            }

            public function isVersionAware(): bool
            {
                return true;
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([
                    (new FkField('product_id', 'productId', 'product'))->addFlags(new PrimaryKey(), new Required()),
                    (new ReferenceVersionField('product'))->addFlags(new PrimaryKey(), new Required()),
                    (new FkField('category_id', 'categoryId', 'category'))->addFlags(new PrimaryKey(), new Required()),
                    (new ReferenceVersionField('category'))->addFlags(new PrimaryKey(), new Required()),
                ]);
            }
        };
        $definition->compile(static::createStub(DefinitionInstanceRegistry::class));

        return $definition;
    }

    private function stringKeyed(): EntityDefinition
    {
        $definition = new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'string_keyed';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([
                    (new StringField('key', 'key'))->addFlags(new PrimaryKey(), new Required()),
                ]);
            }
        };
        $definition->compile(static::createStub(DefinitionInstanceRegistry::class));

        return $definition;
    }
}
