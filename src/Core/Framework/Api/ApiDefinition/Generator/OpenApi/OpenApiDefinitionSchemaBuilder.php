<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi;

use OpenApi\Annotations\OpenApi;
use OpenApi\Annotations\Property;
use OpenApi\Annotations\Schema;
use OpenApi\Context as OpenApiContext;
use Shopware\Core\Content\MeasurementSystem\Field\MeasurementUnitsField;
use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\ContentSystem\Layout\Field\RootAssociationListField;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BreadcrumbField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Choice;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Deprecated;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Extension;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\IgnoreInOpenapiSchema;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Runtime;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Since;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FloatField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ListField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\PriceField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\FieldEnumProviderInterface;
use Shopware\Core\Framework\Deprecation\BCChange\BecomesInternal;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;

#[Package('framework')]
#[BecomesInternal(version: 'v6.8.0')]
class OpenApiDefinitionSchemaBuilder
{
    private readonly CamelCaseToSnakeCaseNameConverter $converter;

    /**
     * @internal
     *
     * @param iterable<FieldEnumProviderInterface> $enumProviders
     */
    public function __construct(private readonly iterable $enumProviders = [])
    {
        $this->converter = new CamelCaseToSnakeCaseNameConverter(null, false);
    }

    /**
     * Builds only the dynamic entity-extension contribution for a JSON-owned component.
     *
     * @return array<string, Schema>
     */
    public function getSchemaByDefinition(
        EntityDefinition $definition,
        string $path,
        bool $forSalesChannel,
        bool $onlyFlat = false,
        string $apiType = DefinitionService::TYPE_JSON_API
    ): array {
        $schema = [];
        $attributes = [];
        $requiredProperties = [];
        $requiredAttributes = [];
        $relationships = [];
        $relationshipAttributes = [];

        $schemaName = $this->snakeCaseToCamelCase($definition->getEntityName());
        $uuid = Uuid::fromStringToHex($schemaName);
        $exampleDetailPath = $path . '/' . $uuid;

        $extensions = [];
        $extensionRelationships = [];

        $defaults = $definition->getDefaults();

        foreach ($definition->getFields() as $field) {
            if (!$this->shouldFieldBeIncluded($field, $forSalesChannel)) {
                continue;
            }

            if ($field->is(Extension::class)) {
                $extensions[] = $field;

                continue;
            }

            $isRequired = (
                $field->is(Required::class)
                && !$field instanceof VersionField
                && !$field instanceof ReferenceVersionField
                && !$field instanceof CreatedAtField
                && !$field instanceof UpdatedAtField
                && !\array_key_exists($field->getPropertyName(), $defaults)
            );

            if ($isRequired) {
                $requiredProperties[] = $field->getPropertyName();
            }

            if ($field instanceof ManyToOneAssociationField || $field instanceof OneToOneAssociationField) {
                $relationships[] = $this->createToOneLinkage($field, $exampleDetailPath);
                $relationshipAttributes[] = $this->createRelationShipProperty($field);

                continue;
            }

            if ($field instanceof AssociationField) {
                $relationships[] = $this->createToManyLinkage($field, $exampleDetailPath);
                $relationshipAttributes[] = $this->createRelationShipProperty($field);

                continue;
            }

            if ($field instanceof TranslatedField && $definition->getTranslationDefinition()) {
                $field = $definition->getTranslationDefinition()->getFields()->get($field->getPropertyName());
            }

            if ($field === null) {
                continue;
            }

            if ($isRequired) {
                $requiredAttributes[] = $field->getPropertyName();
            }

            if ($field instanceof JsonField) {
                $attributes[] = $this->resolveJsonField($field);

                continue;
            }

            $attr = $this->getPropertyByField($field);

            $enumValues = [];
            $choice = $field->getFlag(Choice::class);
            if ($choice instanceof Choice) {
                $enumValues = $choice->getChoices();
            }

            foreach ($this->enumProviders as $enumProvider) {
                if (!$enumProvider->isSupported($definition->getEntityName(), $field->getPropertyName())) {
                    continue;
                }

                $enumValues = array_merge($enumValues, $enumProvider->getChoices());
            }

            $enumValues = array_values(array_unique($enumValues, \SORT_REGULAR));

            if ($enumValues !== [] && \in_array($attr->type, ['string', 'integer', 'number', 'boolean'], true)) {
                $attr->enum = $enumValues;
            }

            if (\in_array($field->getPropertyName(), ['createdAt', 'updatedAt'], true) || $this->isWriteProtected($field)) {
                $attr->readOnly = true;
            }

            if ($this->isDeprecated($field)) {
                $attr->deprecated = true;
            }

            $attributes[] = $attr;
        }

        $extensionAttributes = $this->getExtensions($extensions, $exampleDetailPath);
        $extensionFlatAttributes = [];

        if ($extensionAttributes !== []) {
            foreach ($extensions as $extension) {
                if (!isset($extensionAttributes[$extension->getPropertyName()])) {
                    continue;
                }

                if ($extension instanceof AssociationField) {
                    $extensionRelationships[] = $this->createRelationShipProperty($extension);

                    continue;
                }

                $extensionFlatAttributes[] = $extensionAttributes[$extension->getPropertyName()];
            }

            $attributes[] = new Property([
                'property' => 'extensions',
                'type' => 'object',
                'properties' => array_values($extensionAttributes),
            ]);
        }

        if ($definition->getTranslationDefinition()) {
            foreach ($definition->getTranslationDefinition()->getFields() as $field) {
                $propertyName = $field->getPropertyName();
                if (\in_array($propertyName, ['translations', 'id'], true)) {
                    continue;
                }

                if (
                    $field->is(Required::class)
                    && !$field instanceof VersionField
                    && !$field instanceof ReferenceVersionField
                    && !$field instanceof CreatedAtField
                    && !$field instanceof UpdatedAtField
                    && !$field instanceof FkField) {
                    $requiredProperties[] = $propertyName;
                    $requiredAttributes[] = $propertyName;
                }
            }
        }

        $attributes = [...[new Property(['property' => 'id', 'type' => 'string', 'pattern' => '^[0-9a-f]{32}$'])], ...$attributes];
        $requiredAttributes = array_values(array_unique($requiredAttributes));
        $requiredProperties = array_values(array_unique($requiredProperties));

        $since = $definition->since();
        if (!$onlyFlat && $apiType === 'jsonapi') {
            $schema[$schemaName . 'JsonApi'] = new Schema([
                'schema' => $schemaName . 'JsonApi',
                'allOf' => [
                    new Schema(['ref' => '#/components/schemas/resource']),
                    new Schema([
                        'type' => 'object',
                        'properties' => $attributes,
                    ]),
                ],
            ]);

            if ($since !== null && $since !== '') {
                $schema[$schemaName . 'JsonApi']->description = 'Added since version: ' . $since;
            }

            $requiredAttributes = $this->filterRequiredProperties($requiredAttributes, $attributes);

            if ($requiredAttributes !== []) {
                $schema[$schemaName . 'JsonApi']->allOf[1]->required = $requiredAttributes;
            }

            if ($relationships !== []) {
                $schema[$schemaName . 'JsonApi']->allOf[1]->properties[] = new Property([
                    'property' => 'relationships',
                    'type' => 'object',
                    'properties' => $relationships,
                ]);
            }
        }

        foreach ($relationshipAttributes as $relationshipAttribute) {
            $attributes[] = $relationshipAttribute;
        }

        if ($extensionRelationships !== []) {
            $extensionRelationshipsProperty = new Property([
                'property' => 'extensions',
                'type' => 'object',
                'properties' => $extensionFlatAttributes,
            ]);

            foreach ($extensionRelationships as $relationship) {
                $extensionRelationshipsProperty->properties[] = $relationship;
            }

            $attributes[] = $extensionRelationshipsProperty;
        }

        $requiredProperties = $this->filterRequiredProperties($requiredProperties, $attributes);

        // In some entities all fields are hidden, but not the id. This creates unwanted schemas. This removes it again
        if (\count($attributes) === 1 && $attributes[0]->property === 'id') {
            return [];
        }

        $schema[$schemaName] = new Schema([
            'type' => 'object',
            'schema' => $schemaName,
            'properties' => $attributes,
        ]);

        if ($since !== null && $since !== '') {
            $schema[$schemaName]->description = 'Added since version: ' . $since;
        }

        if ($requiredProperties !== []) {
            $schema[$schemaName]->required = $requiredProperties;
        }

        return $schema;
    }

