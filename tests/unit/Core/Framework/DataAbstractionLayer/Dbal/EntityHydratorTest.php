<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Dbal;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityHydrator;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityReader;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityTranslationDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CustomFields;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Extension;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Projected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FloatField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslationsAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\TestDefinition\CustomFieldPlainTestDefinition;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\TestDefinition\CustomFieldTestDefinition;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\TestDefinition\CustomFieldTestTranslationDefinition;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\TestDefinition\SingleEntityDependencyTestDependencyDefinition;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\TestDefinition\SingleEntityDependencyTestDependencySubDefinition;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\TestDefinition\SingleEntityDependencyTestRootDefinition;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\TestDefinition\SingleEntityDependencyTestSubDefinition;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\TestDefinition\ToManyAssociationDefinition;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\TestDefinition\TranslatableTestDefinition;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\TestDefinition\TranslatableTestHydrator;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\TestDefinition\TranslatableTestTranslationDefinition;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(EntityHydrator::class)]
class EntityHydratorTest extends TestCase
{
    private EntityHydrator $hydrator;

    private StaticDefinitionInstanceRegistry $definitionInstanceRegistry;

    protected function setUp(): void
    {
        $container = new ContainerBuilder();
        $this->hydrator = new EntityHydrator($container);
        $container->set(EntityHydrator::class, $this->hydrator);

        $this->definitionInstanceRegistry = new StaticDefinitionInstanceRegistry(
            [
                FkExtensionFieldTest::class,
                CustomFieldPlainTestDefinition::class,
                CustomFieldTestDefinition::class,
                CustomFieldTestTranslationDefinition::class,
                TranslatableTestDefinition::class,
                TranslatableTestTranslationDefinition::class,
                SingleEntityDependencyTestRootDefinition::class,
                SingleEntityDependencyTestSubDefinition::class,
                SingleEntityDependencyTestDependencyDefinition::class,
                SingleEntityDependencyTestDependencySubDefinition::class,
                ToManyAssociationDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
    }

    public function testTranslateSupportsLegacyOverrides(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new class($container) extends TranslatableTestHydrator {
            public bool $translated = false;

            protected function translate(EntityDefinition $definition, Entity $entity, array $row, string $root, Context $context, array $fields): void
            {
                $this->translated = true;
                parent::translate($definition, $entity, $row, $root, $context, $fields);
            }
        };
        $container->set(TranslatableTestHydrator::class, $hydrator);
        $definition = $this->definitionInstanceRegistry->get(TranslatableTestDefinition::class);

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => Uuid::randomBytes(),
            'test.name' => 'resolved',
            'test.translation.name' => 'current',
        ]], 'test', Context::createDefaultContext());

