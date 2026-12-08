<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\DefinitionNotFoundException;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\CascadeDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Computed;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Extension;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Flag;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Inherited;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Projected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\RestrictDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Runtime;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\SetNullOnDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslationsAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\InheritanceUpdaterTrait;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Symfony\Component\String\Inflector\EnglishInflector;

/**
 * @final
 */
#[Package('framework')]
class DefinitionValidator
{
    private const IGNORE_FIELDS = [
        'product.cover',
        'order_line_item.cover',
        'customer.activeShippingAddress',
        'customer.activeBillingAddress',
        'product_configurator_setting.selected',
        'sales_channel.wishlists',
        'product.wishlists',
        'product_search_config.excludedTerms',
        'media.metaDataRaw',
        'product.sortedProperties',
        'product.cheapestPriceContainer',
        'product.cheapest_price',
        'product.cheapest_price_accessor',
        'sales_channel_domain.external_storefront_language_id',
        'product_document.media',
    ];

    /**
     * @deprecated tag:v6.8.0 - should be cleared in preparation for 6.9
     */
    private const FEATURE_GATED_IGNORE_FIELDS = [
        'customer.defaultBillingAddress',
        'customer.defaultShippingAddress',
        'customer_address.defaultBillingAddressCustomer',
        'customer_address.defaultShippingAddressCustomer',
        'order.billingAddress',
        'order_address.billingAddressOrder',
    ];

    private const PLURAL_EXCEPTIONS = [
        'children',
        'categoriesRo',
        'properties',
        'media',
        'productMedia',
        'mailTemplateMedia',
    ];

    private const CUSTOM_PREFIXED_NAMED = [
        'username',
        'customerNumber',
        'taxRate',
        'orderNumber',
        'orderDate',
        'productNumber',
        'mediaType',
        'mediaTypeRaw',
        'salutationKey',
        'scheduledTaskClass',
        'orderDateTime',
        'documentMediaFileId',
        'appSecret',
        'manufacturerId',
        'productManufacturerVersionId',
        'coverId',
        'productMediaVersionId',
        'featureSetId',
    ];

    private const TABLES_WITHOUT_DEFINITION = [
        'admin_elasticsearch_index_task',
        'app_config',
        'app_feature',
        'app_recovery',
        'cart',
        'deleted_apps',
        'migration',
        'sales_channel_api_context',
        'elasticsearch_index_task',
        'increment',
        'messenger_messages',
        'messenger_stats',
        'payment_token',
        'refresh_token',
        'oauth_auth_code',
        'usage_data_entity_deletion',
        'one_time_tasks',
        'invalidation_tags',
        'subscription_cart',
        'oauth_user',
        'theme_runtime_config',
        'consent_state',
        'consent_log',
        'mcp_tool_result_cache',
        'mcp_toolset_session',
        'mcp_list_version',
        'cms_page_media_usage',
        'category_translation_media_usage',
        'product_translation_media_usage',
        'landing_page_translation_media_usage',
        'webhook_delivery',
        'webhook_stream',
    ];

    /**
     * @deprecated tag:v6.8.0 - should be cleared in preparation for 6.9
     */
    private const MAJOR_REMOVED_DEFINITIONS = [
        'import_export_profile_translation',
    ];

    private const IGNORED_ENTITY_PROPERTIES = [
        'id',
        'extensions',
        '_uniqueIdentifier',
        'versionId',
        'translated',
        'createdAt',
        'updatedAt',
    ];

    private const GENERIC_FK_FIELDS = [
        'seo_url.foreignKey',
    ];

    private const DELETE_FLAG_TO_ACTION_MAPPING = [
        CascadeDelete::class => ['CASCADE'],
        RestrictDelete::class => ['RESTRICT', null, false],
        SetNullOnDelete::class => ['SET NULL'],
    ];

    private const IGNORED_PARENT_DEFINITION = [
        // is a root definition, but is in aggregate namespace
        'customer_group',
        'sales_channel_type',
        'flow_template',
        'import_export_file',
        'import_export_log',
        'mail_header_footer',
        'mail_template_type',
        'product_search_config',
        'product_feature_set',
        'product_manufacturer',
        'product_keyword_dictionary',
        'media_thumbnail_size',
        'media_default_folder',
        'media_folder_configuration',
        'media_folder',
        'number_range_type',
        'newsletter_recipient',
        'tax_rule',
        'tax_rule_type',
        'snippet_set',
        'document_type',
        'app_payment_method',
    ];

