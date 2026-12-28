<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\OpenApi;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\FieldConstraintResolver;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiDefinitionSchemaBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\FieldEnumProviderInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\_fixtures\DefinitionWithJsonOverride;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\_fixtures\PluginExtensionForJsonOverride;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\_fixtures\SimpleDefinition;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\OpenApi\_fixtures\ComplexDefinition;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\OpenApi\_fixtures\DefinitionWithHiddenRequiredTranslation;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\OpenApi\_fixtures\DefinitionWithHiddenRequiredTranslationTranslation;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\OpenApi\_fixtures\DefinitionWithReadOnlyJsonFields;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\OpenApi\_fixtures\SimpleExtendedDefinition;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(OpenApiDefinitionSchemaBuilder::class)]
class OpenApiDefinitionSchemaBuilderTest extends TestCase
{
    private OpenApiDefinitionSchemaBuilder $schemaBuilder;

    private StaticDefinitionInstanceRegistry $definitionRegistry;

    protected function setUp(): void
    {
        $this->schemaBuilder = new OpenApiDefinitionSchemaBuilder();
        $this->definitionRegistry = new StaticDefinitionInstanceRegistry(
            [
                SimpleDefinition::class,
                ComplexDefinition::class,
                SimpleExtendedDefinition::class,
                DefinitionWithJsonOverride::class,
                DefinitionWithHiddenRequiredTranslation::class,
                DefinitionWithHiddenRequiredTranslationTranslation::class,
                DefinitionWithReadOnlyJsonFields::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
    }

    public function testEntityNameConversion(): void
    {
        $schema = $this->schemaBuilder->getSchemaByDefinition(
            $this->definitionRegistry->get(SimpleDefinition::class),
            '/simple',
            false
        );
        static::assertArrayHasKey('Simple', $schema);
        static::assertArrayHasKey('SimpleJsonApi', $schema);
    }

    public function testAssociationSchemas(): void
    {
        $schema = $this->schemaBuilder->getSchemaByDefinition(
            $this->definitionRegistry->get(ComplexDefinition::class),
            '/complex',
            false
        );
        static::assertArrayHasKey('Complex', $schema);
        static::assertArrayHasKey('ComplexJsonApi', $schema);
    }

    public function testRequiredAssociationIsOnlyRequiredInFlatSchema(): void
    {
        $schema = $this->schemaBuilder->getSchemaByDefinition(
            $this->definitionRegistry->get(ComplexDefinition::class),
            '/complex',
            false
        );
        $flatSchema = json_decode($schema['Complex']->toJson(), true, flags: \JSON_THROW_ON_ERROR);
        $jsonApiSchema = json_decode($schema['ComplexJsonApi']->toJson(), true, flags: \JSON_THROW_ON_ERROR);

        static::assertContains('idField', $flatSchema['required']);
        static::assertContains('simpleManys', $flatSchema['required']);
        static::assertContains('idField', $jsonApiSchema['allOf'][1]['required']);
        static::assertNotContains('simpleManys', $jsonApiSchema['allOf'][1]['required']);
    }

    public function testRequiredFieldsAreLimitedToGeneratedProperties(): void
    {
        $schema = $this->schemaBuilder->getSchemaByDefinition(
            $this->definitionRegistry->get(DefinitionWithHiddenRequiredTranslation::class),
            '/definition-with-hidden-required-translation',
            true
        );

        $flatSchema = json_decode($schema['DefinitionWithHiddenRequiredTranslation']->toJson(), true, flags: \JSON_THROW_ON_ERROR);
        $jsonApiSchema = json_decode($schema['DefinitionWithHiddenRequiredTranslationJsonApi']->toJson(), true, flags: \JSON_THROW_ON_ERROR);

        static::assertSame(['id', 'visible'], $flatSchema['required']);
        static::assertSame(['id', 'visible'], $jsonApiSchema['allOf'][1]['required']);
        static::assertArrayNotHasKey('hiddenTranslated', $flatSchema['properties']);
        static::assertArrayNotHasKey('hiddenTranslated', $jsonApiSchema['allOf'][1]['properties']);
    }

    public function testTypeConversion(): void
    {
        $schema = $this->schemaBuilder->getSchemaByDefinition(
            $this->definitionRegistry->get(SimpleDefinition::class),
            '/simple',
            false
        );
        $properties = json_decode($schema['Simple']->toJson(), true, flags: \JSON_THROW_ON_ERROR)['properties'];
        static::assertArrayHasKey('id', $properties);
        static::assertArrayHasKey('type', $properties['id']);
        static::assertSame('string', $properties['id']['type']);
        static::assertArrayHasKey('pattern', $properties['id']);
        static::assertSame('^[0-9a-f]{32}$', $properties['id']['pattern']);
        static::assertArrayHasKey('stringField', $properties);
        static::assertArrayHasKey('type', $properties['stringField']);
        static::assertSame('string', $properties['stringField']['type']);
        static::assertArrayHasKey('intField', $properties);
        static::assertArrayHasKey('type', $properties['intField']);
        static::assertSame('integer', $properties['intField']['type']);
        static::assertArrayHasKey('format', $properties['intField']);
        static::assertSame('int64', $properties['intField']['format']);
        static::assertArrayHasKey('floatField', $properties);
        static::assertArrayHasKey('type', $properties['floatField']);
        static::assertSame('number', $properties['floatField']['type']);
        static::assertArrayHasKey('format', $properties['floatField']);
        static::assertSame('float', $properties['floatField']['format']);
        static::assertArrayHasKey('boolField', $properties);
        static::assertArrayHasKey('type', $properties['boolField']);
        static::assertSame('boolean', $properties['boolField']['type']);
        static::assertArrayHasKey('childCount', $properties);
        static::assertArrayHasKey('type', $properties['childCount']);
        static::assertSame('integer', $properties['childCount']['type']);
        static::assertArrayHasKey('format', $properties['childCount']);
        static::assertSame('int64', $properties['childCount']['format']);
    }

    public function testFlagConversion(): void
    {
        $schema = $this->schemaBuilder->getSchemaByDefinition(
            $this->definitionRegistry->get(SimpleDefinition::class),
            '/simple',
            false
        );
        $properties = json_decode($schema['Simple']->toJson(), true, flags: \JSON_THROW_ON_ERROR)['properties'];

        static::assertArrayHasKey('requiredField', $properties);
        static::assertArrayHasKey('readOnlyField', $properties);
        static::assertArrayHasKey('readOnly', $properties['readOnlyField']);
        static::assertTrue($properties['readOnlyField']['readOnly']);
        static::assertArrayHasKey('runtimeField', $properties);
        static::assertSame('Runtime field, cannot be used as part of the criteria.', $properties['runtimeField']['description']);
    }

    public function testEnumProviderValuesBecomeTheEnumOfTheProperty(): void
    {
        $enumProvider = static::createStub(FieldEnumProviderInterface::class);
        $enumProvider->method('isSupported')->willReturnCallback(
            static fn (string $entity, string $fieldName): bool => $entity === SimpleDefinition::ENTITY_NAME && $fieldName === 'stringField'
        );
        $enumProvider->method('getChoices')->willReturn(['first', 'second']);

        $schema = (new OpenApiDefinitionSchemaBuilder(new FieldConstraintResolver([$enumProvider])))->getSchemaByDefinition(
            $this->definitionRegistry->get(SimpleDefinition::class),
            '/simple',
            false
        );
        $properties = json_decode($schema['Simple']->toJson(), true, flags: \JSON_THROW_ON_ERROR)['properties'];

        static::assertSame(['first', 'second'], $properties['stringField']['enum']);
        static::assertArrayNotHasKey('enum', $properties['intField']);
    }

    public function testHasApiFields(): void
    {
        $simple = $this->definitionRegistry->get(SimpleDefinition::class);
        $adminOnly = new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'admin_only';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([(new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required())]);
            }

            protected function defaultFields(): array
            {
                return [];
            }
        };
        $adminOnly->compile(static::createStub(DefinitionInstanceRegistry::class));

        static::assertTrue($this->schemaBuilder->hasApiFields($simple, false));
        static::assertTrue($this->schemaBuilder->hasApiFields($simple, true));
        // A field without an ApiAware flag is exposed to the Admin API only.
        static::assertTrue($this->schemaBuilder->hasApiFields($adminOnly, false));
        static::assertFalse($this->schemaBuilder->hasApiFields($adminOnly, true));
    }