        static::assertTrue($hydrator->translated);
        $entity = $entities->first();
        static::assertInstanceOf(ArrayEntity::class, $entity);
        static::assertSame('resolved', $entity->getTranslation('name'));
        static::assertSame('current', $entity->get('name'));
    }

    public function testProjectedFieldUsesItsOrdinarySerializer(): void
    {
        $definition = $this->definitionInstanceRegistry->get(FkExtensionFieldTest::class);
        $definition->getFields()->addNewField((new IntField('projected', 'projected'))->addFlags(new Projected('test.projection')));
        $rows = [['test.id' => Uuid::randomBytes(), 'test.projected' => '42']];

        $entities = $this->hydrator->hydrate(new EntityCollection(), ArrayEntity::class, $definition, $rows, 'test', Context::createDefaultContext());

        $entity = $entities->first();
        static::assertNotNull($entity);
        static::assertSame(42, $entity->get('projected'));
    }

    #[DataProvider('associationValuesProvider')]
    public function testAssociationCachePreservesMissingAndPopulatedCustomReferenceKeys(bool $partial, ?bool $present): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [AssociationCacheTestDefinition::class, new AssociationCacheTargetTestDefinition('lookupValue')],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(AssociationCacheTestDefinition::class);
        $relatedId = Uuid::randomBytes();
        $row = ['test.id' => Uuid::randomBytes()];
        if ($present !== null) {
            $row['test.related.lookupValue'] = $present ? 'lookup' : null;
            $row['test.related.id'] = $present ? $relatedId : null;
        }

        $entities = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [$row], 'test', Context::createDefaultContext(), $partial ? ['id' => [], 'related' => []] : []);

        $entity = $entities->first();
        static::assertInstanceOf(ArrayEntity::class, $entity);
        $related = $entity->get('related');
        if ($present === true) {
            static::assertInstanceOf(ArrayEntity::class, $related);
            static::assertSame(Uuid::fromBytesToHex($relatedId), $related->getId());
            static::assertSame('lookup', $related->get('lookupValue'));
        } else {
            static::assertNull($related);
        }
    }

    /**
     * @return iterable<string, array{bool, ?bool}>
     */
    public static function associationValuesProvider(): iterable
    {
        yield 'missing join aliases' => [false, null];
        yield 'SQL null join' => [false, false];
        yield 'populated custom reference key' => [false, true];
        yield 'partial missing join aliases' => [true, null];
        yield 'partial SQL null join' => [true, false];
        yield 'partial custom reference also hydrates the primary key' => [true, true];
    }

    public function testMissingAssociationResolvesReferenceMetadataOnlyOnce(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [AssociationCacheTestDefinition::class, new AssociationCacheTargetTestDefinition('lookupValue')],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(AssociationCacheTestDefinition::class);
        $field = $this->getMockBuilder(ManyToOneAssociationField::class)
            ->setConstructorArgs(['related', 'related_key', AssociationCacheTargetTestDefinition::class, 'lookup'])
            ->onlyMethods(['getReferenceDefinition'])->getMock();
        $field->expects($this->once())->method('getReferenceDefinition')->willReturn($registry->get(AssociationCacheTargetTestDefinition::class));
        $definition->getFields()->addNewField($field);

        $entities = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [
            ['test.id' => Uuid::randomBytes()],
            ['test.id' => Uuid::randomBytes()],
        ], 'test', Context::createDefaultContext());

        static::assertCount(2, $entities);
        foreach ($entities as $entity) {
            static::assertNull($entity->get('related'));
        }
    }

    public function testAssociationMetadataIsNotSharedBetweenDefinitionInstances(): void
    {
        foreach (['firstLookup', 'secondLookup'] as $property) {
            $registry = new StaticDefinitionInstanceRegistry(
                [AssociationCacheTestDefinition::class, new AssociationCacheTargetTestDefinition($property)],
                static::createStub(ValidatorInterface::class),
                static::createStub(EntityWriteGatewayInterface::class)
            );
            $definition = $registry->get(AssociationCacheTestDefinition::class);
            $id = Uuid::randomBytes();

            $entities = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
                'test.id' => Uuid::randomBytes(),
                'test.related.id' => $id,
                'test.related.' . $property => 'lookup',
            ]], 'test', Context::createDefaultContext());

            $entity = $entities->first();
            static::assertNotNull($entity);
            $related = $entity->get('related');
            static::assertInstanceOf(ArrayEntity::class, $related);
            static::assertSame(Uuid::fromBytesToHex($id), $related->getId());
            static::assertSame('lookup', $related->get($property));
        }
    }

    public function testAssociationPropertyOverridesAreStillCalledForEveryRow(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [AssociationCacheTestDefinition::class, AssociationCacheTargetTestDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $container = new ContainerBuilder();
        $hydrator = new AssociationPropertyObserverTestHydrator($container);
        $container->set(EntityHydrator::class, $hydrator);
        $definition = $registry->get(AssociationCacheTestDefinition::class);

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [
            ['test.id' => Uuid::randomBytes()],
            ['test.id' => Uuid::randomBytes()],
        ], 'test', Context::createDefaultContext());

        static::assertCount(2, $entities);
        static::assertSame(2, $hydrator->propertyLookups);
    }

    /**
     * @param array<string, string> $translations
     * @param list<list<string|null>> $expectedInputs
     * @param array<string, bool>|null $expectedRaw
     */
    #[DataProvider('customFieldMergeOverrideProvider')]
    public function testCustomFieldMergeOverridesReceiveCompleteTranslationChains(bool $inheritance, array $translations, array $expectedInputs, ?array $expectedRaw): void
    {
        $container = new ContainerBuilder();
        $hydrator = new CustomFieldMergeOverrideTestHydrator($container);
        $container->set(EntityHydrator::class, $hydrator);
        $definition = $this->definitionInstanceRegistry->get(CustomFieldTestDefinition::class);
        $context = new Context(new SystemSource(), languageIdChain: [str_repeat('1', 32), Defaults::LANGUAGE_SYSTEM], considerInheritance: $inheritance);

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => Uuid::randomBytes(),
            'test.parentId' => Uuid::randomBytes(),
            ...$translations,
        ]], 'test', $context);

        static::assertSame($expectedInputs, $hydrator->mergeInputs);
        $entity = $entities->first();
        static::assertInstanceOf(ArrayEntity::class, $entity);
        static::assertSame(['fromMergeOverride' => true], $entity->getTranslation('customTranslated'));
        static::assertSame($expectedRaw, $entity->get('customTranslated'));
    }

    /**
     * @return iterable<string, array{bool, array<string, string>, list<list<string|null>>, array<string, bool>|null}>
     */
    public static function customFieldMergeOverrideProvider(): iterable
    {
        yield 'null translations still call the override' => [false, [], [[null, null]], null];
        yield 'populated translations retain null positions' => [false, [
            'test.translation.override_1.customTranslated' => '{"current":true}',
        ], [[null, '{"current":true}']], ['current' => true]];
        yield 'null inherited values still call both overrides' => [true, [], [[null, null, null, null], [null, null]], ['fromMergeOverride' => true]];
        yield 'inherited values retain chain and merge order' => [true, [
            'test.translation.override_1.customTranslated' => '{"current":true}',
        ], [[null, null, null, '{"current":true}'], [null, '{"current":true}']], ['current' => true, 'fromMergeOverride' => true]];
    }

    public function testFkExtensionFieldHydration(): void
    {
        $definition = $this->definitionInstanceRegistry->get(FkExtensionFieldTest::class);

        $id = Uuid::randomBytes();
        $normal = Uuid::randomBytes();
        $extended = Uuid::randomBytes();

        $rows = [
            [
                'test.id' => $id,
                'test.name' => 'test',
                'test.normalFk' => $normal,
                'test.extendedFk' => $extended,
            ],
        ];

        $structs = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, $rows, 'test', Context::createDefaultContext());
        static::assertCount(1, $structs);

        $first = $structs->first();

        static::assertInstanceOf(ArrayEntity::class, $first);

        static::assertSame('test', $first->get('name'));

        static::assertSame(Uuid::fromBytesToHex($id), $first->get('id'));
        static::assertSame(Uuid::fromBytesToHex($normal), $first->get('normalFk'));

        static::assertTrue($first->hasExtension(EntityReader::FOREIGN_KEYS));
        $foreignKeys = $first->getExtension(EntityReader::FOREIGN_KEYS);

        static::assertInstanceOf(ArrayStruct::class, $foreignKeys);

        static::assertTrue($foreignKeys->has('extendedFk'));
        static::assertSame(Uuid::fromBytesToHex($extended), $foreignKeys->get('extendedFk'));
    }

    /**
     * @param array<string, mixed>|null $raw
     * @param array<string, mixed> $translated
     */
    #[DataProvider('singleLanguageCustomFieldsProvider')]
    public function testSingleLanguageCustomFieldsPreserveRawNullsAndTranslatedValues(?string $source, ?array $raw, array $translated): void
    {
        $container = new ContainerBuilder();
        $hydrator = new SinglePassCustomFieldsTestHydrator($container);
        $container->set(EntityHydrator::class, $hydrator);
        $definition = $this->definitionInstanceRegistry->get(CustomFieldTestDefinition::class);
        $context = new Context(new SystemSource(), languageIdChain: [Defaults::LANGUAGE_SYSTEM], considerInheritance: false);

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => Uuid::randomBytes(),
            'test.translation.customTranslated' => $source,
        ]], 'test', $context);

        $entity = $entities->first();
        static::assertInstanceOf(ArrayEntity::class, $entity);
        static::assertSame($raw, $entity->get('customTranslated'));
        static::assertSame($translated, $entity->getTranslation('customTranslated'));
    }

    public static function singleLanguageCustomFieldsProvider(): \Generator
    {
        yield 'SQL null stays null while translated fields are empty' => [null, null, []];
        yield 'empty object stays empty' => ['{}', [], []];
        yield 'null keys are retained only in raw fields' => ['{"value":null}', ['value' => null], []];
        yield 'false values and nested data are retained' => ['{"count":0,"enabled":false,"text":"","fraction":1.0,"nested":{"value":null}}', ['count' => 0, 'enabled' => false, 'text' => '', 'fraction' => 1.0, 'nested' => ['value' => null]], ['count' => 0, 'enabled' => false, 'text' => '', 'fraction' => 1.0, 'nested' => ['value' => null]]];
    }

    public function testDuplicateRowsAreDeduplicatedByPrimaryKey(): void
    {
        $definition = $this->definitionInstanceRegistry->get(FkExtensionFieldTest::class);

        $id = Uuid::randomBytes();
        $otherId = Uuid::randomBytes();

        $rows = [
            ['test.id' => $id, 'test.name' => 'first', 'test.normalFk' => Uuid::randomBytes(), 'test.extendedFk' => Uuid::randomBytes()],
            // same primary key -> must hit the dedupe cache and reuse the first instance
            ['test.id' => $id, 'test.name' => 'duplicate', 'test.normalFk' => Uuid::randomBytes(), 'test.extendedFk' => Uuid::randomBytes()],
            ['test.id' => $otherId, 'test.name' => 'second', 'test.normalFk' => Uuid::randomBytes(), 'test.extendedFk' => Uuid::randomBytes()],
        ];

        $structs = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, $rows, 'test', Context::createDefaultContext());

        // the duplicate primary key collapses to a single entity
        static::assertCount(2, $structs);

        $first = $structs->get(Uuid::fromBytesToHex($id));
        static::assertInstanceOf(ArrayEntity::class, $first);
        static::assertSame(Uuid::fromBytesToHex($id), $first->get('id'));
        // the cached instance from the first row is reused, so the duplicate row does not overwrite it
        static::assertSame('first', $first->get('name'));

        $second = $structs->get(Uuid::fromBytesToHex($otherId));
        static::assertInstanceOf(ArrayEntity::class, $second);
        static::assertSame('second', $second->get('name'));
    }

    public function testToOneReferencesAreSharedPerVersion(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [VersionedReferenceTestDefinition::class, VersionedTargetTestDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(VersionedReferenceTestDefinition::class);

        $targetId = Uuid::randomHex();
        $firstVersionId = Uuid::randomHex();
        $secondVersionId = Uuid::randomHex();

        $rows = [
            [
                'test.id' => Uuid::randomBytes(),
                'test.target.id' => Uuid::fromHexToBytes($targetId),
                'test.target.versionId' => Uuid::fromHexToBytes($firstVersionId),
                'test.target.name' => 'first',
            ],
            [
                'test.id' => Uuid::randomBytes(),
                'test.target.id' => Uuid::fromHexToBytes($targetId),
                'test.target.versionId' => Uuid::fromHexToBytes($secondVersionId),
                'test.target.name' => 'second',
            ],
            [
                'test.id' => Uuid::randomBytes(),
                'test.target.id' => Uuid::fromHexToBytes($targetId),
                'test.target.versionId' => Uuid::fromHexToBytes($firstVersionId),
                'test.target.name' => 'first',
            ],
        ];

        $entities = $this->hydrator->hydrate(new EntityCollection(), ArrayEntity::class, $definition, $rows, 'test', Context::createDefaultContext());

        $targets = array_values($entities->map(static fn (Entity $entity): mixed => $entity->get('target')));
        static::assertCount(3, $targets);
        static::assertContainsOnlyInstancesOf(ArrayEntity::class, $targets);

        static::assertSame($firstVersionId, $targets[0]->get('versionId'));
        static::assertSame('first', $targets[0]->get('name'));
        static::assertSame($secondVersionId, $targets[1]->get('versionId'));
        static::assertSame('second', $targets[1]->get('name'));
        static::assertSame($targets[0], $targets[2], 'References to the same version share one instance');

        static::assertSame($targetId, $targets[0]->getUniqueIdentifier());
        static::assertSame($targetId, $targets[1]->getUniqueIdentifier(), 'Collections are keyed by the id without the version');
    }

    public function testTranslationWithZeroStringField(): void
    {
        $definition = $this->definitionInstanceRegistry->get(TranslatableTestDefinition::class);

        $id = Uuid::randomBytes();

        $rows = [
            [
                'test.id' => $id,
                'test.name' => '0',
                'test.translation.name' => '0',
            ],
        ];

        $structs = $this->createTranslatableHydrator()
            ->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, $rows, 'test', Context::createDefaultContext());
        static::assertCount(1, $structs);

        $first = $structs->first();
        static::assertNotNull($first);
        static::assertSame('0', $first->get('name'));
        static::assertSame('0', $first->getTranslation('name'));
    }

    /**
     * @param non-empty-list<non-empty-string> $languages
     */
    #[DataProvider('translationAccessorsProvider')]
    public function testTranslationAccessorsPreserveCurrentAndResolvedValues(array $languages, string $root, ?string $current, bool $inheritance): void
    {
        $definition = $this->definitionInstanceRegistry->get(TranslatableTestDefinition::class);
        $context = new Context(new SystemSource(), languageIdChain: $languages, considerInheritance: $inheritance);
        $suffix = \count($languages) === 1 ? '.translation' : '.translation.override_' . (\count($languages) - 1);
        $rows = [];
        foreach (['first', 'second'] as $value) {
            $rows[] = [
                $root . '.id' => Uuid::randomBytes(),
                $root . '.name' => $value,
                $root . '.translation.name' => 'system',
                $root . '.translation.override_1.name' => 'intermediate',
                $root . '.translation.override_2.name' => 'highest',
                $root . $suffix . '.name' => $current,
            ];
        }

        $entities = $this->createTranslatableHydrator()->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, $rows, $root, $context);
        static::assertCount(2, $entities);
        foreach (array_values($entities->getElements()) as $index => $entity) {
            static::assertSame($current, $entity->get('name'));
            static::assertSame(['first', 'second'][$index], $entity->getTranslation('name'));
        }
    }

    /**
     * @return iterable<string, array{non-empty-list<non-empty-string>, string, string|null, bool}>
     */
    public static function translationAccessorsProvider(): iterable
    {
        yield 'system language' => [[Defaults::LANGUAGE_SYSTEM], 'test', 'current', false];
        yield 'current language before system fallback' => [[str_repeat('1', 32), Defaults::LANGUAGE_SYSTEM], 'test', 'current', false];
        yield 'third language is the current override' => [[str_repeat('1', 32), str_repeat('2', 32), Defaults::LANGUAGE_SYSTEM], 'test', 'current', false];
        yield 'missing current language keeps resolved fallback' => [[str_repeat('1', 32), Defaults::LANGUAGE_SYSTEM], 'test', null, false];
        yield 'nested root with inheritance enabled' => [[str_repeat('1', 32), Defaults::LANGUAGE_SYSTEM], 'product.manufacturer', 'current', true];
        yield 'zero string remains present' => [[Defaults::LANGUAGE_SYSTEM], 'test', '0', true];
        yield 'empty string remains present' => [[Defaults::LANGUAGE_SYSTEM], 'test', '', false];
    }

    public function testCachedCustomFieldMetadataIsNotSharedBetweenDefinitionInstances(): void
    {
        $otherRegistry = new StaticDefinitionInstanceRegistry(
            [CustomFieldTestDefinition::class, CustomFieldTestTranslationDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $container = new ContainerBuilder();
        $hydrator = new CachedCustomFieldsTestHydrator($container);
        $container->set(EntityHydrator::class, $hydrator);

        foreach ([$this->definitionInstanceRegistry, $otherRegistry] as $index => $registry) {
            $definition = $registry->get(CustomFieldTestDefinition::class);
            $translationDefinition = $definition->getTranslationDefinition();
            static::assertNotNull($translationDefinition);
            $default = 'default-' . $index;
            $field = $this->createCustomFieldWithDefault($default);
            $translationDefinition->getFields()->addNewField($field);

            $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
                'test.id' => Uuid::randomBytes(),
                'test.customTranslated' => null,
            ]], 'test', $this->createContext(inheritance: false));
            $entity = $entities->first();
            static::assertNotNull($entity);
            static::assertSame(['custom_test_text' => $default], $entity->get('customTranslated'));
            static::assertSame([], $entity->getTranslation('customTranslated'));
        }
    }

    public function testCustomFieldsStillResolveWhenTheTranslatedFieldCacheIsEmpty(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new CachedCustomFieldsTestHydrator($container, emptyTranslatedFields: true);
        $container->set(EntityHydrator::class, $hydrator);
        $definition = $this->definitionInstanceRegistry->get(CustomFieldTestDefinition::class);
        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => Uuid::randomBytes(),
            'test.customTranslated' => '{"custom_test_text":"fallback"}',
            'test.translation.customTranslated' => '{"custom_test_text":"fallback"}',
        ]], 'test', $this->createContext(inheritance: false));

        $entity = $entities->first();
        static::assertNotNull($entity);
        static::assertNull($entity->get('customTranslated'));
        static::assertSame(['custom_test_text' => 'fallback'], $entity->getTranslation('customTranslated'));
    }

    public function testDedicatedCustomFieldHandlingKeepsOtherTranslationsAndFallbacks(): void
    {
        $definition = $this->definitionInstanceRegistry->get(CustomFieldTestDefinition::class);
        $definition->getFields()->addNewField(new TranslatedField('name'));
        $translationDefinition = $definition->getTranslationDefinition();
        static::assertNotNull($translationDefinition);
        $translationDefinition->getFields()->addNewField(new StringField('name', 'name'));
        $container = new ContainerBuilder();
        $hydrator = new SinglePassCustomFieldsTestHydrator($container);
        $container->set(EntityHydrator::class, $hydrator);
        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => Uuid::randomBytes(),
            'test.name' => 'resolved name',
            'test.translation.override_1.name' => 'raw name',
            'test.customTranslated' => null,
            'test.translation.customTranslated' => '{"custom_test_text":"fallback"}',
        ]], 'test', $this->createContext(inheritance: false));

        $entity = $entities->first();
        static::assertNotNull($entity);
        static::assertSame('raw name', $entity->get('name'));
        static::assertSame('resolved name', $entity->getTranslation('name'));
        static::assertNull($entity->get('customTranslated'));
        static::assertSame(['custom_test_text' => 'fallback'], $entity->getTranslation('customTranslated'));
        static::assertSame(['customTranslated', 'name'], array_keys($entity->getTranslated()));
    }

    #[TestDox('Translated fields are resolved per definition instance, not per entity name')]
    public function testTranslatedFieldsAreNotSharedBetweenDefinitionInstances(): void
    {
        $id = Uuid::randomBytes();
        $rows = [
            [
                'test.id' => $id,
                'test.name' => '12.5',
                'test.translation.name' => '12.5',
            ],
        ];

        // prime the hydrator with a definition instance that types "name" as a string
        $stringDefinition = $this->definitionInstanceRegistry->get(TranslatableTestDefinition::class);
        $structs = $this->createTranslatableHydrator()
            ->hydrate(new EntityCollection(), $stringDefinition->getEntityClass(), $stringDefinition, $rows, 'test', Context::createDefaultContext());
        $first = $structs->first();
        static::assertNotNull($first);
        static::assertSame('12.5', $first->getTranslation('name'));

        // a second registry compiles its own definition instances for the same entity name,
        // typing "name" as a float (mirrors a rebooted test kernel with changed custom fields)
        $floatRegistry = new StaticDefinitionInstanceRegistry(
            [
                TranslatableFloatTestDefinition::class,
                TranslatableFloatTestTranslationDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $floatDefinition = $floatRegistry->get(TranslatableFloatTestDefinition::class);

        $structs = $this->createTranslatableHydrator()
            ->hydrate(new EntityCollection(), $floatDefinition->getEntityClass(), $floatDefinition, $rows, 'test', Context::createDefaultContext());
        $first = $structs->first();
        static::assertNotNull($first);
        static::assertSame(12.5, $first->getTranslation('name'));
    }

    #[TestDox('A repeated translated-field lookup for the same definition instance is served from the cache')]
    public function testRepeatedTranslatedFieldLookupIsServedFromTheCache(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [
                TranslatableFloatTestDefinition::class,
                TranslatableFloatTestTranslationDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(TranslatableFloatTestDefinition::class);
        $hydrator = new ExposedTranslatableTestHydrator(new ContainerBuilder());

        $firstLookup = $hydrator->exposeTranslatedFields($definition, $definition->getTranslatedFields());

        // the field list of a later lookup is ignored; actually resolving this one would throw
        $secondLookup = $hydrator->exposeTranslatedFields($definition, [new TranslatedField('unknown')]);

        static::assertSame($firstLookup, $secondLookup);
        static::assertArrayHasKey('name', $firstLookup);
    }

    public function testCustomFieldHydrationWithoutTranslationWithoutInheritance(): void
    {
        $definition = $this->definitionInstanceRegistry->get(CustomFieldPlainTestDefinition::class);

        $id = Uuid::randomBytes();

        $rows = [
            [
                'test.id' => $id,
                'test.name' => 'example',
                'test.customFields' => '{"custom_test_text": "Example", "custom_test_check": null}',
            ],
        ];

        $structs = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, $rows, 'test', Context::createDefaultContext());
        static::assertCount(1, $structs);

        $first = $structs->first();
        static::assertNotNull($first);
        $customFields = $first->get('customFields');

        static::assertIsArray($customFields);
        static::assertCount(2, $customFields);
        static::assertSame('Example', $customFields['custom_test_text']);
        static::assertNull($customFields['custom_test_check']);
    }

    /**
     * @param array<string, string|null> $translations
     * @param array<string, string|null>|null $expectedRaw
     * @param array<string, string> $expectedTranslated
     */
    #[DataProvider('emptyTranslatedCustomFieldsProvider')]
    public function testEmptyTranslatedCustomFieldsPreserveNullAndFallbacks(bool $inheritance, array $translations, ?array $expectedRaw, array $expectedTranslated): void
    {
        $definition = $this->definitionInstanceRegistry->get(CustomFieldTestDefinition::class);
        $rows = [[
            'test.id' => Uuid::randomBytes(),
            'test.customTranslated' => null,
            ...$translations,
        ]];

        $entities = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, $rows, 'test', $this->createContext(inheritance: $inheritance));
        $entity = $entities->first();
        static::assertNotNull($entity);
        static::assertSame($expectedRaw, $entity->get('customTranslated'));
        static::assertSame($expectedTranslated, $entity->getTranslation('customTranslated'));
    }

    /**
     * @return iterable<string, array{bool, array<string, string|null>, array<string, string|null>|null, array<string, string>}>
     */
    public static function emptyTranslatedCustomFieldsProvider(): iterable
    {
        yield 'missing translations preserve raw null' => [false, [], null, []];
        yield 'SQL null translations preserve raw null' => [false, [
            'test.translation.override_1.customTranslated' => null,
            'test.translation.customTranslated' => null,
        ], null, []];
        yield 'missing inherited translations resolve to empty arrays' => [true, [], [], []];
        yield 'empty current object resolves to empty arrays' => [false, [
            'test.translation.override_1.customTranslated' => '{}',
        ], [], []];
        yield 'empty current array resolves to empty arrays' => [false, [
            'test.translation.override_1.customTranslated' => '[]',
        ], [], []];
        yield 'null current language uses populated fallback' => [false, [
            'test.translation.customTranslated' => '{"custom_test_text":"fallback"}',
        ], null, ['custom_test_text' => 'fallback']];
        yield 'empty current object uses populated fallback' => [false, [
            'test.translation.override_1.customTranslated' => '{}',
            'test.translation.customTranslated' => '{"custom_test_text":"fallback"}',
        ], [], ['custom_test_text' => 'fallback']];
        yield 'null current key does not mask fallback' => [false, [
            'test.translation.override_1.customTranslated' => '{"custom_test_text":null}',
            'test.translation.customTranslated' => '{"custom_test_text":"fallback"}',
        ], ['custom_test_text' => null], ['custom_test_text' => 'fallback']];
        yield 'parent current language fills empty child' => [true, [
            'test.parent.translation.override_1.customTranslated' => '{"custom_test_text":"parent"}',
        ], ['custom_test_text' => 'parent'], ['custom_test_text' => 'parent']];
        yield 'fallback does not populate inherited raw current language' => [true, [
            'test.translation.customTranslated' => '{"custom_test_text":"fallback"}',
        ], [], ['custom_test_text' => 'fallback']];
        yield 'parent fallback remains available' => [true, [
            'test.parent.translation.customTranslated' => '{"custom_test_text":"parent fallback"}',
        ], [], ['custom_test_text' => 'parent fallback']];
    }

    /**
     * @param array<string, string> $expectedRaw
     */
    #[DataProvider('customFieldDefaultsProvider')]
    public function testNullTranslationsPreserveDefaults(bool $inheritance, array $expectedRaw): void
    {
        $definition = $this->definitionInstanceRegistry->get(CustomFieldTestDefinition::class);
        $translationDefinition = $definition->getTranslationDefinition();
        static::assertNotNull($translationDefinition);
        $field = $this->createCustomFieldWithDefault('default');
        $field->compile($this->definitionInstanceRegistry);
        $translationDefinition->getFields()->set('customTranslated', $field);

        $entities = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => Uuid::randomBytes(),
            'test.customTranslated' => null,
        ]], 'test', $this->createContext(inheritance: $inheritance));

        $entity = $entities->first();
        static::assertNotNull($entity);
        static::assertSame($expectedRaw, $entity->get('customTranslated'));
        static::assertSame([], $entity->getTranslation('customTranslated'));
    }

    /**
     * @return iterable<string, array{bool, array<string, string>}>
     */
    public static function customFieldDefaultsProvider(): iterable
    {
        yield 'raw null uses default without inheritance' => [false, ['custom_test_text' => 'default']];
        yield 'inherited empty merge preserves the ArrayEntity default' => [true, ['custom_test_text' => 'default']];
    }

    public function testCustomFieldHydrationWithTranslationWithInheritance(): void
    {
        $definition = $this->definitionInstanceRegistry->get(CustomFieldTestDefinition::class);

        $id = Uuid::randomBytes();
        $context = $this->createContext();

        $rows = [
            [
                'test.id' => $id,
                'test.name' => 'example',
                'test.customTranslated' => '{"custom_test_text": null, "custom_test_check": "0"}',
                'test.translation.customTranslated' => '{"custom_test_text": null, "custom_test_check": "0"}',
                'test.translation.override_1.customTranslated' => '{"custom_test_text": null, "custom_test_check": null}',
                'test.parent.translation.customTranslated' => '{"custom_test_text": "PARENT DEUTSCH"}',
                'test.parent.translation.override_1.customTranslated' => '{"custom_test_text": "PARENT ENGLISH", "custom_test_check": "1"}',
            ],
        ];

        $structs = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, $rows, 'test', $context);
        static::assertCount(1, $structs);

        $first = $structs->first();
        static::assertNotNull($first);
        $customFields = $first->getTranslation('customTranslated');
        static::assertSame('PARENT ENGLISH', $customFields['custom_test_text']);
        static::assertSame('1', $customFields['custom_test_check']);

        $rows = [
            [
                'test.id' => $id,
                'test.name' => 'example',
                'test.customTranslated' => '{"custom_test_text": null, "custom_test_check": null}',
                'test.translation.customTranslated' => '{"custom_test_text": null, "custom_test_check": null}',
                'test.translation.override_1.customTranslated' => '{"custom_test_text": null, "custom_test_check": null}',
                'test.parent.translation.customTranslated' => '{"custom_test_text": "PARENT DEUTSCH"}',
                'test.parent.translation.override_1.customTranslated' => '{"custom_test_text": "PARENT ENGLISH", "custom_test_check": "1"}',
            ],
        ];

        $structs = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, $rows, 'test', $context);
        $first = $structs->first();
        static::assertNotNull($first);

        $customFields = $first->getTranslation('customTranslated');
        static::assertSame('PARENT ENGLISH', $customFields['custom_test_text']);
        static::assertSame('1', $customFields['custom_test_check']);

        $rows = [
            [
                'test.id' => $id,
                'test.name' => 'example',
                'test.customTranslated' => '{"custom_test_text": null, "custom_test_check": null}',
                'test.translation.customTranslated' => '{"custom_test_text": null, "custom_test_check": null}',
                'test.translation.override_1.customTranslated' => '{"custom_test_text": null, "custom_test_check": null}',
                'test.parent.translation.customTranslated' => '{"custom_test_text": null}',
                'test.parent.translation.override_1.customTranslated' => '{"custom_test_text": "PARENT ENGLISH", "custom_test_check": "0"}',
            ],
        ];

        $structs = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, $rows, 'test', $context);
        $first = $structs->first();
        static::assertNotNull($first);

        $customFields = $first->getTranslation('customTranslated');
        static::assertSame('PARENT ENGLISH', $customFields['custom_test_text']);
        static::assertSame('0', $customFields['custom_test_check']);

        $context = $this->createContext(true, [Uuid::randomHex()]);
        $rows = [
            [
                'test.id' => $id,
                'test.name' => 'example',
                'test.customTranslated' => '{}',
                'test.translation.customTranslated' => '{"custom_test_inheritance": "CHILD ENGLISH"}',
                'test.translation.override_1.customTranslated' => '{"custom_test_inheritance": "CHILD GERMAN"}',
                'test.translation.override_2.customTranslated' => '{"custom_test_inheritance": "CHILD SWISS"}',
                'test.parent.translation.customTranslated' => '{"custom_test_text": "PARENT ENGLISH", "custom_test_inheritance": "PARENT ENGLISH"}',
                'test.parent.translation.override_1.customTranslated' => '{"custom_test_check": "0", "custom_test_inheritance": "PARENT GERMAN"}',
                'test.parent.translation.override_2.customTranslated' => '{"custom_test_inheritance": "PARENT SWISS"}',
            ],
        ];

        $structs = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, $rows, 'test', $context);
        $first = $structs->first();
        static::assertNotNull($first);

        $customFields = $first->get('customTranslated');
        $translated = $first->getTranslation('customTranslated');
        static::assertArrayNotHasKey('custom_test_text', $customFields);
        static::assertSame('PARENT ENGLISH', $translated['custom_test_text']);
        static::assertSame('CHILD SWISS', $customFields['custom_test_inheritance']);
        static::assertSame('CHILD SWISS', $translated['custom_test_inheritance']);
        static::assertArrayNotHasKey('custom_test_check', $customFields);
        static::assertSame('0', $translated['custom_test_check']);
    }

    public function testCustomFieldHydrationWithTranslationWithoutInheritance(): void
    {
        $definition = $this->definitionInstanceRegistry->get(CustomFieldTestDefinition::class);

        $id = Uuid::randomBytes();
        $context = $this->createContext(false);

        $rows = [
            [
                'test.id' => $id,
                'test.name' => 'example',
                'test.customTranslated' => '{"custom_test_text": null, "custom_test_check": "1"}',
                'test.translation.customTranslated' => '{"custom_test_text": null, "custom_test_check": "1"}',
                'test.translation.override_1.customTranslated' => '{"custom_test_text": "Example", "custom_test_check": null}',
            ],
        ];

        $structs = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, $rows, 'test', $context);
        static::assertCount(1, $structs);

        $first = $structs->first();
        static::assertNotNull($first);
        $customFields = $first->get('customTranslated');
        static::assertSame('Example', $customFields['custom_test_text']);
        static::assertNull($customFields['custom_test_check']);
    }

    public function testCustomFieldHydrationWithoutTranslationWithInheritance(): void
    {
        $definition = $this->definitionInstanceRegistry->get(CustomFieldTestDefinition::class);

        $id = Uuid::randomBytes();
        $context = $this->createContext();

        $rows = [
            [
                'test.id' => $id,
                'test.name' => 'example',
                'test.custom' => '{"custom_test_text": null, "custom_test_check": null}',
                'test.custom.inherited' => '{"custom_test_text": "PARENT", "custom_test_check": "0"}',
            ],
        ];

        $structs = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, $rows, 'test', $context);
        static::assertCount(1, $structs);

        $first = $structs->first();
        static::assertNotNull($first);
        $customFields = $first->get('custom');

        static::assertSame('PARENT', $customFields['custom_test_text']);
        static::assertSame('0', $customFields['custom_test_check']);

        $rows = [
            [
                'test.id' => $id,
                'test.name' => 'example',
                'test.custom' => '{"custom_test_text": null, "custom_test_check": "1"}',
            ],
        ];

        $structs = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, $rows, 'test', $context);
        static::assertCount(1, $structs);

        $first = $structs->first();
        static::assertNotNull($first);
        $customFields = $first->get('custom');

        static::assertNull($customFields['custom_test_text']);
        static::assertSame('1', $customFields['custom_test_check']);
    }

    public function testSingleEntityDependencyWithDifferentlyLoadedAssociations(): void
    {
        $definition = $this->definitionInstanceRegistry->get(SingleEntityDependencyTestRootDefinition::class);

        $pickupPointId = Uuid::randomBytes();
        $warehouseId = Uuid::randomBytes();
        $zipcodeId = Uuid::randomBytes();
        $countryId = Uuid::randomBytes();

        $context = $this->createContext();

        $rowWithoutWarehouseZipcodeHydration = [
            'test.id' => $pickupPointId,
            'test.name' => 'PickupPoint',
            'test.warehouseId' => $warehouseId,
            'test.warehouse.id' => $warehouseId,
            'test.warehouse.name' => 'Warehouse',
            'test.warehouse.zipcodeId' => $zipcodeId,
            'test.zipcodeId' => $zipcodeId,
            'test.zipcode.id' => $zipcodeId,
            'test.zipcode.zipcode' => '00000',
            'test.zipcode.countryId' => $countryId,
            'test.zipcode.country.id' => $countryId,
            'test.zipcode.country.iso' => 'DE',
        ];

        $rowWithWarehouseZipcodeHydration = [
            'test.id' => $pickupPointId,
            'test.name' => 'PickupPoint',
            'test.warehouseId' => $warehouseId,
            'test.warehouse.id' => $warehouseId,
            'test.warehouse.name' => 'Warehouse',
            'test.warehouse.zipcodeId' => $zipcodeId,
            'test.warehouse.zipcode.id' => $zipcodeId,
            'test.warehouse.zipcode.zipcode' => '00000',
            'test.warehouse.zipcode.countryId' => $countryId,
            'test.zipcodeId' => $zipcodeId,
            'test.zipcode.id' => $zipcodeId,
            'test.zipcode.zipcode' => '00000',
            'test.zipcode.countryId' => $countryId,
            'test.zipcode.country.id' => $countryId,
            'test.zipcode.country.iso' => 'DE',
        ];

        $structsWithoutWarehouseZipcodeHydration = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [$rowWithoutWarehouseZipcodeHydration], 'test', $context);
        $first = $structsWithoutWarehouseZipcodeHydration->first();
        static::assertNotNull($first);
        $zipcode = $first->get('zipcode');
        static::assertInstanceOf(ArrayEntity::class, $zipcode);
        $country = $zipcode->get('country');
        static::assertInstanceOf(ArrayEntity::class, $country);
        static::assertSame(Uuid::fromBytesToHex($countryId), $country->get('id'));
        $warehouse = $first->get('warehouse');
        static::assertInstanceOf(ArrayEntity::class, $warehouse);
        static::assertArrayHasKey('zipcode', $warehouse->all());
        static::assertNull($warehouse->all()['zipcode']);

        $structsWithWarehouseZipcodeHydration = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [$rowWithWarehouseZipcodeHydration], 'test', $context);
        $first = $structsWithWarehouseZipcodeHydration->first();
        static::assertNotNull($first);
        $zipcode = $first->get('zipcode');
        static::assertInstanceOf(ArrayEntity::class, $zipcode);
        static::assertNotNull($zipcode->get('country'));
        $warehouse = $first->get('warehouse');
        static::assertInstanceOf(ArrayEntity::class, $warehouse);
        static::assertArrayHasKey('zipcode', $warehouse->all());
        static::assertNotNull($warehouse->all()['zipcode']);
    }

    public function testNotLoadedManyToManyAssociationsAreInitializedWithNullForArrayEntities(): void
    {
        $definition = $this->definitionInstanceRegistry->get(ToManyAssociationDefinition::class);

        $id = Uuid::randomBytes();

        $context = $this->createContext();

        $rowWithoutToManyHydration = [
            'test.id' => $id,
        ];

        $structsWithoutToManyHydration = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [$rowWithoutToManyHydration], 'test', $context);
        $first = $structsWithoutToManyHydration->first();
        static::assertInstanceOf(ArrayEntity::class, $first);
        static::assertSame(Uuid::fromBytesToHex($id), $first->getId());
        static::assertArrayHasKey('toMany', $first->all());
        static::assertNull($first->all()['toMany']);
    }

    private function createCustomFieldWithDefault(string $default): CustomFields
    {
        return new class($default) extends CustomFields {
            public function __construct(private readonly string $defaultValue)
            {
                parent::__construct('custom_translated', 'customTranslated');
            }

            public function getDefault(): array
            {
                return ['custom_test_text' => $this->defaultValue];
            }
        };
    }

    private function createTranslatableHydrator(): TranslatableTestHydrator
    {
        $container = new ContainerBuilder();
        $hydrator = new TranslatableTestHydrator($container);
        $container->set(TranslatableTestHydrator::class, $hydrator);

        return $hydrator;
    }

    /**
     * @param list<non-empty-string> $additionalLanguages
     */
    private function createContext(bool $inheritance = true, array $additionalLanguages = []): Context
    {
        $languageIdChain = array_values(array_filter([Uuid::randomHex(), ...$additionalLanguages, Defaults::LANGUAGE_SYSTEM]));
        static::assertNotCount(0, $languageIdChain);

        return new Context(
            new SystemSource(),
            [],
            Defaults::CURRENCY,
            $languageIdChain,
            Defaults::LIVE_VERSION,
            1.0,
            $inheritance
        );
    }
}

