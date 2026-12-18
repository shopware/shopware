<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Api\ApiDefinition\FieldConstraintResolver;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Immutable;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Inherited;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FloatField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\FilterAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;

/**
 * @experimental stableVersion:v6.8.0
 */
#[Package('framework')]
#[McpTool(
    name: 'shopware-entity-schema',
    title: 'Entity Schema',
    annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
    description: 'Get the field and association schema of a Shopware entity definition: field names, types, and associations for building shopware-entity-search criteria. Fields add description, readOnly, immutable (set on create, rejected on update), maxLength, requiredOnCreate and allowedValues when they apply; strict says whether the write layer rejects values outside allowedValues (false: extensions may store their own, e.g. category.type). Many-to-many associations name their mappingEntity (e.g. "product_category"), which shopware-entity-delete uses to remove a link. Fields and associations marked "inheritable": true can hold the parent\'s value on a variant, and reads return that inherited value. A variant can leave out required fields that are inheritable. On a variant, write only the fields you change: writing back an inherited value stops the variant from inheriting it, and deleting records of an inherited association, such as product_media, deletes them from the parent. Returns {success, data: {fields: [...], associations: [...]}}. See shopware://entities resource for all available entity names.'
)]
#[McpToolGroup('entity')]
#[McpToolRequires(entityParam: 'entity', operations: ['read'], whenArgument: 'includeStoredValues')]
class EntitySchemaTool extends McpToolResponse
{
    private const STORED_VALUES_LIMIT = 50;