    public function testComputedAndRuntimeJsonFieldsAreReadOnly(): void
    {
        $schema = $this->schemaBuilder->getSchemaByDefinition(
            $this->definitionRegistry->get(DefinitionWithReadOnlyJsonFields::class),
            '/definition-with-read-only-json-fields',
            false
        );
        $properties = json_decode($schema['DefinitionWithReadOnlyJsonFields']->toJson(), true, flags: \JSON_THROW_ON_ERROR)['properties'];

        static::assertArrayNotHasKey('readOnly', $properties['writableJson']);
        static::assertTrue($properties['computedJson']['readOnly']);
        static::assertTrue($properties['runtimeList']['readOnly']);
    }

    public function testExtensionConversion(): void
    {
        $schema = $this->schemaBuilder->getSchemaByDefinition(
            $this->definitionRegistry->get(SimpleExtendedDefinition::class),
            '/simple-extended',
            false
        );
        $properties = json_decode($schema['SimpleExtended']->toJson(), true, flags: \JSON_THROW_ON_ERROR)['properties'];

        static::assertArrayHasKey('extensions', $properties);
        static::assertArrayHasKey('properties', $properties['extensions']);
        static::assertArrayHasKey('extendedJsonField', $properties['extensions']['properties']);
        static::assertTrue($properties['extensions']['properties']['computedExtension']['readOnly']);
        static::assertArrayNotHasKey('readOnly', $properties['extensions']['properties']['extendedJsonField']);
    }

