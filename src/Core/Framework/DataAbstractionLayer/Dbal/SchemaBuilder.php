<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Dbal;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\TableEditor;
use Doctrine\DBAL\Types\Types;
use Shopware\Core\Content\Cms\DataAbstractionLayer\Field\SlotConfigField;
use Shopware\Core\Content\Flow\DataAbstractionLayer\Field\FlowTemplateConfigField;
use Shopware\Core\Content\MeasurementSystem\Field\MeasurementUnitsField;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceField;
use Shopware\Core\Framework\ContentSystem\Layout\Field\RootAssociationListField;
use Shopware\Core\Framework\ContentSystem\Layout\Field\StoredElementListField;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityTranslationDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AutoIncrementField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BlobField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BreadcrumbField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CalculatedPriceField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CartPriceField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CashRoundingConfigField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ChildCountField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ChildrenAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ConfigJsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedByField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CronIntervalField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CustomFields;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateIntervalField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\EmailField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\EnumField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\CascadeDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Projected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\RestrictDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Runtime;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FloatField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ListField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\LockedField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\LongTextField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyIdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ObjectField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ParentAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ParentFkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\PasswordField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\PriceDefinitionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\PriceField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\RemoteAddressField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\SerializedField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StateMachineStateField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TaxFreeConfigField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TimeZoneField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TreeBreadcrumbField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TreeLevelField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TreePathField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedByField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VariantListingConfigField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionDataPayloadField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\WasModifiedByUserField;
use Shopware\Core\Framework\DataAbstractionLayer\MappingEntityDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\NumberRange\DataAbstractionLayer\NumberRangeField;

/**
 * @internal
 */
#[Package('framework')]
class SchemaBuilder
{
    /**
     * @var array<class-string<Field>, Types::*>
     */
    public static array $fieldMapping = [
        IdField::class => Types::BINARY,
        FkField::class => Types::BINARY,
        ParentFkField::class => Types::BINARY,
        VersionField::class => Types::BINARY,
        ReferenceVersionField::class => Types::BINARY,
        CreatedByField::class => Types::BINARY,
        UpdatedByField::class => Types::BINARY,
        StateMachineStateField::class => Types::BINARY,

        CreatedAtField::class => Types::DATETIME_IMMUTABLE,
        UpdatedAtField::class => Types::DATETIME_IMMUTABLE,
        DateTimeField::class => Types::DATETIME_IMMUTABLE,

        DateField::class => Types::DATE_IMMUTABLE,
        SerializedField::class => Types::JSON,
        CartPriceField::class => Types::JSON,
        CalculatedPriceField::class => Types::JSON,
        PriceField::class => Types::JSON,
        PriceDefinitionField::class => Types::JSON,
        JsonField::class => Types::JSON,
        ListField::class => Types::JSON,
        ConfigJsonField::class => Types::JSON,
        CustomFields::class => Types::JSON,
        BreadcrumbField::class => Types::JSON,
        CashRoundingConfigField::class => Types::JSON,
        ObjectField::class => Types::JSON,
        TaxFreeConfigField::class => Types::JSON,
        TreeBreadcrumbField::class => Types::JSON,
        VariantListingConfigField::class => Types::JSON,
        VersionDataPayloadField::class => Types::JSON,
        ManyToManyIdField::class => Types::JSON,
        SlotConfigField::class => Types::JSON,
        FlowTemplateConfigField::class => Types::JSON,
        CheapestPriceField::class => Types::BLOB,
        MeasurementUnitsField::class => Types::JSON,

        StoredElementListField::class => Types::JSON,
        RootAssociationListField::class => Types::JSON,

        ChildCountField::class => Types::INTEGER,
        IntField::class => Types::INTEGER,
        AutoIncrementField::class => Types::INTEGER,
        TreeLevelField::class => Types::INTEGER,

        BoolField::class => Types::BOOLEAN,
        LockedField::class => Types::BOOLEAN,
        WasModifiedByUserField::class => Types::BOOLEAN,

        PasswordField::class => Types::STRING,
        StringField::class => Types::STRING,
        TimeZoneField::class => Types::STRING,
        CronIntervalField::class => Types::STRING,
        DateIntervalField::class => Types::STRING,
        EmailField::class => Types::STRING,
        RemoteAddressField::class => Types::STRING,
        NumberRangeField::class => Types::STRING,

        BlobField::class => Types::BLOB,

        FloatField::class => Types::DECIMAL,

        TreePathField::class => Types::TEXT,
        LongTextField::class => Types::TEXT,
    ];

    /**
     * @var array{binary: array{length: 16, fixed: true}, boolean: array{default: 0}}
     */
    public static array $options = [
        Types::BINARY => [
            'length' => 16,
            'fixed' => true,
        ],

        Types::BOOLEAN => [
            'default' => 0,
        ],
    ];

    public function buildSchemaOfDefinition(EntityDefinition $definition): Table
    {
        $table = Table::editor()
            ->setUnquotedName($definition->getEntityName())
            ->setOptions(['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']);

        foreach ($definition->getFields() as $field) {
            if ($field->isAny([Runtime::class, Projected::class])) {
                continue;
            }

            if ($field instanceof AssociationField) {
                continue;
            }

            if ($field instanceof TranslatedField) {
                continue;
            }

            if (!$field instanceof StorageAware) {
                continue;
            }

            $table->addColumn($this->buildColumn($field, $definition));
        }

        /** @var array<non-empty-string> $primaryKeys */
        $primaryKeys = $definition->getPrimaryKeys()->fmap(static function (Field $field): ?string {
            if ($field instanceof StorageAware) {
                return $field->getStorageName();
            }

            return null;
        });

        if ($primaryKeys) {
            $pk = PrimaryKeyConstraint::editor();
            $pk->setUnquotedColumnNames(...array_values($primaryKeys));
            $table->setPrimaryKeyConstraint($pk->create());
        }

        $this->addForeignKeys($table, $definition);

        return $table->create();
    }