    /**
     * @internal
     *
     * @param list<string> $ignoredTables
     */
    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
        private readonly Connection $connection,
        private readonly array $ignoredTables = [],
    ) {
    }

    /**
     * @param list<string> $toleratedNonStandardForeignKeys Foreign key constraint names that are knowingly
     *                                                      tolerated to reference a non-standard key
     *
     * @return array<string, list<string>>
     */
    public function validate(array $toleratedNonStandardForeignKeys = []): array
    {
        $violations = [];

        $schema = $this->connection->createSchemaManager()->introspectSchema();

        foreach ($this->registry->getDefinitions() as $definition) {
            if ($definition instanceof AttributeTranslationDefinition || $definition instanceof AttributeMappingDefinition) {
                continue;
            }
            $definitionClass = $this->displayName($definition);
            if ($this->shouldSkipDefinition($definitionClass)) {
                continue;
            }
            if (Feature::isActive('v6.8.0.0') && \in_array($definition->getEntityName(), self::MAJOR_REMOVED_DEFINITIONS, true)) {
                continue;
            }

            $violations[$definitionClass] = [];

            if (!$schema->hasTable($definition->getEntityName())) {
                $violations[$definitionClass][] = \sprintf(
                    'Table "%s" referenced by definition but not found in schema',
                    $definition->getEntityName()
                );
                $violations = array_merge_recursive($violations, $this->checkEntityNameConstant($definition));

                continue;
            }

            $violations = array_merge_recursive($violations, $this->validateSchema($definition, $schema));

            $violations = array_merge_recursive($violations, $this->validatePrimaryKeyConsistency($definition, $schema));

            $violations = array_merge_recursive($violations, $this->validateColumn($definition, $schema));

            $violations = array_merge_recursive($violations, $this->validateInheritanceColumns($definition, $schema));

            $violations = array_merge_recursive($violations, $this->checkEntityNameConstant($definition));

            $struct = ArrayEntity::class;
            if (!$definition instanceof MappingEntityDefinition) {
                $struct = $definition->getEntityClass();
            }

            if ($struct !== ArrayEntity::class) {
                $violations[$definitionClass] = array_merge(
                    $violations[$definitionClass],
                    $this->validateStruct($struct, $definition)
                );

                $violations[$definitionClass] = array_merge(
                    $violations[$definitionClass],
                    $this->findEntityNotices($struct, $definition)
                );
            }

            // @phpstan-ignore variable.implicitArray (The `notices` were accidentally omitted during a refactor of the class, we should add them back later to the output)
            $notices[$definitionClass] = $this->validateDataFieldNotPrefixedByEntityName($definition);
            $notices[$definitionClass] = array_merge_recursive(
                $notices[$definitionClass],
                $this->checkParentDefinition($definition)
            );

            $violations = array_merge_recursive($violations, $this->validateAssociations($definition, $schema));

            if (is_subclass_of($definition, EntityTranslationDefinition::class)) {
                $violations = array_merge_recursive($violations, $this->validateTranslatedColumnsAreNullable($definition, $schema));
                $violations = array_merge_recursive($violations, $this->validateEntityTranslationGettersAreNullable($definition));
                $violations = array_merge_recursive($violations, $this->validateEntityTranslationDefinitions($definition));
            }

            $parentDefinition = $definition->getParentDefinition();
            if ($parentDefinition !== null) {
                $violations = array_merge_recursive($violations, $this->validateParentDefinitionAssociation($definition, $parentDefinition));
            }
        }

        $violations = array_merge_recursive($violations, $this->findNotRegisteredTables($schema->getTables()));

        $violations = array_merge_recursive($violations, $this->validateForeignKeysReferenceUniqueKey($schema, $toleratedNonStandardForeignKeys));

        return array_filter($violations);
    }

    /**
     * Check if a definition should be skipped during validation
     *
     * @see https://regex101.com/r/hpxAVN/1
     */
    protected function shouldSkipDefinition(string $definitionClass): bool
    {
        return (bool) preg_match('/.*\\\\Tests?\\\\.*/', $definitionClass)
            || (bool) preg_match('/.*ComposerChild\\\\.*/', $definitionClass);
    }

    /**
     * @param list<Table> $tables
     *
     * @return array<class-string<DefinitionInstanceRegistry>, list<string>>
     */
    private function findNotRegisteredTables(array $tables): array
    {
        $violations = [];

        foreach ($tables as $table) {
            $tableName = $table->getObjectName()->toString();
            if (\in_array($tableName, self::TABLES_WITHOUT_DEFINITION, true) || \in_array($tableName, $this->ignoredTables, true)) {
                continue;
            }

            try {
                $this->registry->getByEntityName($tableName);
            } catch (DefinitionNotFoundException) {
                $violations[] = \sprintf('Table "%s" has no configured definition', $tableName);
            }
        }

        return [DefinitionInstanceRegistry::class => $violations];
    }

    /**
     * @param class-string<Entity> $struct
     *
     * @return list<string>
     */
    private function findEntityNotices(string $struct, EntityDefinition $definition): array
    {
        $reflection = new \ReflectionClass($struct);

        $fields = $definition->getFields();

        $notices = [];
        $parentClass = $reflection->getParentClass();

        foreach ($reflection->getProperties() as $property) {
            $key = $definition->getEntityName() . '.' . $property->getName();
            if ($this->isIgnoredField($key)) {
                continue;
            }

            if ($property->getDocComment()
                && (str_contains($property->getDocComment(), '@internal')
                    || str_contains($property->getDocComment(), '@deprecated'))
            ) {
                continue;
            }

            if ($property->isReadOnly()) {
                $notices[] = \sprintf('Field %s in entity struct should not be readonly in %s, as it needs to be writable by the DAL, see https://developer.shopware.com/docs/guides/plugins/plugins/framework/data-handling/add-custom-complex-data.html#entity-class', $property->getName(), $this->displayName($definition));
            }
            if ($property->isPrivate()) {
                $notices[] = \sprintf('Field %s in entity struct should not be private in %s, as it needs to be accessible by the DAL, see https://developer.shopware.com/docs/guides/plugins/plugins/framework/data-handling/add-custom-complex-data.html#entity-class', $property->getName(), $this->displayName($definition));
            }

            if (!$parentClass) {
                continue;
            }

            if ($parentClass->getName() === MappingEntityDefinition::class) {
                continue;
            }

            if (!$fields->get($property->getName()) && !\in_array($property->getName(), self::IGNORED_ENTITY_PROPERTIES, true)) {
                $notices[] = \sprintf('Field %s in entity struct is missing in %s', $property->getName(), $this->displayName($definition));
            }
        }

        return $notices;
    }

    /**
     * @param class-string<Entity> $struct
     *
     * @return list<string>
     */
    private function validateStruct(string $struct, EntityDefinition $definition): array
    {
        $reflection = new \ReflectionClass($struct);

        $fields = $definition->getFields();

        $properties = [];
        $functionViolations = [];

        foreach ($fields as $field) {
            if ($field instanceof VersionField || $field instanceof ReferenceVersionField) {
                continue;
            }

            if ($field->is(Extension::class)) {
                continue;
            }

            $key = $definition->getEntityName() . '.' . $field->getPropertyName();
            if ($this->isIgnoredField($key)) {
                continue;
            }

            $propertyName = $field->getPropertyName();

            $setter = 'set' . $propertyName;
            $getterMethods = [
                'get' . $propertyName,
            ];

            if ($field instanceof BoolField) {
                $getterMethods[] = 'is' . $propertyName;
                $getterMethods[] = 'has' . $propertyName;
                $getterMethods[] = 'has' . preg_replace('/^has/', '', $propertyName);
                $getterMethods[] = 'was' . preg_replace('/^was/', '', $propertyName);
            }

            $hasGetter = false;

            if (!$reflection->hasProperty($propertyName)) {
                $properties[] = \sprintf('Missing property %s in %s', $propertyName, $struct);
            }

            foreach ($getterMethods as $getterMethod) {
                if ($reflection->hasMethod($getterMethod)) {
                    $hasGetter = true;

                    break;
                }
            }

            $isPublicProperty = $reflection->hasProperty($propertyName) && $reflection->getProperty($propertyName)->isPublic();

            if (!$hasGetter && !$isPublicProperty) {
                $functionViolations[] = \sprintf('No getter function for property %s in %s', $propertyName, $struct);
            }

            if (!$field->isAny([Runtime::class, Computed::class]) && !$reflection->hasMethod($setter) && !$isPublicProperty) {
                $functionViolations[] = \sprintf('No setter function for property %s in %s', $propertyName, $struct);
            }
        }

        return [...$properties, ...$functionViolations];
    }

    /**
     * @return array<string, list<string>>
     */
    private function validateAssociations(EntityDefinition $definition, Schema $schema): array
    {
        $violations = [];

        $associations = $definition->getFields()->filterInstance(AssociationField::class);

        if ($definition instanceof MappingEntityDefinition) {
            return [];
        }

        foreach ($associations as $association) {
            if (!$association instanceof AssociationField) {
                continue;
            }

            $key = $definition->getEntityName() . '.' . $association->getPropertyName();

            if ($this->isIgnoredField($key)) {
                continue;
            }

            if ($association->is(Extension::class)) {
                continue;
            }

            if ($association instanceof OneToManyAssociationField) {
                $violations = array_merge_recursive(
                    $violations,
                    $this->validateOneToMany($definition, $association, $schema)
                );

                if ($association instanceof TranslationsAssociationField) {
                    $violations = array_merge_recursive(
                        $violations,
                        $this->validateTranslationAssociation($definition, $association->getReferenceDefinition())
                    );
                }

                continue;
            }

            if ($association instanceof OneToOneAssociationField) {
                $violations = array_merge_recursive(
                    $violations,
                    $this->validateOneToOne($definition, $association)
                );
            }
            if ($association instanceof ManyToOneAssociationField) {
                $violations = array_merge_recursive(
                    $violations,
                    $this->validateManyToOne($definition, $association)
                );

                continue;
            }

            if ($association instanceof ManyToManyAssociationField) {
                $violations = array_merge_recursive(
                    $violations,
                    $this->validateManyToMany($definition, $association, $schema)
                );
            }
        }

        return $violations;
    }

    /**
     * @return array<string, list<string>>
     */
    private function validateTranslatedColumnsAreNullable(EntityTranslationDefinition $translationDefinition, Schema $schema): array
    {
        $violations = [];

        $columns = $schema->getTable($translationDefinition->getEntityName())->getColumns();

        $translatedFields = $translationDefinition->getParentDefinition()
            ->getFields()
            ->filterInstance(TranslatedField::class);

        foreach ($translatedFields as $translatedField) {
            $translationField = $translationDefinition->getField($translatedField->getPropertyName());

            if ($translationField === null || !method_exists($translationField, 'getStorageName')) {
                continue;
            }

            $storageName = $translationField->getStorageName();

            $column = $this->getColumnByName($storageName, $columns);

            if ($column === null) {
                continue;
            }

            if ($column->getNotnull() && $column->getDefault() === null) {
                $violations[$this->displayName($translationDefinition)][] = \sprintf(
                    'Column `%s`.`%s` is not nullable',
                    $translationDefinition->getEntityName(),
                    $storageName
                );
            }
        }

        return $violations;
    }

    /**
     * @param array<Column> $columns
     */
    private function getColumnByName(string $name, array $columns): ?Column
    {
        foreach ($columns as $column) {
            if ($column->getObjectName()->toString() === $name) {
                return $column;
            }
        }

        return null;
    }

    /**
     * @return array<string, list<string>>
     */
    private function validateEntityTranslationGettersAreNullable(EntityTranslationDefinition $translationDefinition): array
    {
        $violations = [];

        $classReflection = new \ReflectionClass($translationDefinition->getEntityClass());
        $reflectionMethods = $classReflection->getMethods(\ReflectionMethod::IS_PUBLIC);

        $translationDefinitionClass = $this->displayName($translationDefinition);
        if ($classReflection->getName() === ArrayEntity::class) {
            $violations[$translationDefinitionClass][] = \sprintf(
                'No EntityClass defined for TranslationDefinition `%s`. Add Method: public function getEntityClass(): string',
                $translationDefinitionClass
            );

            return $violations;
        }

        foreach ($reflectionMethods as $method) {
            if (!str_starts_with($method->getName(), 'get')
                || $method->getDeclaringClass()->getName() !== $translationDefinition->getEntityClass()
                || mb_strpos($method->getName(), 'Id') === mb_strlen($method->getName()) - 2
            ) {
                continue;
            }

            // Is not a getter
            if ($method->getName() === 'getApiAlias') {
                continue;
            }

            $translationDefinitionClass = $this->displayName($translationDefinition);
            if (!$method->hasReturnType()) {
                $violations[$translationDefinitionClass][] = \sprintf(
                    'No return type is declared in `%s` for method `%s`',
                    $translationDefinitionClass,
                    $method->getName()
                );

                continue;
            }

            $returnType = $method->getReturnType();

            if (!$returnType instanceof \ReflectionNamedType
                || $returnType->getName() === $translationDefinition->getParentDefinition()->getEntityClass()
            ) {
                continue;
            }

            if (!$returnType->allowsNull() && !\in_array($method->getName(), ['getCustomFieldsValue', 'getCustomFieldsValues'], true)) {
                $violations[$translationDefinitionClass][] = \sprintf(
                    'The return type of `%s` is not nullable. All getter functions of EntityTranslationDefinitions need to be nullable!',
                    $method->getName()
                );
            }
        }

        return $violations;
    }

    /**
     * @return array<string, string>
     */
    private function validateEntityTranslationDefinitions(EntityTranslationDefinition $translationDefinition): array
    {
        $violations = [];

        $parentDefinition = $translationDefinition->getParentDefinition();
        $translationsAssociationFields = $parentDefinition->getFields()
            ->filter(static fn (Field $f) => $f instanceof TranslationsAssociationField && $f->getReferenceDefinition() === $translationDefinition)
            ->getElements();

        $parentDefinitionClass = $this->displayName($parentDefinition);
        $translationDefinitionClass = $this->displayName($translationDefinition);
        if ($translationsAssociationFields === []) {
            $violations[$parentDefinitionClass] = \sprintf(
                'The parentDefinition `%s` for `%s` should define a `TranslationsAssociationField for `%s`. The parentDefinition could be wrong too.',
                $parentDefinitionClass,
                $translationDefinitionClass,
                $translationDefinitionClass
            );
        }

        return $violations;
    }

    /**
     * @return array<string, string>
     */
    private function validateTranslationAssociation(EntityDefinition $parentDefinition, EntityDefinition $translationDefinition): array
    {
        $translatedFieldsInParent = array_keys($parentDefinition->getFields()->filterInstance(TranslatedField::class)->getElements());

        $translatedFields = array_keys($translationDefinition->getFields()->filter(static fn (Field $f) => !$f->is(PrimaryKey::class)
            && !$f instanceof AssociationField
            && !\in_array($f->getPropertyName(), ['createdAt', 'updatedAt'], true))->getElements());

        $violations = [];

        $parentDefinitionClass = $this->displayName($parentDefinition);
        $translationDefinitionClass = $this->displayName($translationDefinition);
        $onlyParent = array_diff($translatedFieldsInParent, $translatedFields);
        foreach ($onlyParent as $propertyName) {
            $violations[$translationDefinitionClass] = \sprintf(
                'Field `%s` defined in `%s`, but missing in `%s`',
                $propertyName,
                $parentDefinitionClass,
                $translationDefinitionClass
            );
        }

        $onlyTranslated = array_diff($translatedFields, $translatedFieldsInParent);
        foreach ($onlyTranslated as $propertyName) {
            $violations[$parentDefinitionClass] = \sprintf(
                'Field `%s` defined in `%s`, but missing in `%s`. Please add `new TranslatedField(\'%s\') to `%s`',
                $propertyName,
                $translationDefinitionClass,
                $parentDefinitionClass,
                $propertyName,
                $parentDefinitionClass
            );
        }

        return $violations;
    }

    /**
     * @return array<string, list<string>>
     */
    private function validateOneToOne(EntityDefinition $definition, OneToOneAssociationField $association): array
    {
        $reference = $association->getReferenceDefinition();

        $associationViolations = [];

        $reverseSide = $reference->getFields()->filter(
            static function (Field $field) use ($association, $definition) {
                if (!$field instanceof OneToOneAssociationField) {
                    return false;
                }
                $reference = $field->getReferenceDefinition();

                return $field->getStorageName() === $association->getReferenceField() && $reference === $definition;
            }
        )->first();

        $definitionClass = $this->displayName($definition);
        // Recovery records deliberately have no incoming association.
        if ($reverseSide === null && \in_array($definition->getEntityName() . '.' . $association->getPropertyName(), ['user_recovery.user', 'customer_recovery.customer'], true)) {
            return $associationViolations;
        }

        if ($reverseSide === null) {
            $associationViolations[$definitionClass][] = \sprintf(
                'Missing reverse one-to-one association for %s <-> %s (%s)',
                $definitionClass,
                $this->displayName($association->getReferenceDefinition()),
                $association->getPropertyName()
            );

            return $associationViolations;
        }

        if ($association->is(CascadeDelete::class) && $reverseSide->is(CascadeDelete::class)) {
            $associationViolations[$definitionClass][] = \sprintf(
                'Remove cascade delete in definition %s association: %s. One to One association should only have one side defined cascade delete flag',
                $definitionClass,
                $association->getPropertyName()
            );
        }

        if ($association->getAutoload() && $reverseSide instanceof OneToOneAssociationField && $reverseSide->getAutoload()) {
            $associationViolations[$definitionClass][] = \sprintf(
                'Remove autoload flag in definition %s association: %s. One-to-One association should only have one side defined as autoload, otherwise it leads to endless loops inside the DAL.',
                $definitionClass,
                $association->getPropertyName()
            );
        }

        $versionError = $this->validateVersionAwareness($definition, $association);
        if ($versionError) {
            $associationViolations[$definitionClass][] = $versionError;
        }

        return $associationViolations;
    }

    /**
     * @return array<string, list<string>>
     */
    private function validateManyToOne(EntityDefinition $definition, ManyToOneAssociationField $association): array
    {
        $reference = $association->getReferenceDefinition();

        $associationViolations = [];

        $reverseSide = $reference->getFields()->filter(
            static function (Field $field) use ($association, $definition) {
                if (!$field instanceof OneToManyAssociationField) {
                    return false;
                }
                $reference = $field->getReferenceDefinition();

                return $field->getLocalField() === $association->getReferenceField() && $reference === $definition;
            }
        )->first();

        $definitionClass = $this->displayName($definition);
        if ($reverseSide === null) {
            $associationViolations[$definitionClass][] = \sprintf(
                'Missing reverse one-to-many association for %s <-> %s (%s)',
                $definitionClass,
                $this->displayName($association->getReferenceDefinition()),
                $association->getPropertyName()
            );
        }

        if ($association->getFlag(CascadeDelete::class)) {
            $associationViolations[$definitionClass][] = \sprintf(
                'Remove cascade delete in definition %s association: %s. Many to one association should not have a cascade delete',
                $definitionClass,
                $association->getPropertyName()
            );
        }

        $versionError = $this->validateVersionAwareness($definition, $association);
        if ($versionError) {
            $associationViolations[$definitionClass][] = $versionError;
        }

        return $associationViolations;
    }

    /**
     * @return array<string, list<string>>
     */
    private function validateOneToMany(EntityDefinition $definition, OneToManyAssociationField $association, Schema $schema): array
    {
        $reference = $association->getReferenceDefinition();

        $associationViolations = $this->validateIsPlural($definition, $association);
        $associationViolations = $this->validateSetterIsNotNull($definition, $association, $associationViolations);

        $reference->getFields()->filter(
            static function (Field $field) use ($association, $definition) {
                if (!$field instanceof ManyToOneAssociationField) {
                    return false;
                }

                return $field->getStorageName() === $association->getReferenceField() && $field->getReferenceDefinition() === $definition;
            }
        )->first();

        $foreignKey = $reference->getFields()->getByStorageName($association->getReferenceField());

        if ($foreignKey instanceof Field && !$foreignKey instanceof FkField) {
            $isGeneric = \in_array(
                $reference->getEntityName() . '.' . $foreignKey->getPropertyName(),
                self::GENERIC_FK_FIELDS,
                true
            );

            if (!$isGeneric) {
                $associationViolations[$this->displayName($definition)][] = \sprintf(
                    'Missing reference foreign key for column %s for definition association %s.%s',
                    $association->getReferenceField(),
                    $definition->getEntityName(),
                    $association->getPropertyName()
                );
            }
        }

        return $this->validateForeignKeyOnDeleteBehaviour($definition, $association, $reference, $associationViolations, $schema);
    }

    /**
     * @return array<string, list<string>>
     */
    private function validateManyToMany(EntityDefinition $definition, ManyToManyAssociationField $association, Schema $schema): array
    {
        $reference = $association->getToManyReferenceDefinition();

        $violations = $this->validateIsPlural($definition, $association);
        $violations = $this->validateSetterIsNotNull($definition, $association, $violations);

        $mapping = $association->getMappingDefinition();
        $column = $association->getMappingReferenceColumn();
        $fk = $mapping->getFields()->getByStorageName($column);

        if (!$fk) {
            $violations[$this->displayName($mapping)][] = \sprintf('Missing field %s in definition %s', $column, $this->displayName($mapping));
        }
        if ($fk && !$fk->is(PrimaryKey::class)) {
            $violations[$this->displayName($mapping)][] = \sprintf('Foreign key field %s in definition %s is not part of the primary key', $column, $this->displayName($mapping));
        }
        if ($fk && !$fk instanceof FkField) {
            $violations[$this->displayName($mapping)][] = \sprintf('Field %s in definition %s has to be defined as FkField', $column, $this->displayName($mapping));
        }

        $column = $association->getMappingReferenceColumn();
        $fk = $mapping->getFields()->getByStorageName($column);

        if (!$fk) {
            $violations[$this->displayName($mapping)][] = \sprintf('Missing field %s in definition %s', $column, $this->displayName($mapping));
        }
        if ($fk && !$fk->is(PrimaryKey::class)) {
            $violations[$this->displayName($mapping)][] = \sprintf('Foreign key field %s in definition %s is not part of the primary key', $column, $this->displayName($mapping));
        }
        if ($fk && !$fk instanceof FkField) {
            $violations[$this->displayName($mapping)][] = \sprintf('Field %s in definition %s has to be defined as FkField', $column, $this->displayName($mapping));
        }

        $definitionClass = $this->displayName($definition);
        if ($fk instanceof FkField && $fk->getReferenceDefinition() !== $association->getToManyReferenceDefinition()) {
            $violations[$definitionClass][] = \sprintf(
                'Reference column %s of field %s should map to definition %s',
                $fk->getPropertyName(),
                $association->getPropertyName(),
                $this->displayName($association->getToManyReferenceDefinition())
            );
        }

        $localColumn = $mapping->getFields()->getByStorageName($association->getMappingLocalColumn());
        if ($localColumn instanceof FkField && $localColumn->getReferenceDefinition() !== $definition) {
            $violations[$definitionClass][] = \sprintf(
                'Local column %s of field %s should map to definition %s',
                $localColumn->getPropertyName(),
                $association->getPropertyName(),
                $definitionClass
            );
        }

        if ($definition->isVersionAware() && $reference->isVersionAware()) {
            $versionField = $mapping->getFields()
                ->filter(static fn (Field $field) => $field instanceof ReferenceVersionField && $field->getVersionReferenceDefinition() === $definition)->first();

            if (!$versionField) {
                $violations[$this->displayName($mapping)][] = \sprintf(
                    'Missing reference version field for definition %s in mapping definition %s',
                    $definitionClass,
                    $this->displayName($mapping)
                );
            }

            $referenceVersionField = $mapping->getFields()
                ->filter(static fn (Field $field) => $field instanceof ReferenceVersionField && $field->getVersionReferenceDefinition() === $reference)->first();

            if (!$referenceVersionField) {
                $violations[$this->displayName($mapping)][] = \sprintf(
                    'Missing reference version field for definition %s in mapping definition %s',
                    $this->displayName($reference),
                    $this->displayName($mapping)
                );
            }
        }

        $violations = $this->validateForeignKeyOnDeleteBehaviour($definition, $association, $reference, $violations, $schema);

        $reverse = $reference->getFields()->filter(static fn (Field $field) => $field instanceof ManyToManyAssociationField
            && $field->getToManyReferenceDefinition() === $definition
            && $field->getMappingDefinition() === $association->getMappingDefinition())->first();

        if (!$reverse) {
            $violations[$this->displayName($reference)][] = \sprintf(
                'Missing reverse many-to-many association for original %s.%s',
                $definitionClass,
                $association->getPropertyName()
            );
        }

        return $violations;
    }

    /**
     * @return array<string, list<string>>
     */
    private function validateSchema(EntityDefinition $definition, Schema $schema): array
    {
        $columns = $schema->getTable($definition->getEntityName())->getColumns();

        $violations = [];
        $mappedFieldNames = [];

        foreach ($columns as $column) {
            $columnName = $column->getObjectName()->toString();
            $field = $definition->getFields()->getByStorageName($columnName);

            if ($field) {
                $mappedFieldNames[] = $field->getPropertyName();

                continue;
            }

            $association = $definition->getFields()->get($columnName);

            if ($association instanceof AssociationField && $association->is(Inherited::class)) {
                $mappedFieldNames[] = $association->getPropertyName();
            }
        }

        foreach (array_diff($definition->getFields()->getKeys(), $mappedFieldNames) as $notMapped) {
            $field = $definition->getFields()->get($notMapped);
            if (!$field instanceof StorageAware) {
                continue;
            }

            if ($field->isAny([Runtime::class, Projected::class])) {
                continue;
            }

            $violations[] = \sprintf(
                'Field %s has no configured column',
                $notMapped
            );
        }

        return [$this->displayName($definition) => $violations];
    }

    /**
     * @return array<string, list<string>>
     */
    private function validateColumn(EntityDefinition $definition, Schema $schema): array
    {
        $columns = $schema->getTable($definition->getEntityName())->getColumns();

        $notices = [];

        foreach ($columns as $column) {
            $columnName = $column->getObjectName()->toString();
            if ($this->isIgnoredField($definition->getEntityName() . '.' . $columnName)) {
                continue;
            }

            if ($definition->getFields()->getByStorageName($columnName)) {
                continue;
            }

            $association = $definition->getFields()->get($columnName);

            if ($association instanceof AssociationField && $association->is(Inherited::class)) {
                continue;
            }

            $notices[] = \sprintf('Column %s has no configured field', $columnName);
        }

        return [$this->displayName($definition) => $notices];
    }

    /**
     * @return array<string, list<string>>
     */
    private function validateInheritanceColumns(EntityDefinition $definition, Schema $schema): array
    {
        if (!$schema->hasTable($definition->getEntityName())) {
            return [];
        }

        $table = $schema->getTable($definition->getEntityName());
        $violations = [];

        foreach ($definition->getFields() as $field) {
            if (!$field instanceof AssociationField || !$field->is(Inherited::class)) {
                continue;
            }

            $columnName = $field->getPropertyName();

            if (!$definition->isInheritanceAware()) {
                $violations[] = \sprintf(
                    'Field %s on %s is flagged as Inherited, but the definition is not inheritance aware. Remove the `%s` flag from the field or make the definition inheritance aware by overriding `isInheritanceAware()`.',
                    $columnName,
                    $this->displayName($definition),
                    Inherited::class
                );

                continue;
            }

            if ($table->hasColumn($columnName)) {
                continue;
            }

            $violations[] = \sprintf(
                'Field %s on %s is flagged as Inherited but the inheritance helper column `%s` is missing on table `%s`. Add a migration which uses the `%s` and calls $this->updateInheritance($connection, \'%s\', \'%s\').',
                $columnName,
                $this->displayName($definition),
                $columnName,
                $definition->getEntityName(),
                InheritanceUpdaterTrait::class,
                $definition->getEntityName(),
                $columnName
            );
        }

        return [$this->displayName($definition) => $violations];
    }

    /**
     * Validates that PrimaryKey flags in entity definition match the database PRIMARY KEY constraint
     *
     * @return array<string, list<string>>
     */
    private function validatePrimaryKeyConsistency(EntityDefinition $definition, Schema $schema): array
    {
        if (!$schema->hasTable($definition->getEntityName())) {
            return [];
        }

        $table = $schema->getTable($definition->getEntityName());

        // Get primary key columns from database
        $primaryKeyConstraint = $table->getPrimaryKeyConstraint();
        $databasePrimaryKeys = $primaryKeyConstraint ? array_map(
            static fn ($identifier) => $identifier->toString(),
            $primaryKeyConstraint->getColumnNames()
        ) : [];

        // Get primary key fields from entity definition
        $definitionPkColumns = [];

        foreach ($definition->getPrimaryKeys() as $pkField) {
            if (!$pkField instanceof StorageAware) {
                continue;
            }
            $definitionPkColumns[] = $pkField->getStorageName();
        }

        // Sort both arrays for consistent comparison
        sort($databasePrimaryKeys);
        sort($definitionPkColumns);

        if ($databasePrimaryKeys !== $definitionPkColumns) {
            return [$this->displayName($definition) => [\sprintf(
                'Primary key mismatch in entity "%s": Table has PRIMARY KEY (%s), but entity definition has PrimaryKey flags on (%s). This causes entity hydration to fail silently. Ensure PrimaryKey flags match the database schema exactly.',
                $definition->getEntityName(),
                implode(', ', $databasePrimaryKeys),
                implode(', ', $definitionPkColumns)
            )]];
        }

        return [$this->displayName($definition) => []];
    }

    /**
     * Validates that every foreign key references columns that form a complete PRIMARY or UNIQUE key
     * on the parent table.
     *
     * Since MySQL 8.4 the server variable restrict_fk_on_non_standard_key defaults to ON and rejects
     * foreign keys that reference a non-unique key or only a prefix of a composite key. Such foreign
     * keys can still be created on older/lenient servers but break schema imports on 8.4 (e.g.
     * disaster-recovery mysqldump restores). This check guards against introducing new ones.
     *
     * @param list<string> $toleratedForeignKeys Foreign key constraint names excluded from this check
     *
     * @return array<string, list<string>>
     */
    private function validateForeignKeysReferenceUniqueKey(Schema $schema, array $toleratedForeignKeys): array
    {
        $violations = [];

        foreach ($schema->getTables() as $table) {
            $tableName = $table->getObjectName()->toString();

            try {
                $violationKey = $this->displayName($this->registry->getByEntityName($tableName));
            } catch (DefinitionNotFoundException) {
                $violationKey = DefinitionInstanceRegistry::class;
            }

            foreach ($table->getForeignKeys() as $foreignKey) {
                $foreignKeyName = $foreignKey->getObjectName()?->getIdentifier()->getValue() ?? '';
                if (\in_array($foreignKeyName, $toleratedForeignKeys, true)) {
                    continue;
                }

                $referencedTableName = $foreignKey->getReferencedTableName()->getUnqualifiedName()->getValue();
                if (!$schema->hasTable($referencedTableName)) {
                    // Referenced table is not part of the introspected schema, cannot validate.
                    continue;
                }

                $referencedColumns = $this->normalizeColumnNames(array_map(
                    static fn ($columnName): string => $columnName->toString(),
                    $foreignKey->getReferencedColumnNames()
                ));

                $isStandard = false;
                foreach ($this->collectUniqueKeyColumnSets($schema->getTable($referencedTableName)) as $keyColumns) {
                    if ($keyColumns === $referencedColumns) {
                        $isStandard = true;

                        break;
                    }
                }

                if (!$isStandard) {
                    $violations[$violationKey][] = \sprintf(
                        'Foreign key "%s" on table "%s" references %s(%s), which is not a complete PRIMARY or UNIQUE key of the referenced table. MySQL 8.4 (restrict_fk_on_non_standard_key=ON) rejects such foreign keys, which breaks schema imports. Reference the full primary/unique key (e.g. include the missing version_id column) or drop the constraint.',
                        $foreignKeyName !== '' ? $foreignKeyName : '(unnamed)',
                        $table->getObjectName()->toString(),
                        $referencedTableName,
                        implode(', ', $referencedColumns)
                    );
                }
            }
        }

        return $violations;
    }

    /**
     * Returns the normalized column sets of every key on the table that MySQL accepts as a foreign-key
     * target: the PRIMARY KEY and each UNIQUE index. Prefix indexes (e.g. `col(191)`) are excluded as
     * they cannot back a foreign key.
     *
     * @return list<list<string>>
     */
    private function collectUniqueKeyColumnSets(Table $table): array
    {
        $keys = [];

        $primaryKey = $table->getPrimaryKeyConstraint();
        if ($primaryKey !== null) {
            $keys[] = $this->normalizeColumnNames(array_map(
                static fn ($columnName): string => $columnName->toString(),
                $primaryKey->getColumnNames()
            ));
        }

        foreach ($table->getIndexes() as $index) {
            if ($index->getType() !== IndexType::UNIQUE) {
                continue;
            }

            // Partial (predicate) indexes cannot be used as a foreign-key target.
            if ($index->getPredicate() !== null) {
                continue;
            }

            $indexedColumns = $index->getIndexedColumns();

            // Prefix indexes (e.g. `col(191)`) cannot be used as a foreign-key target.
            $isPrefixIndex = false;
            foreach ($indexedColumns as $indexedColumn) {
                if ($indexedColumn->getLength() !== null) {
                    $isPrefixIndex = true;

                    break;
                }
            }

            if ($isPrefixIndex) {
                continue;
            }

            $keys[] = $this->normalizeColumnNames(array_map(
                static fn ($indexedColumn): string => $indexedColumn->getColumnName()->toString(),
                $indexedColumns
            ));
        }

        return $keys;
    }

    /**
     * @param list<string> $columnNames
     *
     * @return list<string>
     */
    private function normalizeColumnNames(array $columnNames): array
    {
        return array_map(
            static fn (string $columnName): string => mb_strtolower(trim($columnName, '`"')),
            $columnNames
        );
    }

    /**
     * @return array<string, list<string>>
     */
    private function validateIsPlural(EntityDefinition $definition, AssociationField $association): array
    {
        if (!$association instanceof ManyToManyAssociationField && !$association instanceof OneToManyAssociationField) {
            return [];
        }

        $propName = $association->getPropertyName();
        if (str_ends_with($propName, 's') || \in_array($propName, self::PLURAL_EXCEPTIONS, true)) {
            return [];
        }

        $reference = $association instanceof ManyToManyAssociationField
            ? $association->getToManyReferenceDefinition()
            : $association->getReferenceDefinition();

        $ref = $this->getShortClassName($reference);
        $def = $this->getShortClassName($definition);

        $ref = str_replace($def, '', $ref);
        $refPlural = (new EnglishInflector())->pluralize($ref)[0];

        if (mb_stripos($propName, $refPlural) === mb_strlen($propName) - mb_strlen($refPlural)) {
            return [];
        }

        return [
            $this->displayName($definition) => [
                \sprintf(
                    'Association %s.%s does not end with a \'s\'.',
                    $definition->getEntityName(),
                    $association->getPropertyName()
                ),
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private function validateDataFieldNotPrefixedByEntityName(EntityDefinition $definition): array
    {
        $violations = [];

        foreach ($definition->getFields() as $field) {
            if (!$field instanceof StorageAware) {
                continue;
            }

            if ($field instanceof ManyToManyAssociationField
                || $field instanceof ManyToOneAssociationField
                || $field instanceof OneToOneAssociationField
                || $field instanceof OneToManyAssociationField
            ) {
                continue;
            }

            if (\in_array($field->getPropertyName(), self::CUSTOM_PREFIXED_NAMED, true)) {
                continue;
            }

            // Skip fields where Entity class name is prefix of reference class name
            if ($field instanceof FkField) {
                $refClass = $field instanceof ReferenceVersionField
                    ? $field->getVersionReferenceDefinition()
                    : $field->getReferenceDefinition();

                $ref = $this->getShortClassName($refClass);
                $def = $this->getShortClassName($definition);

                if (mb_stripos($ref, $def) === 0) {
                    continue;
                }
            }

            $entityNamePrefix = $definition->getEntityName() . '_';
            if (str_starts_with($field->getStorageName(), $entityNamePrefix)) {
                $violations[] = \sprintf(
                    'Storage name `%s` is prefixed by entity name `%s`. Use storage name `%s` instead. ' . $field->getPropertyName(),
                    $field->getStorageName(),
                    mb_substr($entityNamePrefix, 0, -1),
                    mb_substr($field->getStorageName(), mb_strlen($entityNamePrefix))
                );
            }

            $defPrefix = $this->getShortClassName($definition);
            if (str_starts_with($field->getPropertyName(), $defPrefix) && $field->getPropertyName() !== $defPrefix) {
                $violations[] = \sprintf(
                    'Property name `%s` is prefixed by struct name `%s`. Use property name `%s` instead',
                    $field->getPropertyName(),
                    $defPrefix,
                    lcfirst(mb_substr($field->getPropertyName(), mb_strlen($defPrefix)))
                );
            }
        }

        return $violations;
    }

    private function displayName(EntityDefinition $definition): string
    {
        if ($definition instanceof AttributeEntityDefinition) {
            return $definition->getEntityClass();
        }

        if ($definition instanceof AttributeTranslationDefinition || $definition instanceof AttributeMappingDefinition) {
            return $definition->getEntityName();
        }

        return $definition->getClass();
    }

    private function getShortClassName(EntityDefinition $definition): string
    {
        if ($definition instanceof AttributeEntityDefinition) {
            return lcfirst((string) preg_replace('/^.*\\\\|Entity$/D', '', $definition->getEntityClass()));
        }

        return lcfirst((string) preg_replace('/.*\\\\([^\\\\]+)Definition/', '$1', $definition->getClass()));
    }

    /**
     * @return array<string, list<string>>
     */
    private function checkEntityNameConstant(EntityDefinition $definition): array
    {
        if ($definition instanceof AttributeEntityDefinition) {
            return [];
        }

        $violations = [];
        $definitionClass = $definition->getClass();
        // Definition has constant ENTITY_NAME and is not empty
        if (!\defined($definitionClass . '::ENTITY_NAME') || \constant($definitionClass . '::ENTITY_NAME') === '') {
            return [$definitionClass => [\sprintf('ENTITY_NAME constant Missing in %s', $definitionClass)]];
        }

        // GetEntityName returns same Value as ENTITY_NAME
        if (\constant($definitionClass . '::ENTITY_NAME') !== $definition->getEntityName()) {
            $violations = array_merge_recursive(
                $violations,
                [$definitionClass => [\sprintf('ENTITY_NAME constant differs from getEntityName in %s', $definitionClass)]]
            );
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    private function checkParentDefinition(EntityDefinition $definition): array
    {
        if ($definition->getParentDefinition()) {
            return [];
        }

        if ($definition instanceof MappingEntityDefinition) {
            return [];
        }

        if (\in_array($definition->getEntityName(), self::IGNORED_PARENT_DEFINITION, true)) {
            return [];
        }

        $definitionClass = $definition->getClass();
        if (!str_contains($definitionClass, '\\Aggregate\\')) {
            return [];
        }

        return [\sprintf('Missing parent definition in aggregate definition %s', $definitionClass)];
    }

    /**
     * @param array<string, list<string>> $associationViolations
     *
     * @return array<string, list<string>>
     */
    private function validateForeignKeyOnDeleteBehaviour(
        EntityDefinition $definition,
        OneToManyAssociationField|ManyToManyAssociationField $association,
        EntityDefinition $reference,
        array $associationViolations,
        Schema $schema,
    ): array {
        if (!$association->getFlag(CascadeDelete::class)
            && !$association->getFlag(RestrictDelete::class)
            && !$association->getFlag(SetNullOnDelete::class)
        ) {
            return $associationViolations;
        }

        if (!$schema->hasTable($reference->getEntityName())) {
            return $associationViolations;
        }

        $fks = $schema->getTable($reference->getEntityName())->getForeignKeys();

        $deleteFlag = $association->getFlag(CascadeDelete::class)
            ?? $association->getFlag(RestrictDelete::class)
            ?? $association->getFlag(SetNullOnDelete::class);

        foreach ($fks as $fk) {
            if ($fk->getReferencedTableName()->toString() !== $definition->getEntityName()
                || !\in_array($association->getReferenceField(), $fk->getReferencingColumnNames(), true)
            ) {
                continue;
            }

            if (!$deleteFlag instanceof Flag) {
                continue;
            }

            if (\in_array($fk->getOnDeleteAction()->value, self::DELETE_FLAG_TO_ACTION_MAPPING[$deleteFlag::class], true)) {
                continue;
            }

            $associationViolations[$this->displayName($definition)][] = \sprintf(
                'ForeignKey "%s" on entity "%s" has wrong OnDelete behaviour, behaviour should be "%s",'
                . 'because Association "%s" on entity "%s" defined flag "%s", got "%s" instead.',
                $fk->getObjectName()?->toString(),
                $reference->getEntityName(),
                self::DELETE_FLAG_TO_ACTION_MAPPING[$deleteFlag::class][0],
                $association->getPropertyName(),
                $definition->getEntityName(),
                $deleteFlag::class,
                $fk->getOnDeleteAction()->value
            );
        }

        return $associationViolations;
    }

    /**
     * @param array<string, list<string>> $associationViolations
     *
     * @return array<string, list<string>>
     */
    private function validateSetterIsNotNull(EntityDefinition $definition, AssociationField $association, array $associationViolations): array
    {
        $setter = 'set' . ucfirst($association->getPropertyName());

        $reflectionMethods = (new \ReflectionClass($definition->getEntityClass()))->getMethods(\ReflectionMethod::IS_PUBLIC);

        foreach ($reflectionMethods as $reflectionMethod) {
            if ($reflectionMethod->getName() !== $setter) {
                continue;
            }

            $param = $reflectionMethod->getParameters()[0];

            if ($param->allowsNull()) {
                $associationViolations[$this->displayName($definition)][]
                    = \sprintf('Setter "%s" of Entity "%s" is nullable, but shouldn\'t allow null as it is a toMany association.', $setter, $definition->getEntityClass());
            }
        }

        return $associationViolations;
    }

    private function validateVersionAwareness(EntityDefinition $definition, ManyToOneAssociationField|OneToOneAssociationField $association): ?string
    {
        $reference = $association->getReferenceDefinition();
        if (!$reference->isVersionAware()) {
            return null;
        }

        // see if this is the owning side
        $owningSide = $definition->getFields()
            ->filter(static fn (Field $field): bool => $field instanceof FkField && $field->getReferenceDefinition() === $reference);

        if ($owningSide->count() === 0) {
            return null;
        }
        $referenceVersionFieldForReference = $definition->getFields()
            ->filter(static fn (Field $field): bool => $field instanceof ReferenceVersionField && $field->getVersionReferenceDefinition() === $reference);

        if (\count($referenceVersionFieldForReference) > 0) {
            return null;
        }

        return \sprintf(
            'Missing version reference for foreign key column %s.%s for definition association %s.%s',
            $reference->getEntityName(),
            $association->getReferenceField(),
            $definition->getEntityName(),
            $association->getPropertyName()
        );
    }

    /**
     * @return array<string, list<string>>
     */
    private function validateParentDefinitionAssociation(EntityDefinition $definition, EntityDefinition $parentDefinition): array
    {
        foreach ($definition->getFields()->filterInstance(FkField::class) as $fkField) {
            if (!$fkField instanceof FkField) {
                continue;
            }
            if ($fkField->getReferenceDefinition() === $parentDefinition) {
                return [];
            }
        }

        return [
            $this->displayName($definition) => [\sprintf(
                'Entity "%s" defines parent entity "%s", but does not have a FK to that parent entity configured.',
                $definition->getEntityName(),
                $parentDefinition->getEntityName(),
            )],
        ];
    }

    /**
     * @deprecated tag:v6.8.0 - should be removed when FEATURE_GATED_IGNORE_FIELDS is cleared
     */
    private function isIgnoredField(string $key): bool
    {
        return \in_array($key, self::IGNORE_FIELDS, true)
            || (!Feature::isActive('v6.8.0.0') && \in_array($key, self::FEATURE_GATED_IGNORE_FIELDS, true));
    }
}
