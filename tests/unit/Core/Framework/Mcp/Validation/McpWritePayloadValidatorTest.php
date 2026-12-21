<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Validation;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Computed;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Runtime;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FloatField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslationsAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Validation\McpWritePayloadValidator;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpWritePayloadValidator::class)]
class McpWritePayloadValidatorTest extends TestCase
{
    public function testAPayloadOfKnownFieldsPasses(): void
    {
        $payload = [[
            'id' => 'a',
            'productNumber' => 'SW-1',
            'manufacturerId' => 'm',
            'name' => 'translated field on the entity',
            'customFields' => ['anything' => ['goes' => 'here', 'unknown' => true]],
            'manufacturer' => ['id' => 'm', 'name' => 'ACME'],
            'prices' => [['quantityStart' => 1], ['id' => 'p']],
            'categories' => [['id' => 'c1'], ['id' => 'c2', 'name' => 'a new category']],
            'translations' => [
                '018f0a5c00000000000000000000aaaa' => ['name' => 'by language id'],
                'en-GB' => ['name' => 'by locale', 'customFields' => ['x' => 1]],
            ],
        ], [
            'translations' => [['languageId' => 'l', 'name' => 'as a list']],
        ]];

        static::assertNull($this->validator()->validate($this->product(), $payload, $this->userContext()));
    }

    public function testAnUnknownFieldNamesThePointerAndSuggestsTheClosestField(): void
    {
        $error = $this->validator()->validate($this->product(), [['productNumber' => 'SW-1'], ['manufacturerrId' => 'm']], $this->userContext());

        static::assertNotNull($error);
        static::assertSame(McpToolError::UNKNOWN_FIELD, $error->code);
        static::assertSame('/manufacturerrId', $error->pointer);
        static::assertSame(1, $error->recordIndex);
        static::assertSame(['suggestion' => 'manufacturerId'], $error->details);
        static::assertSame('record 1, /manufacturerrId: Unknown field "manufacturerrId" on "product". Did you mean "manufacturerId"?', $error->message);
    }

    public function testTheSuggestionIgnoresCase(): void
    {
        $error = $this->validator()->validate($this->product(), [['Name' => 'x']], $this->userContext());

        static::assertSame(['suggestion' => 'name'], $error?->details);
    }

    public function testAFieldThatResemblesNothingGetsNoSuggestion(): void
    {
        $error = $this->validator()->validate($this->product(), [['type' => 'remove']], $this->userContext());

        static::assertNotNull($error);
        static::assertSame(McpToolError::UNKNOWN_FIELD, $error->code);
        static::assertSame([], $error->details);
        static::assertStringNotContainsString('Did you mean', $error->message);
    }

    public function testAReadOnlyFieldIsNeverSuggested(): void
    {
        // "childCoun" is one letter away from the write-protected "childCount", which is not what the agent can set.
        $error = $this->validator()->validate($this->product(), [['childCoun' => 1]], $this->userContext());

        static::assertSame(McpToolError::UNKNOWN_FIELD, $error?->code);
        static::assertSame([], $error->details);
    }