/**
 * @internal
 */
class CustomFieldMergeOverrideTestHydrator extends EntityHydrator
{
    /**
     * @var list<array<string|null>>
     */
    public array $mergeInputs = [];

    protected function assign(EntityDefinition $definition, Entity $entity, string $root, array $row, Context $context): Entity
    {
        $this->customFields($definition, $row, $root, $entity, $definition->getField('customTranslated'), $context);

        return $entity;
    }

    protected function mergeJson(array $jsonStrings): string
    {
        $this->mergeInputs[] = $jsonStrings;

        return '{"fromMergeOverride":true}';
    }
}

/**
 * @internal
 */
class AssociationCacheTestDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return '_test_association_cache';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey()),
            new ManyToOneAssociationField('related', 'related_key', AssociationCacheTargetTestDefinition::class, 'lookup'),
        ]);
    }
}

/**
 * @internal
 */
class AssociationCacheTargetTestDefinition extends EntityDefinition
{
    public function __construct(private readonly string $lookupProperty = 'lookupValue')
    {
    }

    public function getEntityName(): string
    {
        return '_test_association_cache_target';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey()),
            new StringField('lookup', $this->lookupProperty),
        ]);
    }
}

/**
 * @internal
 */
class AssociationPropertyObserverTestHydrator extends EntityHydrator
{
    public int $propertyLookups = 0;