    public function getSchemaName(EntityDefinition $definition): string
    {
        return $this->snakeCaseToCamelCase($definition->getEntityName());
    }

    /**
     * @return array<string, Schema>
     */
    public function getExtensionSchemaByDefinition(EntityDefinition $definition, string $path, bool $forSalesChannel): array
    {
        $schemaName = $this->getSchemaName($definition);
        $exampleDetailPath = $path . '/' . Uuid::fromStringToHex($schemaName);
        $extensions = [];

        foreach ($definition->getFields() as $field) {
            if (!$this->shouldFieldBeIncluded($field, $forSalesChannel) || !$field->is(Extension::class)) {
                continue;
            }

            $extensions[] = $field;
        }

        $extensionAttributes = $this->getExtensions($extensions, $exampleDetailPath);
        $properties = [];

        foreach ($extensions as $extension) {
            if (!isset($extensionAttributes[$extension->getPropertyName()])) {
                continue;
            }

            $properties[] = $extensionAttributes[$extension->getPropertyName()];
        }

        if ($properties === []) {
            return [];
        }

        return [
            $schemaName => new Schema([
                'type' => 'object',
                'schema' => $schemaName,
                'properties' => [
                    new Property([
                        'property' => 'extensions',
                        'type' => 'object',
                        'properties' => $properties,
                    ]),
                ],
            ]),
        ];
    }

