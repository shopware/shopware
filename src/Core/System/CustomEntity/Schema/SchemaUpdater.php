<?php declare(strict_types=1);

namespace Shopware\Core\System\CustomEntity\Schema;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableEditor;
use Doctrine\DBAL\Types\Types;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\CustomEntity\CustomEntityException;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;

/**
 * @internal
 *
 * @phpstan-type CustomEntityField array{name: non-empty-string, type: string, required?: bool, translatable?: bool, reference: string, inherited?: bool, onDelete: string, storeApiAware?: bool, ignoreMissingReference?: bool, default?: mixed}
 */
#[Package('framework')]
class SchemaUpdater
{
    final public const TABLE_PREFIX = 'custom_entity_';

    final public const SHORTHAND_TABLE_PREFIX = 'ce_';

    private const COMMENT = 'custom-entity-element';

    public function __construct(private readonly CustomEntityNameValidator $nameValidator)
    {
    }

    /**
     * @param list<array{name: string, fields: string}> $customEntities
     */
    public function applyCustomEntities(Schema $schema, array $customEntities): Schema
    {
        $tables = [];

        foreach ($customEntities as $customEntity) {
            $entityName = $customEntity['name'];

            $fields = \json_decode($customEntity['fields'], true, 512, \JSON_THROW_ON_ERROR);

            if (!\str_starts_with($entityName, self::TABLE_PREFIX) && !\str_starts_with($entityName, self::SHORTHAND_TABLE_PREFIX)) {
                throw CustomEntityException::wrongTablePrefix(
                    $entityName,
                    [self::TABLE_PREFIX, self::SHORTHAND_TABLE_PREFIX]
                );
            }

            $this->nameValidator->validate($entityName, $this->fieldNames($fields));

            $tables[$entityName] = $fields;
        }

        $changes = new CustomEntitySchema($schema);
        foreach ($tables as $name => $fields) {
            $this->defineTable($changes, $name, $fields);
        }

        // All primary keys must be defined before calling addAssociationFields
        foreach ($tables as $name => $fields) {
            $this->addAssociationFields($changes, $name, $fields);
        }

        return $changes->create();
    }

    /**
     * @return list<string>
     */
    private function fieldNames(mixed $fields): array
    {
        \assert(\is_array($fields) && \array_is_list($fields));

        return array_map(static fn (array $field): string => (string) $field['name'], $fields);
    }

    /**
     * @param CustomEntityField $field
     */
    private function isAssociation(array $field): bool
    {
        $associations = ['many-to-one', 'one-to-many', 'many-to-many', 'one-to-one'];

        return \in_array($field['type'], $associations, true);
    }

    /**
     * @param non-empty-string $name
     * @param list<CustomEntityField> $fields
     */
    private function defineTable(CustomEntitySchema $schema, string $name, array $fields): void
    {
        $table = $schema->editTable($name);

        // Id columns do not need to be defined in the .xml, we do this automatically
        $table->addColumn($this->binaryColumn('id'));

        $pk = PrimaryKeyConstraint::editor();
        $pk->setQuotedColumnNames('id');
        $table->setPrimaryKeyConstraint($pk->create());

        // important: we add a `comment` to the table. This allows us to identify the custom entity modifications when run the cleanup
        $table->setComment(self::COMMENT);

        // we have to add only fields, which are not marked as translated
        $filtered = array_filter($fields, static fn (array $field): bool => ($field['translatable'] ?? false) === false);

        $filtered = array_filter($filtered, fn (array $field): bool => !$this->isAssociation($field));

        $this->addColumns($schema, $name, $filtered);

        $translated = array_filter($fields, static fn (array $field) => $field['translatable'] ?? false);

        if ($translated === []) {
            return;
        }
        $languageTable = $schema->getTable('language');
        $translationName = $name . '_translation';

        $translation = $schema->editTable($translationName);
        $translation->setComment(self::COMMENT);
        $translation->addColumn($this->binaryColumn($name . '_id'));
        $translation->addColumn($this->binaryColumn('language_id'));

        $pk = PrimaryKeyConstraint::editor();
        $pk->setQuotedColumnNames($name . '_id', 'language_id');
        $translation->setPrimaryKeyConstraint($pk->create());

        $fk = substr('fk_ce_' . $translationName . '_root', 0, 64);
        $this->addForeignKey($translation, $schema->getTable($name)->getObjectName(), [$name . '_id'], ['id'], ReferentialAction::CASCADE, $fk);

        $fk = substr('fk_ce_' . $translationName . '_language_id', 0, 64);
        $this->addForeignKey($translation, $languageTable->getObjectName(), ['language_id'], ['id'], ReferentialAction::CASCADE, $fk);

        $this->addColumns($schema, $translationName, $translated);
    }

    /**
     * @param non-empty-string $name
     * @param list<CustomEntityField> $fields
     */
    private function addAssociationFields(CustomEntitySchema $schema, string $name, array $fields): void
    {
        $filtered = array_filter($fields, fn (array $field): bool => $this->isAssociation($field));
        $this->addColumns($schema, $name, $filtered);
    }