    /**
     * @return Types::*
     */
    private function getFieldType(Field $field): string
    {
        if ($field instanceof EnumField) {
            return $field->getType();
        }

        $type = null;
        $matchedClass = null;

        foreach (self::$fieldMapping as $class => $mappedType) {
            if (!$field instanceof $class) {
                continue;
            }

            // Unregistered field classes use the type of their closest mapped parent.
            if ($matchedClass !== null && !is_subclass_of($class, $matchedClass)) {
                continue;
            }

            $matchedClass = $class;
            $type = $mappedType;
        }

        if (!\is_string($type)) {
            throw DataAbstractionLayerException::fieldHasNoType($field->getPropertyName());
        }

        return $type;
    }

    private function buildColumn(Field&StorageAware $field, EntityDefinition $definition): Column
    {
        $type = $this->getFieldType($field);
        $options = self::$options[$type] ?? [];
        $storageName = $field->getStorageName();
        \assert($storageName !== '');

        $column = Column::editor()
            ->setUnquotedName($storageName)
            ->setTypeName($type)
            ->setFixed($options['fixed'] ?? false)
            ->setLength($options['length'] ?? null)
            ->setDefaultValue($options['default'] ?? null)
            ->setNotNull($field->is(Required::class) && !$field instanceof UpdatedAtField && !$field instanceof ReferenceVersionField);

        if (\array_key_exists($field->getPropertyName(), $definition->getDefaults())) {
            $column->setDefaultValue($definition->getDefaults()[$field->getPropertyName()]);
        }

        if ($field instanceof StringField) {
            $column->setLength($field->getMaxLength());
        }

        if ($field instanceof AutoIncrementField) {
            $column->setAutoincrement(true)->setNotNull(true);
        }

        if ($field instanceof FloatField) {
            $column->setPrecision(10)->setScale(2);
        }

        return $column->create();
    }

    private function addForeignKeys(TableEditor $table, EntityDefinition $definition): void
    {
        $fields = $definition->getFields()->filter(
            static function (Field $field): bool {
                if ($field instanceof ManyToOneAssociationField
                    || ($field instanceof OneToOneAssociationField && $field->getStorageName() !== 'id')) {
                    return true;
                }

                return false;
            }
        );

        $referenceVersionFields = $definition->getFields()->filterInstance(ReferenceVersionField::class);

        foreach ($fields as $field) {
            if (!$field instanceof ManyToOneAssociationField && !$field instanceof OneToOneAssociationField) {
                continue;
            }

            $reference = $field->getReferenceDefinition();

            $hasOneToMany = $definition->getFields()->filter(static function (Field $field) use ($reference): bool {
                if (!$field instanceof OneToManyAssociationField) {
                    return false;
                }
                if ($field instanceof ChildrenAssociationField) {
                    return false;
                }

                return $field->getReferenceDefinition() === $reference;
            })->count() > 0;

            // skip foreign key to prevent bidirectional foreign key
            if ($hasOneToMany) {
                continue;
            }

            $storageName = $field->getStorageName();
            $referenceField = $field->getReferenceField();
            \assert($storageName !== '' && $referenceField !== '');
            $foreignKey = ForeignKeyConstraint::editor()
                ->setUnquotedName(\substr(\sprintf('fk__%s__%s', $definition->getEntityName(), $storageName), 0, 64))
                ->setUnquotedReferencingColumnNames($storageName)
                ->setUnquotedReferencedTableName($reference->getEntityName())
                ->setUnquotedReferencedColumnNames($referenceField)
                ->setOnUpdateAction(ReferentialAction::CASCADE);

            if ($reference->isVersionAware()) {
                $versionField = null;

                foreach ($referenceVersionFields as $referenceVersionField) {
                    if (!$referenceVersionField instanceof ReferenceVersionField) {
                        continue;
                    }
                    if ($referenceVersionField->getVersionReferenceDefinition() === $reference) {
                        $versionField = $referenceVersionField;

                        break;
                    }
                }

                if ($field instanceof ParentAssociationField) {
                    $versionColumn = 'version_id';
                } else {
                    if ($versionField === null) {
                        throw DataAbstractionLayerException::versionFieldNotFound($field->getPropertyName());
                    }

                    $versionColumn = $versionField->getStorageName();
                    \assert($versionColumn !== '');
                }

                $foreignKey->addUnquotedReferencingColumnName($versionColumn)
                    ->addUnquotedReferencedColumnName('version_id');
            }

            if ($field->is(CascadeDelete::class)) {
                $delete = ReferentialAction::CASCADE;
            } elseif ($field->is(RestrictDelete::class)) {
                $delete = ReferentialAction::RESTRICT;
            } elseif ($definition instanceof EntityTranslationDefinition || $definition instanceof MappingEntityDefinition) {
                // Translation and mapping rows are owned by the entities they reference and their key columns are NOT NULL, so SET NULL is invalid there. Delete them together with the referenced entity instead.
                $delete = ReferentialAction::CASCADE;
            } else {
                $delete = ReferentialAction::SET_NULL;
            }

            $table->addForeignKeyConstraint($foreignKey->setOnDeleteAction($delete)->create());
        }
    }
}