    /**
     * @param list<string> $requiredProperties
     * @param list<Property> $properties
     *
     * @return list<string>
     */
    private function filterRequiredProperties(array $requiredProperties, array $properties): array
    {
        $propertyNames = [];

        foreach ($properties as $property) {
            if (!\is_string($property->property)) {
                continue;
            }

            $propertyNames[$property->property] = true;
        }

        return array_values(array_filter(
            $requiredProperties,
            static fn (string $requiredProperty): bool => isset($propertyNames[$requiredProperty])
        ));
    }

    private function snakeCaseToCamelCase(string $input): string
    {
        return $this->converter->denormalize($input);
    }

    private function shouldFieldBeIncluded(Field $field, bool $forSalesChannel): bool
    {
        if ($field->getPropertyName() === 'translations'
            || preg_match('#translations$#Di', $field->getPropertyName())
        ) {
            return false;
        }

        $ignoreOpenApiSchemaFlag = $field->getFlag(IgnoreInOpenapiSchema::class);
        if ($ignoreOpenApiSchemaFlag !== null) {
            return false;
        }

        $flag = $field->getFlag(ApiAware::class);
        if ($flag === null) {
            return false;
        }

        return $flag->isSourceAllowed($forSalesChannel ? SalesChannelApiSource::class : AdminApiSource::class);
    }

