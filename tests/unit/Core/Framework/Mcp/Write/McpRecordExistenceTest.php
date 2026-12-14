<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Write;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;
use Shopware\Core\Framework\Mcp\Write\McpRecordKey;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpRecordExistence::class)]
#[CoversClass(McpRecordKey::class)]
class McpRecordExistenceTest extends TestCase
{
    private const ID_A = '0190a5f0e5a07b6a8f3e1d2c3b4a5968';
    private const ID_B = '0190a5f0e5a07b6a8f3e1d2c3b4a5969';
    private const DRAFT = '0190a5f0e5a07b6a8f3e1d2c3b4a5980';
    private const CONTEXT_VERSION = '0190a5f0e5a07b6a8f3e1d2c3b4a5990';

    public function testAnEntityIsIdentifiedByItsIdOrItsKeyFields(): void
    {
        $existence = new McpRecordExistence(static::createStub(Connection::class));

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
        $key = (new McpRecordExistence(static::createStub(Connection::class)))->keys($this->product(), [$record], self::CONTEXT_VERSION)[0];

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
        $key = (new McpRecordExistence(static::createStub(Connection::class)))->keys($this->translation(), [$record], self::CONTEXT_VERSION)[0];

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
        $keys = (new McpRecordExistence(static::createStub(Connection::class)))->keys($this->stringKeyed(), [['key' => 'a']], self::CONTEXT_VERSION);

        static::assertSame([null], $keys);
    }

    public function testTheKeysAreLookedUpWithOneQueryPerVersion(): void
    {
        $queries = [];
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly(2))->method('fetchFirstColumn')->willReturnCallback(
            static function (string $query, array $params, array $types) use (&$queries): array {
                $queries[] = [$query, $params, $types];

                return $params['v0'] === hex2bin(self::DRAFT) ? [self::ID_B] : [self::ID_A];
            }
        );

        $existence = new McpRecordExistence($connection);
        $definition = $this->product();
        $keys = array_filter($existence->keys($definition, [
            'a' => ['id' => self::ID_A],
            'b' => ['id' => self::ID_B, 'versionId' => self::DRAFT],
            'c' => ['id' => self::ID_B],
            'd' => ['id' => self::ID_A, 'versionId' => self::DRAFT],
        ], Defaults::LIVE_VERSION));

        static::assertSame(['a' => true, 'b' => true, 'c' => false, 'd' => false], $existence->exist($definition, $keys));

        static::assertSame('SELECT LOWER(HEX(`id`)) FROM `product` WHERE `version_id` = :v0 AND `id` IN (:ids)', $queries[0][0]);
        static::assertSame(['v0' => hex2bin(Defaults::LIVE_VERSION), 'ids' => [hex2bin(self::ID_A), hex2bin(self::ID_B)]], $queries[0][1]);
        static::assertSame(['ids' => ArrayParameterType::BINARY], $queries[0][2]);
        static::assertSame(['v0' => hex2bin(self::DRAFT), 'ids' => [hex2bin(self::ID_B), hex2bin(self::ID_A)]], $queries[1][1]);
    }

    public function testAKeyOfSeveralFieldsIsMatchedOnEveryField(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchFirstColumn')
            ->with(
                'SELECT CONCAT_WS(\'|\', LOWER(HEX(`product_id`)), LOWER(HEX(`language_id`))) FROM `product_translation` WHERE `product_version_id` = :v0 AND ((`product_id` = :k0_0 AND `language_id` = :k0_1) OR (`product_id` = :k1_0 AND `language_id` = :k1_1))',
                [
                    'v0' => hex2bin(Defaults::LIVE_VERSION),
                    'k0_0' => hex2bin(self::ID_A),
                    'k0_1' => hex2bin(self::ID_B),
                    'k1_0' => hex2bin(self::ID_B),
                    'k1_1' => hex2bin(self::ID_B),
                ],
                [],
            )
            ->willReturn([self::ID_B . '|' . self::ID_B]);

        $existence = new McpRecordExistence($connection);
        $definition = $this->translation();
        $keys = array_filter($existence->keys($definition, [
            ['productId' => self::ID_A, 'languageId' => self::ID_B],
            ['productId' => self::ID_B, 'languageId' => self::ID_B],
            ['productId' => self::ID_A, 'languageId' => self::ID_B],
        ], self::CONTEXT_VERSION));

        static::assertSame([false, true, false], $existence->exist($definition, $keys));
    }

    public function testNoQueryRunsWithoutKeys(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchFirstColumn');

        static::assertSame([], (new McpRecordExistence($connection))->exist($this->product(), []));
    }

    public function testTheKeyAsAStringTellsKeysApart(): void
    {
        $live = new McpRecordKey(['id' => self::ID_A], ['versionId' => Defaults::LIVE_VERSION]);
        $draft = new McpRecordKey(['id' => self::ID_A], ['versionId' => self::DRAFT]);

        static::assertSame(self::ID_A . '@' . Defaults::LIVE_VERSION, $live->toString());
        static::assertNotSame($live->toString(), $draft->toString());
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