    protected function getManyToOneProperty(AssociationField $field): string
    {
        ++$this->propertyLookups;

        return parent::getManyToOneProperty($field);
    }
}

/**
 * @internal
 */
class FkExtensionFieldTest extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'fk_extension_test';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new ApiAware(), new PrimaryKey()),
            (new StringField('name', 'name'))->addFlags(new ApiAware()),
            (new FkField('normal_fk', 'normalFk', ProductDefinition::class))->addFlags(new ApiAware()),

            (new FkField('extended_fk', 'extendedFk', ProductDefinition::class))->addFlags(new ApiAware(), new Extension()),
        ]);
    }
}

/**
 * @internal
 */
class VersionedReferenceTestDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'versioned_reference_test';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            new FkField('target_id', 'targetId', VersionedTargetTestDefinition::class),
            new ReferenceVersionField(VersionedTargetTestDefinition::class, 'target_version_id'),
            new ManyToOneAssociationField('target', 'target_id', VersionedTargetTestDefinition::class),
        ]);
    }
}

/**
 * @internal
 */
class VersionedTargetTestDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'versioned_target_test';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            new VersionField(),
            new StringField('name', 'name'),
        ]);
    }
}

/**
 * @internal
 */
class SinglePassCustomFieldsTestHydrator extends EntityHydrator
{
    protected function assign(EntityDefinition $definition, Entity $entity, string $root, array $row, Context $context): Entity
    {
        $this->hydrateTranslationsAndExtensions($definition, $entity, $root, $row, $context, ['customTranslated' => true]);

        return $entity;
    }
}