    private function createToOneLinkage(ManyToOneAssociationField|OneToOneAssociationField $field, string $basePath): Property
    {
        $property = [
            'type' => 'object',
            'property' => $field->getPropertyName(),
            'properties' => [
                'links' => [
                    'type' => 'object',
                    'properties' => [
                        'related' => [
                            'type' => 'string',
                            'format' => 'uri-reference',
                            'example' => $basePath . '/' . $field->getPropertyName(),
                        ],
                    ],
                ],
                'data' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => [
                            'type' => 'string',
                            'example' => $field->getReferenceDefinition()->getEntityName(),
                        ],
                        'id' => [
                            'type' => 'string',
                            'pattern' => '^[0-9a-f]{32}$',
                            'example' => Uuid::fromStringToHex($field->getPropertyName()),
                        ],
                    ],
                ],
            ],
        ];

        if ($field->getDescription() !== '') {
            $property['description'] = $field->getDescription();
        }

        return new Property($property);
    }

    private function createToManyLinkage(ManyToManyAssociationField|OneToManyAssociationField|AssociationField $field, string $basePath): Property
    {
        $associationEntityName = $field->getReferenceDefinition()->getEntityName();

        if ($field instanceof ManyToManyAssociationField) {
            $associationEntityName = $field->getToManyReferenceDefinition()->getEntityName();
        }

        $property = [
            'type' => 'object',
            'property' => $field->getPropertyName(),
            'properties' => [
                'links' => [
                    'type' => 'object',
                    'properties' => [
                        'related' => [
                            'type' => 'string',
                            'format' => 'uri-reference',
                            'example' => $basePath . '/' . $field->getPropertyName(),
                        ],
                    ],
                ],
                'data' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'type' => [
                                'type' => 'string',
                                'example' => $associationEntityName,
                            ],
                            'id' => [
                                'type' => 'string',
                                'example' => Uuid::fromStringToHex($field->getPropertyName()),
                            ],
                        ],
                    ],
                ],
            ],
        ];

        if ($field->getDescription() !== '') {
            $property['description'] = $field->getDescription();
        }

        return new Property($property);
    }

    /**
     * @param Field[] $extensions
     *
     * @return Property[]
     */
    private function getExtensions(array $extensions, string $path): array
    {
        $attributes = [];
        foreach ($extensions as $field) {
            $property = $field->getPropertyName();

            $schema = null;
            if ($field instanceof OneToManyAssociationField || $field instanceof ManyToManyAssociationField) {
                $schema = $this->createToManyLinkage($field, $path);
            }

            if ($field instanceof ManyToOneAssociationField || $field instanceof OneToOneAssociationField) {
                $schema = $this->createToOneLinkage($field, $path);
            }

            if ($field instanceof JsonField) {
                $schema = $this->resolveJsonField($field);
            }

            if ($schema === null && !$field instanceof AssociationField) {
                $schema = $this->getPropertyByField($field);
            }

            if ($schema === null) {
                continue;
            }

            if ($this->isWriteProtected($field)) {
                $schema->readOnly = true;
            }

            if ($this->isDeprecated($field)) {
                $schema->deprecated = true;
            }

            $attributes[$property] = $schema;
        }

        return $attributes;
    }

    private function resolveJsonField(JsonField $jsonField): Property
    {
        if ($jsonField instanceof RootAssociationListField) {
            $definition = new Property([
                'type' => 'array',
                'property' => $jsonField->getPropertyName(),
                'items' => new Schema(['type' => 'string', 'pattern' => RootAssociationPathRule::SCHEMA_PATTERN]),
            ]);
        } elseif ($jsonField instanceof ListField || $jsonField instanceof BreadcrumbField) {
            $definition = new Property([
                'type' => 'array',
                'property' => $jsonField->getPropertyName(),
                'items' => $this->getPropertyAssociationsByField($jsonField instanceof ListField ? $jsonField->getFieldType() : null),
            ]);
        } elseif ($jsonField instanceof PriceField) {
            $definition = new Property([
                'type' => 'array',
                'property' => $jsonField->getPropertyName(),
                'items' => new Schema(['ref' => '#/components/schemas/Price']),
            ]);
        } elseif ($jsonField instanceof MeasurementUnitsField) {
            $definition = new Property([
                'type' => 'object',
                'property' => $jsonField->getPropertyName(),
                'ref' => '#/components/schemas/MeasurementUnits',
            ]);
        } else {
            $definition = new Property([
                'type' => 'object',
                'property' => $jsonField->getPropertyName(),
            ]);
        }

        $required = [];

        if ($jsonField->getPropertyMapping() !== []) {
            $definition->properties = [];
        }

        foreach ($jsonField->getPropertyMapping() as $field) {
            if ($field instanceof JsonField) {
                $definition->properties[] = $this->resolveJsonField($field);

                continue;
            }

            if ($field->is(Required::class)) {
                $required[] = $field->getPropertyName();
            }

            $definition->properties[] = $this->getPropertyByField($field);
        }

        if ($required !== []) {
            $definition->required = $required;
        }
        if ($this->isWriteProtected($jsonField)) {
            $definition->readOnly = true;
        }

        if ($this->isDeprecated($jsonField)) {
            $definition->deprecated = true;
        }

        return $definition;
    }

    private function getPropertyByField(Field $field): Property
    {
        $fieldClass = $field::class;

        $property = new Property([
            'type' => $this->getType($fieldClass),
            'property' => $field->getPropertyName(),
        ]);

        if (is_a($fieldClass, DateTimeField::class, true)) {
            $property->format = 'date-time';
        }
        if (is_a($fieldClass, FloatField::class, true)) {
            $property->format = 'float';
        }
        if (is_a($fieldClass, IntField::class, true)) {
            $property->format = 'int64';
        }
        if (is_a($fieldClass, IdField::class, true) || is_a($fieldClass, FkField::class, true)) {
            $property->type = 'string';
            $property->pattern = '^[0-9a-f]{32}$';
        }

        $description = [];
        if ($field->getDescription() !== '') {
            $description[] = $field->getDescription();
        }
        $flag = $field->getFlag(Since::class);
        if ($flag instanceof Since) {
            $description[] = \sprintf('Added since version: %s.', $flag->getSince());
        }

        $flag = $field->getFlag(Runtime::class);
        if ($flag instanceof Runtime) {
            $description[] = 'Runtime field, cannot be used as part of the criteria.';
        }

        $description = \implode(' ', $description);
        if ($description !== '') {
            $property->description = $description;
        }

        return $property;
    }

    private function getPropertyAssociationsByField(?string $fieldClass): object
    {
        $property = new \stdClass();
        if ($fieldClass === null) {
            $property->type = 'object';
            $property->additionalProperties = false;

            return $property;
        }

        $property->type = $this->getType($fieldClass);

        if (is_a($fieldClass, DateTimeField::class, true)) {
            $property->format = 'date-time';
        }
        if (is_a($fieldClass, FloatField::class, true)) {
            $property->format = 'float';
        }
        if (is_a($fieldClass, IntField::class, true)) {
            $property->format = 'int64';
        }
        if (is_a($fieldClass, IdField::class, true) || is_a($fieldClass, FkField::class, true)) {
            $property->type = 'string';
            $property->pattern = '^[0-9a-f]{32}$';
        }

        return $property;
    }

    private function getType(string $fieldClass): string
    {
        if (is_a($fieldClass, FloatField::class, true)) {
            return 'number';
        }
        if (is_a($fieldClass, IntField::class, true)) {
            return 'integer';
        }
        if (is_a($fieldClass, BoolField::class, true)) {
            return 'boolean';
        }
        if (is_a($fieldClass, ListField::class, true)) {
            return 'array';
        }
        if (is_a($fieldClass, JsonField::class, true)) {
            return 'object';
        }

        return 'string';
    }

    private function isWriteProtected(Field $field): bool
    {
        $writeProtection = $field->getFlag(WriteProtected::class);

        return $writeProtection && !$writeProtection->isAllowed(Context::USER_SCOPE);
    }

    private function isDeprecated(Field $field): bool
    {
        return $field->getFlag(Deprecated::class) !== null;
    }

    private function createRelationShipProperty(AssociationField $field): Property
    {
        $entity = $field->getReferenceDefinition()->getEntityName();

        if ($field instanceof ManyToManyAssociationField) {
            $entity = $field->getToManyReferenceDefinition()->getEntityName();
        }

        $entityName = $this->snakeCaseToCamelCase($entity);

        $property = [
            'property' => $field->getPropertyName(),
            // Create a context with OpenAPI 3.2.0 to ensure descriptions work with $ref
            '_context' => new OpenApiContext(['version' => OpenApi::VERSION_3_2_0]),
        ];

        if ($field->getDescription() !== '') {
            $property['description'] = $field->getDescription();
        }

        if (!$field instanceof ManyToOneAssociationField && !$field instanceof OneToOneAssociationField) {
            $property['type'] = 'array';
            $property['items'] = new Schema(['ref' => '#/components/schemas/' . $entityName]);

            return new Property($property);
        }

        $property['ref'] = '#/components/schemas/' . $entityName;

        return new Property($property);
    }
}