    public function testExtensionSchemaDoesNotGenerateBaseDefinitionFields(): void
    {
        $definition = $this->definitionRegistry->get(DefinitionWithJsonOverride::class);
        $extension = new PluginExtensionForJsonOverride();
        $definition->addExtension($extension);

        try {
            $fullSchema = $this->schemaBuilder->getSchemaByDefinition($definition, '/json-override-entity', true);
            $schema = $this->schemaBuilder->getExtensionSchemaByDefinition($definition, '/json-override-entity', true);
            $fullProperties = json_decode($fullSchema['JsonOverrideEntity']->toJson(), true, flags: \JSON_THROW_ON_ERROR)['properties'];
            $properties = json_decode($schema['JsonOverrideEntity']->toJson(), true, flags: \JSON_THROW_ON_ERROR)['properties'];

            static::assertSame(['extensions'], array_keys($properties));
            static::assertSame($fullProperties['extensions'], $properties['extensions']);
            static::assertSame('object', $properties['extensions']['type']);
            static::assertSame('object', $properties['extensions']['properties']['pluginEntities']['type']);
            static::assertSame('string', $properties['extensions']['properties']['pluginLabel']['type']);
            static::assertSame('boolean', $properties['extensions']['properties']['pluginActive']['type']);
        } finally {
            $definition->removeExtension($extension);
        }
    }

    public function testAssociationDescriptions(): void
    {
        $schema = $this->schemaBuilder->getSchemaByDefinition(
            $this->definitionRegistry->get(ComplexDefinition::class),
            '/complex',
            false
        );

        $properties = json_decode($schema['Complex']->toJson(), true, flags: \JSON_THROW_ON_ERROR)['properties'];

        // Test ManyToOne association description
        static::assertArrayHasKey('simpleTo', $properties);
        static::assertArrayHasKey('description', $properties['simpleTo']);
        static::assertSame('A reference to a simple entity', $properties['simpleTo']['description']);

        // Test OneToMany association description
        static::assertArrayHasKey('simpleManys', $properties);
        static::assertArrayHasKey('description', $properties['simpleManys']);
        static::assertSame('Multiple simple entities', $properties['simpleManys']['description']);

        // Test with empty description
        static::assertArrayHasKey('simpleToWithEmptyDescription', $properties);
        static::assertArrayNotHasKey('description', $properties['simpleToWithEmptyDescription']);
    }
}