    /**
     * @param non-empty-string $name
     * @param array<CustomEntityField> $fields
     */
    private function addColumns(CustomEntitySchema $schema, string $name, array $fields): void
    {
        $table = $schema->editTable($name);

        $onDelete = [
            'set-null' => ReferentialAction::SET_NULL,
            'cascade' => ReferentialAction::CASCADE,
            'restrict' => ReferentialAction::RESTRICT,
        ];

        $current = $schema->getTable($name);
        if (!$current->hasColumn('created_at')) {
            $table->addColumn(Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(true)->create());
        }

        if (!$current->hasColumn('updated_at')) {
            $table->addColumn(Column::editor()->setUnquotedName('updated_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create());
        }

        foreach ($fields as $field) {
            $required = $field['required'] ?? false;

            switch ($field['type']) {
                case 'int':
                case 'bool':
                case 'float':
                case 'string':
                case 'email':
                case 'text':
                case 'date':
                case 'json':
                case 'price':
                    $column = Column::editor()->setUnquotedName($field['name'])->setNotNull($required);
                    $column = match ($field['type']) {
                        'int' => $column->setTypeName(Types::INTEGER)->setUnsigned(true),
                        'bool' => $column->setTypeName(Types::BOOLEAN),
                        'float' => $column->setTypeName(Types::FLOAT),
                        'string', 'email' => $column->setTypeName(Types::STRING)->setLength(255),
                        'text' => $column->setTypeName(Types::TEXT),
                        'date' => $column->setTypeName(Types::DATETIME_IMMUTABLE),
                        default => $column->setTypeName(Types::JSON),
                    };
                    $table->addColumn($column->create());

                    break;
                case 'many-to-many':
                    $skipAssociationCreation = $this->skipAssociationCreation($schema, $field);
                    if ($skipAssociationCreation) {
                        continue 2;
                    }

                    // build mapping table name: `custom_entity_blog_products`
                    $mappingName = implode('_', [$name, $field['name']]);

                    // already defined?
                    if ($schema->hasTable($mappingName)) {
                        continue 2;
                    }

                    $referenceName = $field['reference'];
                    $reference = $schema->getTable($referenceName);

                    $mapping = $schema->editTable($mappingName);

                    // important: we add a `comment` to the table. This allows us to identify the custom entity modifications when run the cleanup
                    $mapping->setComment(self::COMMENT);

                    // add source id column: `custom_entity_blog_id`
                    $mapping->addColumn($this->binaryColumn(self::id($name)));

                    // add reference id column: `product_id`
                    $mapping->addColumn($this->binaryColumn(self::id($referenceName)));

                    $this->addInheritanceColumn($schema, $name, $field);

                    if (!$reference->hasColumn('version_id')) {
                        // version aware table needs a compound primary key (id, version_id)
                        $pk = PrimaryKeyConstraint::editor();
                        $pk->setQuotedColumnNames(self::id($name), self::id($referenceName));
                        $mapping->setPrimaryKeyConstraint($pk->create());

                        // add foreign key to source table (custom_entity_blog.id <=> custom_entity_blog_products.custom_entity_blog_id), add cascade delete for both
                        $fkName = substr('fk_ce_' . $mappingName . '_' . $name, 0, 64);
                        $this->addForeignKey($mapping, $current->getObjectName(), [self::id($name)], ['id'], ReferentialAction::CASCADE, $fkName);

                        // add foreign key to reference table (product.id <=> custom_entity_blog_products.product_id), add cascade delete for both
                        $fkName = substr('fk_ce_' . $mappingName . '_' . $referenceName, 0, 64);
                        $this->addForeignKey($mapping, $reference->getObjectName(), [self::id($referenceName)], ['id'], ReferentialAction::CASCADE, $fkName);

                        break;
                    }

                    $mapping->addColumn($this->binaryColumn($referenceName . '_version_id'));

                    // primary key is build with source_id, reference_id, reference_version_id
                    $pk = PrimaryKeyConstraint::editor();
                    $pk->setQuotedColumnNames(self::id($name), self::id($referenceName), $referenceName . '_version_id');
                    $mapping->setPrimaryKeyConstraint($pk->create());

                    // add foreign key to source table (custom_entity_blog.id <=> custom_entity_blog_products.custom_entity_blog_id), add cascade delete for both
                    $fkName = substr('fk_ce_' . $mappingName . '_' . $name, 0, 64);
                    $this->addForeignKey($mapping, $current->getObjectName(), [self::id($name)], ['id'], ReferentialAction::CASCADE, $fkName);

                    // add foreign key to reference table (product.id <=> custom_entity_blog_products.product_id), add cascade delete for both
                    $fkName = substr('fk_ce_' . $mappingName . '_' . $referenceName, 0, 64);
                    $this->addForeignKey($mapping, $reference->getObjectName(), [self::id($referenceName), $referenceName . '_version_id'], ['id', 'version_id'], ReferentialAction::CASCADE, $fkName);

                    break;
                case 'many-to-one':
                case 'one-to-one':
                    $skipAssociationCreation = $this->skipAssociationCreation($schema, $field);
                    if ($skipAssociationCreation) {
                        continue 2;
                    }

                    // first add foreign key column to custom entity table: `top_seller_id`
                    $table->addColumn($this->binaryColumn(self::id($field['name']), $required));

                    // now check for on-delete foreign key configuration (cascade, restrict, set-null)
                    $deleteAction = $onDelete[$field['onDelete']];

                    // add inheritance column which matches the association name: `product.customEntityBlogTopSeller`
                    $this->addInheritanceColumn($schema, $name, $field);

                    // check for version support and consider version id in foreign key
                    $reference = $schema->getTable($field['reference']);
                    if ($reference->hasColumn('version_id')) {
                        $table->addColumn($this->binaryColumn($field['name'] . '_version_id', $required));
                        $fkName = substr('fk_ce_' . $name . '_' . $field['name'], 0, 64);
                        $this->addForeignKey($table, $reference->getObjectName(), [self::id($field['name']), $field['name'] . '_version_id'], ['id', 'version_id'], $deleteAction, $fkName);

                        break;
                    }

                    // add foreign key to reference table
                    $fkName = substr('fk_ce_' . $name . '_' . $field['name'], 0, 64);
                    $this->addForeignKey($table, $reference->getObjectName(), [self::id($field['name'])], ['id'], $deleteAction, $fkName);

                    break;

                case 'one-to-many':
                    $skipAssociationCreation = $this->skipAssociationCreation($schema, $field);
                    if ($skipAssociationCreation) {
                        continue 2;
                    }

                    $reference = $schema->getTable($field['reference']);
                    $foreignKey = $name . '_' . self::id($field['name']);
                    if ($reference->hasColumn($foreignKey)) {
                        continue 2;
                    }

                    // now check for on-delete foreign key configuration (cascade, restrict, set-null)
                    $deleteAction = $onDelete[$field['onDelete']];

                    // important: we add a `comment` to the column. This allows us to identify the custom entity modification in sw-core tables when run the cleanup
                    $editor = $schema->editTable($field['reference']);
                    $editor->addColumn($this->binaryColumn($foreignKey, $required, self::COMMENT));

                    // build foreign key with special naming. This allows us to identify the custom entity modification in sw-core tables when run the cleanup
                    $fk = substr('fk_ce_' . $reference->getObjectName()->getUnqualifiedName()->getValue() . '_' . $foreignKey, 0, 64);
                    $this->addForeignKey($editor, $current->getObjectName(), [$foreignKey], ['id'], $deleteAction, $fk);

                    // add inheritance column which matches the association name: `product.customEntityBlogTopSeller`
                    $this->addInheritanceColumn($schema, $name, $field);

                    break;
            }
        }
    }

    /**
     * @param non-empty-string $entity
     * @param CustomEntityField $field
     */
    private function addInheritanceColumn(CustomEntitySchema $schema, string $entity, array $field): void
    {
        if (!($field['inherited'] ?? false) || !$schema->getTable($field['reference'])->hasColumn('version_id')) {
            return;
        }

        $name = self::kebabCaseToCamelCase($entity . '_' . $field['name']);

        \assert($name !== '');
        $schema->editTable($field['reference'])->addColumn($this->binaryColumn($name, false, self::COMMENT));
    }

    /**
     * @param non-empty-string $name
     */
    private function binaryColumn(string $name, bool $required = true, string $comment = ''): Column
    {
        return Column::editor()->setUnquotedName($name)->setTypeName(Types::BINARY)
            ->setLength(16)->setFixed(true)->setNotNull($required)->setComment($comment)->create();
    }

    /**
     * @param non-empty-list<non-empty-string> $columns
     * @param non-empty-list<non-empty-string> $referencedColumns
     * @param non-empty-string $name
     */
    private function addForeignKey(TableEditor $table, OptionallyQualifiedName $reference, array $columns, array $referencedColumns, ReferentialAction $onDelete, string $name): void
    {
        $table->addForeignKeyConstraint(ForeignKeyConstraint::editor()
            ->setUnquotedName($name)
            ->setUnquotedReferencingColumnNames(...$columns)
            ->setReferencedTableName($reference)
            ->setUnquotedReferencedColumnNames(...$referencedColumns)
            ->setOnUpdateAction(ReferentialAction::CASCADE)
            ->setOnDeleteAction($onDelete)
            ->create());
    }

    private static function kebabCaseToCamelCase(string $string): string
    {
        return (new CamelCaseToSnakeCaseNameConverter())->denormalize(str_replace('-', '_', $string));
    }

    /**
     * @return non-empty-string
     */
    private static function id(string $name): string
    {
        return $name . '_id';
    }

    /**
     * @param CustomEntityField $field
     */
    private function skipAssociationCreation(CustomEntitySchema $schema, array $field): bool
    {
        $referenceName = $field['reference'];
        $ignoreMissingReference = $field['ignoreMissingReference'] ?? false;

        if (!$schema->hasTable($referenceName)) {
            if ($ignoreMissingReference) {
                return true;
            }
            // throw exception right away if the reference table does not exist and the ignoreMissingReference attribute is false
            throw CustomEntityException::associationReferenceTableNotFound($referenceName);
        }

        return false;
    }
}