    /**
     * @internal
     */
    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
        private readonly FieldConstraintResolver $constraintResolver,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'Entity name, e.g. "product". See the shopware://entities resource for the full list.')]
        string $entity,
        #[Schema(description: 'Also return storedValues for fields with a non-strict allowedValues list: up to 50 values already stored that the list does not name, e.g. types added by extensions. Needs the <entity>:read privilege. Defaults to false.')]
        bool $includeStoredValues = false,
    ): McpToolResult {
        if (!$this->registry->has($entity)) {
            return $this->errorResult(\sprintf('Entity "%s" not found. Use the shopware://entities resource for available entity names.', $entity), McpToolError::INVALID_ARGUMENTS);
        }

        $definition = $this->registry->getByEntityName($entity);

        $fields = [];
        $associations = [];
        $storedValueFields = [];

        foreach ($definition->getFields() as $field) {
            if ($field instanceof AssociationField) {
                $association = [
                    'name' => $field->getPropertyName(),
                    'type' => match (true) {
                        $field instanceof ManyToManyAssociationField => 'many-to-many',
                        $field instanceof OneToManyAssociationField => 'one-to-many',
                        $field instanceof ManyToOneAssociationField => 'many-to-one',
                        $field instanceof OneToOneAssociationField => 'one-to-one',
                        default => 'association',
                    },
                    // For many-to-many the reference definition is the mapping entity, so name the
                    // target entity here and the mapping entity separately.
                    'entity' => $field instanceof ManyToManyAssociationField
                        ? $field->getToManyReferenceDefinition()->getEntityName()
                        : $field->getReferenceDefinition()->getEntityName(),
                ];

                if ($field instanceof ManyToManyAssociationField) {
                    $association['mappingEntity'] = $field->getMappingDefinition()->getEntityName();
                }

                if ($field->is(Inherited::class)) {
                    $association['inheritable'] = true;
                }

                if ($field->getDescription() !== '') {
                    $association['description'] = $field->getDescription();
                }

                $associations[] = $association;

                continue;
            }

            // A translated field keeps its description, length, choices and write protection on the field of the translation definition.
            $source = $this->resolveTranslated($definition, $field);

            $entry = [
                'name' => $field->getPropertyName(),
                'type' => match (true) {
                    $field instanceof IdField => 'uuid',
                    $field instanceof FkField => 'fk',
                    $field instanceof BoolField => 'bool',
                    $field instanceof IntField => 'int',
                    $field instanceof FloatField => 'float',
                    $field instanceof DateTimeField => 'datetime',
                    $field instanceof JsonField => 'json',
                    default => 'string',
                },
                'required' => $field->is(Required::class),
            ];

            $description = $field->getDescription() !== '' ? $field->getDescription() : $source->getDescription();
            if ($description !== '') {
                $entry['description'] = $description;
            }

            // Write protection counts on the field and, for a translated field, on its translation field.
            if ($this->constraintResolver->isReadOnly($field) || $this->constraintResolver->isReadOnly($source)) {
                $entry['readOnly'] = true;
            }

            if ($field->is(Immutable::class) || $source->is(Immutable::class)) {
                $entry['immutable'] = true;
            }

            if ($source instanceof StringField) {
                $entry['maxLength'] = $source->getMaxLength();
            }

            if ($this->isRequiredOnCreate($definition, $field, $source)) {
                $entry['requiredOnCreate'] = true;
            }

            $allowedValues = $this->constraintResolver->getAllowedValues($entity, $source);
            if ($allowedValues !== null) {
                $entry['allowedValues'] = $allowedValues->values;
                $entry['strict'] = $allowedValues->strict;

                if (!$allowedValues->strict) {
                    $storedValueFields[$field->getPropertyName()] = $allowedValues->values;
                }
            }

            if ($field->is(Inherited::class)) {
                $entry['inheritable'] = true;
            }

            $fields[] = $entry;
        }

        if ($includeStoredValues && $storedValueFields !== []) {
            $fields = $this->addStoredValues($entity, $fields, $storedValueFields);
        }

        return $this->successResult([
            'entity' => $entity,
            'fields' => $fields,
            'associations' => $associations,
        ]);
    }

    private function resolveTranslated(EntityDefinition $definition, Field $field): Field
    {
        if (!$field instanceof TranslatedField) {
            return $field;
        }

        return $definition->getTranslationDefinition()?->getFields()->get($field->getPropertyName()) ?? $field;
    }

    /**
     * True when a create fails without a value: the field is required, nothing fills it in
     * (a default of the definition or, for a translated field, of its translation definition,
     * a generated primary key, the DAL's own version and timestamp fields).
     */
    private function isRequiredOnCreate(EntityDefinition $definition, Field $field, Field $source): bool
    {
        if (!$field->is(Required::class) && !$source->is(Required::class)) {
            return false;
        }

        if ($field instanceof VersionField
            || $field instanceof ReferenceVersionField
            || $field instanceof CreatedAtField
            || $field instanceof UpdatedAtField
            || ($field instanceof IdField && $field->is(PrimaryKey::class))
        ) {
            return false;
        }

        $propertyName = $field->getPropertyName();
        if (\array_key_exists($propertyName, $definition->getDefaults())) {
            return false;
        }

        // The write layer applies the translation definition's defaults to every new translation row.
        return !($field instanceof TranslatedField
            && \array_key_exists($propertyName, $definition->getTranslationDefinition()?->getDefaults() ?? []));
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param array<string, list<string|bool|int|float>> $storedValueFields allowed values per property name
     *
     * @return list<array<string, mixed>>
     */
    private function addStoredValues(string $entity, array $fields, array $storedValueFields): array
    {
        $criteria = new Criteria();
        $criteria->setLimit(0);

        // Only values the declared list does not name count towards the limit.
        foreach ($storedValueFields as $property => $declared) {
            $criteria->addAggregation(new FilterAggregation(
                $property . '-undeclared',
                new TermsAggregation($property, $property, self::STORED_VALUES_LIMIT),
                [new NotFilter(MultiFilter::CONNECTION_OR, [
                    new EqualsFilter($property, null),
                    new EqualsAnyFilter($property, $declared),
                ])],
            ));
        }

        $aggregations = $this->registry->getRepository($entity)
            ->aggregate($criteria, $this->contextProvider->getContext());

        foreach ($fields as &$field) {
            $property = $field['name'];
            $result = $aggregations->get($property);
            if (!isset($storedValueFields[$property]) || !$result instanceof TermsResult) {
                continue;
            }

            $declared = array_map(strval(...), $storedValueFields[$property]);
            $extra = [];
            foreach ($result->getBuckets() as $bucket) {
                $key = $bucket->getKey();
                if ($key !== null && !\in_array($key, $declared, true)) {
                    $extra[] = $key;
                }
            }

            if ($extra !== []) {
                $field['storedValues'] = $extra;
            }
        }
        unset($field);

        return $fields;
    }
}
