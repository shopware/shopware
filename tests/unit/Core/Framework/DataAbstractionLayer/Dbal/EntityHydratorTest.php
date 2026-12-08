<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Dbal;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductOption\ProductOptionDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityHydrator;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityReader;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\FieldAccessorBuilder\DefaultFieldAccessorBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityTranslationDefinition;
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
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslationsAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\FkFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\IdFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\ReferenceVersionFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\VersionFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\Version\VersionDefinition;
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
use Symfony\Component\Validator\Validation;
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

    /**
     * @param class-string<EntityDefinition> $definitionClass
     * @param array<string, string> $storageNames
     */
    #[DataProvider('versionedIdentifierDefinitions')]
    public function testPrimaryKeysExcludeVersionsAndEncodeTheContextVersion(string $definitionClass, array $storageNames, string $versionStorage): void
    {
        $definition = $this->createVersionedIdentifierRegistry()->get($definitionClass);
        $context = Context::createDefaultContext()->createWithVersionId(Uuid::randomHex());
        $primaryKey = $row = $expected = [];
        foreach ($storageNames as $property => $storage) {
            $primaryKey[$property] = Uuid::randomHex();
            $row['test.' . $property] = $expected[$storage] = Uuid::fromHexToBytes($primaryKey[$property]);
        }
        $expected[$versionStorage] = Uuid::fromHexToBytes($context->getVersionId());

        static::assertSame($primaryKey, EntityHydrator::buildUniqueIdentifier($definition, $row, 'test'));

        $encoded = EntityHydrator::encodePrimaryKey($definition, $primaryKey, $context);
        ksort($expected);
        ksort($encoded);
        static::assertSame($expected, $encoded);
    }

    /**
     * @return iterable<string, array{class-string<EntityDefinition>, array<string, string>, string}>
     */
    public static function versionedIdentifierDefinitions(): iterable
    {
        yield 'entity version' => [ProductDefinition::class, ['id' => 'id'], 'version_id'];
        yield 'reference version' => [ProductOptionDefinition::class, ['productId' => 'product_id', 'optionId' => 'property_group_option_id'], 'product_version_id'];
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

    private function createVersionedIdentifierRegistry(): DefinitionInstanceRegistry
    {
        $container = new ContainerBuilder();
        $registry = new DefinitionInstanceRegistry($container, [], []);
        foreach ([ProductDefinition::class, ProductOptionDefinition::class, PropertyGroupOptionDefinition::class, VersionDefinition::class] as $definitionClass) {
            $registry->register(new $definitionClass());
        }
        $validator = Validation::createValidator();
        $container->set(IdFieldSerializer::class, new IdFieldSerializer($validator, $registry));
        $container->set(FkFieldSerializer::class, new FkFieldSerializer($validator, $registry));
        $container->set(VersionFieldSerializer::class, new VersionFieldSerializer());
        $container->set(ReferenceVersionFieldSerializer::class, new ReferenceVersionFieldSerializer());
        $container->set(DefaultFieldAccessorBuilder::class, new DefaultFieldAccessorBuilder());

        return $registry;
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