/**
 * @internal
 */
class CachedCustomFieldsTestHydrator extends EntityHydrator
{
    public function __construct(ContainerInterface $container, private readonly bool $emptyTranslatedFields = false)
    {
        parent::__construct($container);
    }

    protected function assign(EntityDefinition $definition, Entity $entity, string $root, array $row, Context $context): Entity
    {
        $this->getTranslatedFields($definition, $this->emptyTranslatedFields ? [] : $definition->getTranslatedFields());

        return parent::assign($definition, $entity, $root, $row, $context);
    }
}

/**
 * @internal
 */
class ExposedTranslatableTestHydrator extends TranslatableTestHydrator
{
    /**
     * @param array<Field> $fields
     *
     * @return array<string, Field>
     */
    public function exposeTranslatedFields(EntityDefinition $definition, array $fields): array
    {
        return $this->getTranslatedFields($definition, $fields);
    }
}

/**
 * @internal
 */
class TranslatableFloatTestDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return TranslatableTestDefinition::ENTITY_NAME;
    }

    public function getHydratorClass(): string
    {
        return TranslatableTestHydrator::class;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new ApiAware(), new PrimaryKey()),

            (new TranslatedField('name'))->addFlags(new ApiAware()),

            (new TranslationsAssociationField(TranslatableFloatTestTranslationDefinition::class, 'translatable_test_id'))->addFlags(new Required()),
        ]);
    }
}

/**
 * @internal
 */
class TranslatableFloatTestTranslationDefinition extends EntityTranslationDefinition
{
    public function getEntityName(): string
    {
        return TranslatableTestTranslationDefinition::ENTITY_NAME;
    }

    protected function getParentDefinitionClass(): string
    {
        return TranslatableFloatTestDefinition::class;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new FloatField('name', 'name'))->addFlags(new ApiAware(), new Required()),
        ]);
    }
}
