<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\OpenApi;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiDefinitionSchemaBuilder;
use Shopware\Core\Framework\ContentSystem\Layout\Field\RootAssociationListField;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\_fixtures\DefinitionWithJsonOverride;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\_fixtures\PluginExtensionForJsonOverride;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\_fixtures\SimpleDefinition;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\OpenApi\_fixtures\ComplexDefinition;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\OpenApi\_fixtures\DefinitionWithHiddenRequiredTranslation;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\OpenApi\_fixtures\DefinitionWithHiddenRequiredTranslationTranslation;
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

    public function testRootAssociationListFieldIsPublishedAsReadOnlyListOfAssociationPaths(): void
    {
        $definition = new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'root_association_holder';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([
                    (new IdField('id', 'id'))->addFlags(new ApiAware(), new PrimaryKey(), new Required()),
                    (new RootAssociationListField('root_associations', 'rootAssociations'))->addFlags(new ApiAware(), new Required(), new WriteProtected()),
                ]);
            }
        };
        new StaticDefinitionInstanceRegistry(
            [$definition],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );

        $schema = $this->schemaBuilder->getSchemaByDefinition($definition, '/root-association-holder', false);
        $flatProperties = json_decode($schema['RootAssociationHolder']->toJson(), true, flags: \JSON_THROW_ON_ERROR)['properties'];
        $jsonApiProperties = json_decode($schema['RootAssociationHolderJsonApi']->toJson(), true, flags: \JSON_THROW_ON_ERROR)['allOf'][1]['properties'];

        $expected = [
            'type' => 'array',
            'items' => ['type' => 'string', 'pattern' => '^[^.]+(\.[^.]+)*$'],
            'readOnly' => true,
        ];
        static::assertSame($expected, $flatProperties['rootAssociations']);
        static::assertSame($expected, $jsonApiProperties['rootAssociations']);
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