    /**
     * @param array<string, mixed> $record
     */
    #[DataProvider('taxRecordProvider')]
    public function testSuggestsTheFieldTheAgentMeant(array $record, string $pointer, ?string $expected): void
    {
        $tax = $this->compile([
            'tax' => [
                (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
                new FloatField('tax_rate', 'taxRate'),
                new StringField('name', 'name'),
                new IntField('position', 'position'),
                new JsonField('custom_fields', 'customFields'),
            ],
        ])['tax'];

        $error = $this->validator()->validate($tax, [$record], $this->userContext());

        static::assertSame(McpToolError::UNKNOWN_FIELD, $error?->code);
        static::assertSame($pointer, $error->pointer);
        static::assertSame($expected === null ? [] : ['suggestion' => $expected], $error->details);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string|null}>
     */
    public static function taxRecordProvider(): iterable
    {
        yield 'the last segment of a field names the field before a field a typo away' => [['rate' => 7], '/rate', 'taxRate'];
        yield 'the last segment of a field next to the fields the record sets' => [['name' => 'Reduced', 'rate' => 7], '/rate', 'taxRate'];
        yield 'snake case of a field names the field' => [['tax_rate' => 7], '/tax_rate', 'taxRate'];
        yield 'a field the record sets is no guess' => [['name' => 'Reduced', 'Name' => 'Reduced'], '/Name', null];
        yield 'a field the record holding the extensions sets is no guess' => [['name' => 'Reduced', 'extensions' => ['Name' => 'Reduced']], '/extensions/Name', null];
    }

    #[DataProvider('readOnlyProvider')]
    public function testAReadOnlyFieldIsRejectedWithItsReason(string $field, string $reason): void
    {
        $error = $this->validator()->validate($this->product(), [['productNumber' => 'SW-1'], [$field => 1]], $this->userContext());

        static::assertNotNull($error);
        static::assertSame(McpToolError::READ_ONLY_FIELD, $error->code);
        static::assertSame('/' . $field, $error->pointer);
        static::assertSame(1, $error->recordIndex);
        static::assertSame(['reason' => $reason], $error->details);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function readOnlyProvider(): iterable
    {
        yield 'write-protected' => ['childCount', McpWritePayloadValidator::REASON_WRITE_PROTECTED];
        yield 'computed' => ['available', McpWritePayloadValidator::REASON_COMPUTED];
        yield 'runtime' => ['variation', McpWritePayloadValidator::REASON_RUNTIME];
        yield 'updated at' => ['updatedAt', McpWritePayloadValidator::REASON_TIMESTAMP];
    }

    public function testACreatedAtIsAcceptedOnARecordThatIsCreated(): void
    {
        $newId = Uuid::randomHex();

        // Without an id, and with an id nothing is stored under, the write creates the record and the DAL stores the value.
        $validator = $this->validator([]);
        static::assertNull($validator->validate($this->product(), [
            ['productNumber' => 'SW-1', 'createdAt' => '2026-01-01T00:00:00+00:00'],
            ['id' => $newId, 'productNumber' => 'SW-2', 'createdAt' => '2026-01-01T00:00:00+00:00'],
        ], $this->userContext()));
    }

    public function testACreatedAtIsRejectedOnARecordThatExists(): void
    {
        $existingId = Uuid::randomHex();
        $newId = Uuid::randomHex();

        $error = $this->validator([$existingId])->validate($this->product(), [
            ['id' => $newId, 'createdAt' => '2026-01-01T00:00:00+00:00'],
            ['id' => $existingId, 'createdAt' => '2026-01-01T00:00:00+00:00'],
        ], $this->userContext());

        static::assertNotNull($error);
        static::assertSame(McpToolError::READ_ONLY_FIELD, $error->code);
        static::assertSame('/createdAt', $error->pointer);
        static::assertSame(1, $error->recordIndex);
        static::assertSame(['reason' => McpWritePayloadValidator::REASON_TIMESTAMP], $error->details);
    }

    public function testACreatedAtIsRejectedOnASecondRecordWithTheIdOfAnEarlierOne(): void
    {
        $id = Uuid::randomHex();

        // The DAL creates the first record and updates the second one, which drops its `createdAt`.
        $error = $this->validator([])->validate($this->product(), [
            ['id' => $id, 'createdAt' => '2026-01-01T00:00:00+00:00'],
            ['id' => $id, 'createdAt' => '2026-01-01T00:00:00+00:00'],
        ], $this->userContext());

        static::assertNotNull($error);
        static::assertSame(McpToolError::READ_ONLY_FIELD, $error->code);
        static::assertSame('/createdAt', $error->pointer);
        static::assertSame(1, $error->recordIndex);
    }

    public function testTheExistenceOfTheRecordsIsLookedUpOnceAndOnlyForACreatedAt(): void
    {
        $validator = $this->validatorWith(static function (Criteria $criteria): array {
            static::assertCount(2, self::searchedIds($criteria));

            return [];
        }, once: true);

        static::assertNull($validator->validate($this->product(), [
            ['id' => Uuid::randomHex(), 'createdAt' => 'x'],
            ['id' => Uuid::randomHex(), 'createdAt' => 'x'],
            ['id' => Uuid::randomHex(), 'productNumber' => 'no createdAt, no lookup'],
        ], $this->userContext()));
    }

    public function testACreatedAtOfAVersionedRecordIsDecidedByItsIdInTheVersionOfTheContext(): void
    {
        $existingId = Uuid::randomHex();
        $newId = Uuid::randomHex();
        $versionId = Uuid::randomHex();
        $context = $this->userContext()->createWithVersionId($versionId);

        $validator = $this->validatorWith(static function (Criteria $criteria, Context $context) use ($existingId, $versionId): array {
            static::assertSame($versionId, $context->getVersionId());
            static::assertEquals(new EqualsFilter('versionId', $versionId), $criteria->getFilters()[0]);

            return [$existingId];
        }, once: true);

        $id = static fn (): Field => (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required());
        $definition = $this->compile([
            'category' => [$id(), new VersionField(), new StringField('name', 'name'), new CreatedAtField()],
        ])['category'];

        // The `versionId` is part of the primary key of a versioned entity, yet the record is identified by its id.
        $error = $validator->validate($definition, [
            ['id' => $newId, 'name' => 'created', 'createdAt' => '2026-01-01T00:00:00+00:00'],
            ['id' => $existingId, 'createdAt' => '2026-01-01T00:00:00+00:00'],
        ], $context);

        static::assertNotNull($error);
        static::assertSame(McpToolError::READ_ONLY_FIELD, $error->code);
        static::assertSame('/createdAt', $error->pointer);
        static::assertSame(1, $error->recordIndex);
    }

    public function testACreatedAtInsideExtensionsIsRejectedOnARecordThatExists(): void
    {
        $existingId = Uuid::randomHex();

        // The DAL merges `extensions` into the record, so the key is a `createdAt` of the record all the same.
        $error = $this->validator([$existingId])->validate($this->product(), [
            ['id' => $existingId, 'extensions' => ['createdAt' => '2026-01-01T00:00:00+00:00']],
        ], $this->userContext());

        static::assertNotNull($error);
        static::assertSame(McpToolError::READ_ONLY_FIELD, $error->code);
        static::assertSame('/extensions/createdAt', $error->pointer);
        static::assertSame(0, $error->recordIndex);
    }

    public function testACreatedAtInsideExtensionsIsAcceptedOnARecordThatIsCreated(): void
    {
        static::assertNull($this->validator([])->validate($this->product(), [
            ['id' => Uuid::randomHex(), 'extensions' => ['createdAt' => '2026-01-01T00:00:00+00:00']],
        ], $this->userContext()));
    }

    public function testACreatedAtOfAVersionedRecordIsDecidedInTheVersionThePayloadNames(): void
    {
        $id = Uuid::randomHex();
        $contextVersion = Uuid::randomHex();
        $payloadVersion = Uuid::randomHex();
        $searched = [];

        $validator = $this->validatorWith(static function (Criteria $criteria, Context $context) use (&$searched, $id, $payloadVersion): array {
            $searched[] = $context->getVersionId();

            // The record exists in the version of the payload only.
            return $context->getVersionId() === $payloadVersion ? [$id] : [];
        });

        $definition = $this->compile([
            'category' => [(new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()), new VersionField(), new StringField('name', 'name'), new CreatedAtField()],
        ])['category'];

        $error = $validator->validate($definition, [
            ['id' => $id, 'versionId' => strtoupper($payloadVersion), 'createdAt' => '2026-01-01T00:00:00+00:00'],
            ['id' => $id, 'createdAt' => '2026-01-01T00:00:00+00:00'],
        ], $this->userContext()->createWithVersionId($contextVersion));

        // The first record updates the version of its payload, the second one creates the record in the version of the context.
        static::assertNotNull($error);
        static::assertSame('/createdAt', $error->pointer);
        static::assertSame(0, $error->recordIndex);
        static::assertEqualsCanonicalizing([$payloadVersion, $contextVersion], $searched);
    }

    public function testACreatedAtOfATranslationIsDecidedByItsFullPrimaryKey(): void
    {
        $productId = Uuid::randomHex();
        $existingLanguage = Uuid::randomHex();
        $newLanguage = Uuid::randomHex();

        $validator = $this->validatorWith(static function (Criteria $criteria) use ($productId, $newLanguage, $existingLanguage): array {
            static::assertEquals(new OrFilter([
                new AndFilter([new EqualsFilter('productId', $productId), new EqualsFilter('languageId', $newLanguage)]),
                new AndFilter([new EqualsFilter('productId', $productId), new EqualsFilter('languageId', $existingLanguage)]),
            ]), array_values(array_filter($criteria->getFilters(), static fn (Filter $filter): bool => $filter instanceof OrFilter))[0] ?? null);

            return [['productId' => $productId, 'languageId' => $existingLanguage]];
        }, once: true);

        // The DAL creates the translation of the new language and updates the one of the existing language.
        $error = $validator->validate($this->definitions()['product_translation'], [
            ['productId' => $productId, 'languageId' => $newLanguage, 'createdAt' => '2026-01-01T00:00:00+00:00'],
            ['productId' => $productId, 'languageId' => $existingLanguage, 'createdAt' => '2026-01-01T00:00:00+00:00'],
        ], $this->userContext());

        static::assertNotNull($error);
        static::assertSame(McpToolError::READ_ONLY_FIELD, $error->code);
        static::assertSame('/createdAt', $error->pointer);
        static::assertSame(1, $error->recordIndex);
        static::assertSame(['reason' => McpWritePayloadValidator::REASON_TIMESTAMP], $error->details);
    }

    public function testACreatedAtIsRejectedOnARecordWhosePrimaryKeyIsNoId(): void
    {
        $definition = $this->compile([
            'currency_code' => [(new StringField('code', 'code'))->addFlags(new PrimaryKey(), new Required()), new CreatedAtField()],
        ])['currency_code'];

        // Without an id to look up, the record counts as existing, so the DAL would drop its `createdAt`.
        $error = $this->validatorWith(null)->validate($definition, [['code' => 'EUR', 'createdAt' => 'x']], $this->userContext());

        static::assertNotNull($error);
        static::assertSame(McpToolError::READ_ONLY_FIELD, $error->code);
        static::assertSame('/createdAt', $error->pointer);
        static::assertSame(['reason' => McpWritePayloadValidator::REASON_TIMESTAMP], $error->details);
    }

    public function testACreatedAtOfANestedRecordIsRejected(): void
    {
        $error = $this->validator([])->validate($this->product(), [['createdAt' => 'x', 'manufacturer' => ['createdAt' => 'x']]], $this->userContext());

        static::assertSame('/manufacturer/createdAt', $error?->pointer);
        static::assertSame(McpToolError::READ_ONLY_FIELD, $error->code);
    }

    public function testWriteProtectionIsDecidedByTheScopeOfTheContext(): void
    {
        $validator = $this->validator();
        $payload = [['onlyForTheUser' => 'a'], ['onlyForTheSystem' => 'b']];

        $user = $validator->validate($this->product(), $payload, $this->userContext());
        static::assertSame('/onlyForTheSystem', $user?->pointer);
        static::assertSame(McpToolError::READ_ONLY_FIELD, $user->code);
        static::assertStringContainsString('"user" scope', $user->message);

        // The default context has the system source, and with it the system scope.
        $system = $validator->validate($this->product(), $payload, Context::createDefaultContext());
        static::assertSame('/onlyForTheUser', $system?->pointer);
        static::assertSame(McpToolError::READ_ONLY_FIELD, $system->code);
    }

    /**
     * @param array<string, mixed> $record
     */
    #[DataProvider('nestedProvider')]
    public function testItDescendsIntoAssociationPayloads(array $record, string $pointer, string $code): void
    {
        $error = $this->validator()->validate($this->product(), [$record], $this->userContext());

        static::assertNotNull($error);
        static::assertSame($code, $error->code);
        static::assertSame($pointer, $error->pointer);
        static::assertSame(0, $error->recordIndex);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function nestedProvider(): iterable
    {
        yield 'to-one' => [['manufacturer' => ['nmae' => 'x']], '/manufacturer/nmae', McpToolError::UNKNOWN_FIELD];
        yield 'to-many' => [['prices' => [['quantityStart' => 1], ['quantityStrat' => 1]]], '/prices/1/quantityStrat', McpToolError::UNKNOWN_FIELD];
        yield 'many-to-many with a new record' => [['categories' => [['id' => 'c', 'nmae' => 'x']]], '/categories/0/nmae', McpToolError::UNKNOWN_FIELD];
        yield 'many-to-many without an association to the other side' => [['tags' => [['tagId' => 't', 'nmae' => 'x']]], '/tags/0/nmae', McpToolError::UNKNOWN_FIELD];
        yield 'many-to-many link with a flag of the mapping' => [['categories' => [['id' => 'c', 'productId' => 'p']]], '/categories/0/productId', McpToolError::UNKNOWN_FIELD];
        yield 'translations by locale' => [['translations' => ['en-GB' => ['nmae' => 'x']]], '/translations/en-GB/nmae', McpToolError::UNKNOWN_FIELD];
        yield 'translations as a list' => [['translations' => [['languageId' => 'l', 'nmae' => 'x']]], '/translations/0/nmae', McpToolError::UNKNOWN_FIELD];
        yield 'read-only in a translation' => [['translations' => ['en-GB' => ['createdAt' => 'x']]], '/translations/en-GB/createdAt', McpToolError::READ_ONLY_FIELD];
        yield 'read-only in an association' => [['manufacturer' => ['updatedAt' => 'x']], '/manufacturer/updatedAt', McpToolError::READ_ONLY_FIELD];
        yield 'extensions' => [['extensions' => ['nope' => 1]], '/extensions/nope', McpToolError::UNKNOWN_FIELD];
        yield 'pointer escaping' => [['a/b~c' => 1], '/a~1b~0c', McpToolError::UNKNOWN_FIELD];
    }

    public function testEveryFailureOfTheWriteIsReported(): void
    {
        $error = $this->validator()->validate($this->product(), [
            ['nmae' => 'x', 'updatedAt' => 'y'],
            'not a record',
            ['manufacturer' => ['nmae' => 'x']],
        ], $this->userContext());

        static::assertNotNull($error);
        static::assertSame(McpToolError::WRITE_FAILED, $error->code);

        $violations = array_map(
            static fn (array $violation): array => array_intersect_key($violation, ['code' => true, 'pointer' => true, 'recordIndex' => true]),
            $error->details['violations'],
        );

        static::assertSame([
            ['code' => 'unknown_field', 'pointer' => '/nmae', 'recordIndex' => 0],
            ['code' => 'read_only_field', 'pointer' => '/updatedAt', 'recordIndex' => 0],
            ['code' => 'unknown_field', 'pointer' => '/manufacturer/nmae', 'recordIndex' => 2],
        ], $violations);
    }

    /**
     * The context of an Admin API request, which is what an MCP tool writes with: the user scope.
     */
    private function userContext(): Context
    {
        $context = new Context(new AdminApiSource(null, null));
        static::assertSame(Context::USER_SCOPE, $context->getScope());

        return $context;
    }

    /**
     * @param list<string> $existingIds the ids of the records of the product entity that exist
     */
    private function validator(array $existingIds = []): McpWritePayloadValidator
    {
        return $this->validatorWith(static fn (Criteria $criteria): array => array_values(array_intersect(self::searchedIds($criteria), $existingIds)));
    }

    /**
     * @param \Closure(Criteria, Context): list<string|array<string, string>>|null $search the stored primary keys a lookup finds, null expects no lookup at all
     */
    private function validatorWith(?\Closure $search, bool $once = false): McpWritePayloadValidator
    {
        if ($search === null) {
            $repository = $this->createMock(EntityRepository::class);
            $repository->expects($this->never())->method('searchIds');
        } else {
            $callback = static function (Criteria $criteria, Context $context) use ($search): IdSearchResult {
                $data = [];
                foreach ($search($criteria, $context) as $primaryKey) {
                    $data[\is_array($primaryKey) ? implode('-', $primaryKey) : $primaryKey] = ['primaryKey' => $primaryKey, 'data' => []];
                }

                return new IdSearchResult(\count($data), $data, $criteria, $context);
            };

            if ($once) {
                $repository = $this->createMock(EntityRepository::class);
                $repository->expects($this->once())->method('searchIds')->willReturnCallback($callback);
            } else {
                $repository = static::createStub(EntityRepository::class);
                $repository->method('searchIds')->willReturnCallback($callback);
            }
        }

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('getRepository')->willReturn($repository);

        return new McpWritePayloadValidator(new McpToolErrorMapper(static::createStub(LoggerInterface::class), $registry), new McpRecordExistence($registry, static::createStub(Connection::class)));
    }

    /**
     * @return list<string> the ids a lookup of records with an `id` searches for
     */
    private static function searchedIds(Criteria $criteria): array
    {
        foreach ($criteria->getFilters() as $filter) {
            if ($filter instanceof EqualsAnyFilter && $filter->getField() === 'id') {
                /** @var list<string> $ids */
                $ids = $filter->getValue();

                return $ids;
            }
        }

        return [];
    }

    private function product(): EntityDefinition
    {
        return $this->definitions()['product'];
    }

    /**
     * @return array<string, EntityDefinition>
     */
    private function definitions(): array
    {
        $id = static fn (string $storageName = 'id', string $propertyName = 'id'): Field => (new IdField($storageName, $propertyName))->addFlags(new PrimaryKey(), new Required());

        return $this->compile([
            'product' => [
                $id(),
                new StringField('product_number', 'productNumber'),
                new TranslatedField('name'),
                new JsonField('custom_fields', 'customFields'),
                new FkField('manufacturer_id', 'manufacturerId', 'manufacturer'),
                new ManyToOneAssociationField('manufacturer', 'manufacturer_id', 'manufacturer'),
                new OneToManyAssociationField('prices', 'product_price', 'product_id'),
                new ManyToManyAssociationField('categories', 'category', 'product_category', 'product_id', 'category_id'),
                new ManyToManyAssociationField('tags', 'tag', 'product_tag', 'product_id', 'tag_id'),
                new TranslationsAssociationField('product_translation', 'product_id'),
                (new IntField('child_count', 'childCount'))->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
                (new IntField('available', 'available'))->addFlags(new Computed()),
                (new StringField('variation', 'variation'))->addFlags(new Runtime()),
                (new StringField('only_for_the_user', 'onlyForTheUser'))->addFlags(new WriteProtected(Context::USER_SCOPE)),
                (new StringField('only_for_the_system', 'onlyForTheSystem'))->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
                new CreatedAtField(),
                new UpdatedAtField(),
            ],
            'manufacturer' => [
                $id(),
                new TranslatedField('name'),
                new UpdatedAtField(),
            ],
            'product_price' => [
                $id(),
                new FkField('product_id', 'productId', 'product'),
                new IntField('quantity_start', 'quantityStart'),
            ],
            'category' => [
                $id(),
                new StringField('name', 'name'),
            ],
            'tag' => [
                $id(),
                new StringField('name', 'name'),
            ],
            // A mapping without the association to the other side: its elements are records of the mapping.
            'product_tag' => [
                (new FkField('product_id', 'productId', 'product'))->addFlags(new PrimaryKey(), new Required()),
                (new FkField('tag_id', 'tagId', 'tag'))->addFlags(new PrimaryKey(), new Required()),
            ],
            'product_category' => [
                (new FkField('product_id', 'productId', 'product'))->addFlags(new PrimaryKey(), new Required()),
                (new FkField('category_id', 'categoryId', 'category'))->addFlags(new PrimaryKey(), new Required()),
                new ManyToOneAssociationField('category', 'category_id', 'category'),
            ],
            'product_translation' => [
                (new FkField('product_id', 'productId', 'product'))->addFlags(new PrimaryKey(), new Required()),
                (new FkField('language_id', 'languageId', 'language'))->addFlags(new PrimaryKey(), new Required()),
                new StringField('name', 'name'),
                new JsonField('custom_fields', 'customFields'),
                new CreatedAtField(),
            ],
        ]);
    }

    /**
     * @param array<non-empty-string, list<Field>> $definitionsMap
     *
     * @return array<string, EntityDefinition>
     */
    private function compile(array $definitionsMap): array
    {
        $definitions = [];

        foreach ($definitionsMap as $entityName => $fields) {
            /** @phpstan-ignore method.deprecated */
            $definitions[$entityName] = new class($entityName, new FieldCollection($fields)) extends EntityDefinition {
                /**
                 * @param non-empty-string $name
                 */
                public function __construct(
                    private readonly string $name,
                    private readonly FieldCollection $fieldList,
                ) {
                }

                public function getEntityName(): string
                {
                    return $this->name;
                }

                protected function defineFields(): FieldCollection
                {
                    return $this->fieldList;
                }
            };
        }

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('getByClassOrEntityName')->willReturnCallback(
            static fn (string $classOrName): EntityDefinition => $definitions[$classOrName] ?? throw new \RuntimeException('Definition not found: ' . $classOrName)
        );

        foreach ($definitions as $definition) {
            $definition->compile($registry);
        }

        return $definitions;
    }
}
