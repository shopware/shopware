<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Dbal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Exception\UnmappedFieldException;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\FieldAccessorBuilder\JsonFieldAccessorBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\FieldAccessorBuilder\NonInheritedFieldAccessorBuilderInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\FieldResolver\FieldResolverContext;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiCriteriaAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Inherited;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Projected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\CriteriaPartInterface;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * This class acts only as helper/common class for all dbal operations for entity definitions.
 * It knows how an association should be joined, how a parent-child inheritance should act, how translation chains work, ...
 *
 * @internal
 */
#[Package('framework')]
class EntityDefinitionQueryHelper
{
    final public const HAS_TO_MANY_JOIN = 'has_to_many_join';

    private const MAX_ESCAPED_CACHE_SIZE = 4096;

    private const MAX_ESCAPED_IDENTIFIER_LENGTH = 128;

    private const SAFE_IDENTIFIER_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_.#';

    private const SAFE_JSON_PATH_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_.#-"';

    /**
     * @var array<string, string>
     */
    private static array $escapedCache = [];

    public static function escape(string $string): string
    {
        if (isset(self::$escapedCache[$string])) {
            return self::$escapedCache[$string];
        }

        if (!self::isValidIdentifier($string)) {
            throw DataAbstractionLayerException::invalidIdentifier($string);
        }

        $escaped = '`' . $string . '`';

        if (\strlen($string) > self::MAX_ESCAPED_IDENTIFIER_LENGTH) {
            return $escaped;
        }

        if (\count(self::$escapedCache) >= self::MAX_ESCAPED_CACHE_SIZE) {
            self::$escapedCache = [];
        }

        return self::$escapedCache[$string] = $escaped;
    }

    /**
     * Guards identifiers that escape() wraps in backticks and reflects into SQL, such as aggregation
     * names chosen by the API client. Until PHP 8.4 the PDO MySQL emulated-prepare scanner ignores
     * backtick quoting, so a quote, a comment marker (double-dash or the slash-star block comment) or
     * a placeholder character (question mark, colon) inside the alias can desync placeholder parsing
     * and enable SQL injection. Those, plus the backtick and backslash that would break the quoting
     * outright, the semicolon, and control characters, are rejected.
     */
    public static function isValidIdentifier(string $identifier): bool
    {
        if (\strspn($identifier, self::SAFE_IDENTIFIER_CHARS) === \strlen($identifier)) {
            return true;
        }

        // `#` is intentionally absent: the pre-PHP-8.4 PDO emulated-prepare scanner does not treat it as a comment,
        // and it's can't desync scanner (validated during testing). Also core relies on # as a delimiter in few places
        // (see self::addTranslationSelect or EntityReader).
        if (\strpbrk($identifier, '`?:\'"\\;') !== false) {
            return false;
        }

        if (str_contains($identifier, '--') || str_contains($identifier, '/*') || str_contains($identifier, '*/')) {
            return false;
        }

        return preg_match('/\p{Cc}/u', $identifier) === 0;
    }

    /**
     * Guards a JSON path segment before it is embedded as an SQL string literal (via JSON_EXTRACT).
     * Because quote() wraps the path, it is harmless on its own and only matters as the closing half
     * of a block comment an identifier opened elsewhere, so only the slash-star block-comment markers
     * and control characters are rejected.
     */
    public static function isValidJsonPath(string $path): bool
    {
        if (\strspn($path, self::SAFE_JSON_PATH_CHARS) === \strlen($path)) {
            return true;
        }

        if (str_contains($path, '/*') || str_contains($path, '*/')) {
            return false;
        }

        return preg_match('/\p{Cc}/u', $path) === 0;
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed. Use {@see TableHelper::columnExists} instead
     *
     * @param non-empty-string $table
     */
    public static function columnExists(Connection $connection, string $table, string $column): bool
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0', 'Use TableHelper::columnExists instead')
        );

        $exists = $connection->fetchOne(
            'SHOW COLUMNS FROM ' . self::escape($table) . ' WHERE `Field` LIKE :column',
            ['column' => $column]
        );

        return $exists !== false;
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed as it is unused
     */
    public static function columnIsNullable(Connection $connection, string $table, string $column): bool
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0')
        );

        $exists = $connection->fetchOne(
            'SHOW COLUMNS FROM ' . self::escape($table) . ' WHERE `Field` LIKE :column AND `Null` = "YES"',
            ['column' => $column]
        );

        return $exists !== false;
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed. Use {@see TableHelper::tableExists} instead
     */
    public static function tableExists(Connection $connection, string $table): bool
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0', 'Use TableHelper::tableExists instead')
        );

        return $connection->fetchOne('SHOW TABLES LIKE :table', ['table' => $table]) !== false;
    }

    /**
     * Removes `extensions` segments during entity traversal and preserves the suffix of a resolved value field.
     * Field-access validation and SQL construction must share this normalization.
     */
    public static function removeExtensionPathSegments(string $accessor, EntityDefinition $definition, ?string $root = null): string
    {
        if (!str_contains($accessor, 'extensions')) {
            return $accessor;
        }

        $root ??= $definition->getEntityName();
        $prefix = str_starts_with($accessor, $root . '.') ? $root . '.' : '';
        $parts = explode('.', substr($accessor, \strlen($prefix)));

        foreach ($parts as $index => $part) {
            if ($part === 'extensions') {
                unset($parts[$index]);

                continue;
            }

            if ($prefix === '' && $part === $root && $index === array_key_first($parts)) {
                continue;
            }

            $field = $definition->getFields()->get($part);
            if ($field === null) {
                continue;
            }

            if (!$field instanceof AssociationField) {
                // Association traversal ends here, so any remaining `extensions` keys stay in the accessor.
                break;
            }

            $definition = $field instanceof ManyToManyAssociationField ? $field->getToManyReferenceDefinition() : $field->getReferenceDefinition();
        }

        return $prefix . implode('.', $parts);
    }

    /**
     * @return array<Field>
     */
    public static function getFieldsOfAccessor(EntityDefinition $definition, string $accessor, bool $resolveTranslated = true): array
    {
        $parts = explode('.', self::removeExtensionPathSegments($accessor, $definition));
        if ($definition->getEntityName() === $parts[0]) {
            array_shift($parts);
        }

        $accessorFields = [];

        $source = $definition;

        foreach ($parts as $part) {
            $fields = $source->getFields();
            $field = $fields->get($part);

            // continue if the current part is not a real field to allow access on collections
            if (!$field) {
                continue;
            }

            if ($field instanceof TranslatedField && $resolveTranslated) {
                $source = $source->getTranslationDefinition();
                \assert($source instanceof EntityDefinition);
                $fields = $source->getFields();
                $accessorFields[] = $fields->get($part);

                continue;
            }

            if ($field instanceof TranslatedField && !$resolveTranslated) {
                $accessorFields[] = $field;

                continue;
            }

            $accessorFields[] = $field;

            if (!$field instanceof AssociationField) {
                break;
            }

            $source = $field->getReferenceDefinition();
            if ($field instanceof ManyToManyAssociationField) {
                $source = $field->getToManyReferenceDefinition();
            }
        }

        return \array_values(\array_filter($accessorFields));
    }

    public static function validateFieldIsApiAware(Field $field, string $accessor, Context $context): void
    {
        if ($field->is(ApiCriteriaAware::class)) {
            return;
        }

        $flag = $field->getFlag(ApiAware::class);
        if ($flag === null || !$flag->isSourceAllowed($context->getSource()::class)) {
            throw DataAbstractionLayerException::accessorNotAllowedInApiScope($accessor);
        }
    }

    /**
     * Partial field selections load associations along the accessor path.
     * Scalar field visibility remains enforced by the response encoder.
     */
    public static function validateFieldsAccessorIsApiAware(EntityDefinition $definition, string $accessor, Context $context): void
    {
        foreach (self::getFieldsOfAccessor($definition, $accessor) as $field) {
            if ($field instanceof AssociationField) {
                self::validateFieldIsApiAware($field, $field->getPropertyName(), $context);
            }
        }
    }

    /**
     * Resolves the definition of the provided field name.
     * For e.g:
     * `product.name` => returns ProductDefinition
     * `product.unit.shortCode` => returns UnitDefinition
     */
    public static function getAssociatedDefinition(EntityDefinition $rootDefinition, string $field): EntityDefinition
    {
        $fields = self::getFieldsOfAccessor($rootDefinition, $field, false);

        array_pop($fields);
        $field = array_pop($fields);

        if ($field === null) {
            return $rootDefinition;
        }

        if ($field instanceof ManyToManyAssociationField) {
            return $field->getToManyReferenceDefinition();
        }

        if ($field instanceof AssociationField) {
            return $field->getReferenceDefinition();
        }

        return $rootDefinition;
    }

    /**
     * Returns the field instance of the provided fieldName.
     *
     * @example
     *
     * fieldName => 'product.name'
     * Returns the (new TranslatedField('name')) declaration
     *
     * Allows additionally nested referencing
     *
     * fieldName => 'category.products.name'
     * Returns as well the above field definition
     */
    public static function getField(string $fieldName, EntityDefinition $definition, string $root, bool $resolveTranslated = true): ?Field
    {
        $original = $fieldName;
        $prefix = $root . '.';

        if (mb_strpos($fieldName, $prefix) === 0) {
            $fieldName = mb_substr($fieldName, mb_strlen($prefix));
        } else {
            $original = $prefix . $original;
        }

        $fields = $definition->getFields();

        $isAssociation = mb_strpos($fieldName, '.') !== false;

        if (!$isAssociation && $fields->has($fieldName)) {
            $field = $fields->get($fieldName);
        } else {
            $associationKey = explode('.', $fieldName);
            $associationKey = array_shift($associationKey);

            $field = $fields->get($associationKey);
        }

        if ($field instanceof TranslatedField && $resolveTranslated) {
            return self::getTranslatedField($definition, $field);
        }
        if ($field instanceof TranslatedField) {
            return $field;
        }

        if (!$field instanceof AssociationField) {
            return $field;
        }

        $referenceDefinition = $field->getReferenceDefinition();
        if ($field instanceof ManyToManyAssociationField) {
            $referenceDefinition = $field->getToManyReferenceDefinition();
        }

        return static::getField(
            $original,
            $referenceDefinition,
            $root . '.' . $field->getPropertyName(),
            $resolveTranslated
        );
    }

    /**
     * Builds the sql field accessor for the provided field.
     *
     * @example
     *
     * fieldName => product.taxId
     * root      => product
     * returns   => `product`.`tax_id`
     *
     * This function is also used for complex field accessors like JsonArray Field, JsonObject fields.
     * It considers the translation and parent-child inheritance.
     *
     * fieldName => product.name
     * root      => product
     * return    => COALESCE(`product.translation`.`name`,`product.parent.translation`.`name`)
     *
     * @throws UnmappedFieldException
     */
    public function getFieldAccessor(string $fieldName, EntityDefinition $definition, string $root, Context $context): string
    {
        [$field, $definition, $root, $accessor] = $this->resolveFieldAccessor($fieldName, $definition, $root);

        return $this->buildInheritedAccessor($field, $root, $definition, $context, $accessor);
    }

    /**
     * @return array{string, bool} SQL accessor and whether it reads a JSON datetime
     */
    public function getFieldAccessorForComparison(string $fieldName, EntityDefinition $definition, string $root, Context $context): array
    {
        [$field, $definition, $root, $accessor] = $this->resolveFieldAccessor($fieldName, $definition, $root);
        $select = $this->buildInheritedAccessor($field, $root, $definition, $context, $accessor);

        if ($field instanceof TranslatedField) {
            $field = self::getTranslatedField($definition, $field);
        }

        // Building the accessor loads the property mapping for custom fields.
        $builder = $field->getAccessorBuilder();

        return [$select, $builder instanceof JsonFieldAccessorBuilder && $builder->isDateTimeAccessor($field, $accessor)];
    }

    public static function getAssociationPath(string $accessor, EntityDefinition $definition): ?string
    {
        $fields = self::getFieldsOfAccessor($definition, $accessor);

        $path = [];
        foreach ($fields as $field) {
            if (!$field instanceof AssociationField) {
                break;
            }
            $path[] = $field->getPropertyName();
        }

        if ($path === []) {
            return null;
        }

        return implode('.', $path);
    }

    public static function getRoot(string $accessor, EntityDefinition $definition): ?string
    {
        $association = self::getAssociationPath($accessor, $definition);

        return $association ? explode('.', $association)[0] : null;
    }

    /**
     * Creates the basic root query for the provided entity definition and application context.
     * It considers the current context version.
     */
    public function getBaseQuery(QueryBuilder $query, EntityDefinition $definition, Context $context): QueryBuilder
    {
        $table = $definition->getEntityName();

        $query->from(self::escape($table));

        $useVersionFallback // only applies for versioned entities
            = $definition->isVersionAware()
            // only add live fallback if the current version isn't the live version
            && $context->getVersionId() !== Defaults::LIVE_VERSION
            // sub entities have no live fallback
            && $definition->getParentDefinition() === null;

        if ($useVersionFallback) {
            $this->joinVersion($query, $definition, $definition->getEntityName(), $context);
        } elseif ($definition->isVersionAware()) {
            $versionIdField = array_filter(
                $definition->getPrimaryKeys()->getElements(),
                static fn (Field $f): bool => $f instanceof VersionField || $f instanceof ReferenceVersionField
            );

            if (!$versionIdField) {
                throw DataAbstractionLayerException::missingVersionField($definition->getClass());
            }

            $versionIdField = array_shift($versionIdField);

            $query->andWhere(self::escape($table) . '.' . self::escape($versionIdField->getStorageName()) . ' = :version');
            $query->setParameter('version', Uuid::fromHexToBytes($context->getVersionId()));
        }

        return $query;
    }

    /**
     * Used for dynamic sql joins. In case that the given fieldName is unknown or event nested with multiple association
     * roots, the function can resolve each association part of the field name, even if one part of the fieldName contains a translation or event inherited data field.
     */
    public function resolveAccessor(
        string $accessor,
        EntityDefinition $definition,
        string $root,
        QueryBuilder $query,
        Context $context,
        ?CriteriaPartInterface $criteriaPart = null
    ): void {
        $accessor = self::removeExtensionPathSegments($accessor, $definition, $root);

        $parts = explode('.', $accessor);

        if ($parts[0] === $root) {
            unset($parts[0]);
        }

        $alias = $root;

        $path = [$root];

        $rootDefinition = $definition;

        foreach ($parts as $part) {
            $field = $definition->getFields()->get($part);

            if ($field === null) {
                return;
            }

            $resolver = $field->getResolver();
            if ($resolver === null) {
                continue;
            }

            if ($field instanceof AssociationField) {
                $path[] = $field->getPropertyName();
            }

            $currentPath = implode('.', $path);
            $resolverContext = new FieldResolverContext($currentPath, $alias, $field, $definition, $rootDefinition, $query, $context, $criteriaPart);

            $alias = $this->callResolver($resolverContext);

            if (!$field instanceof AssociationField) {
                return;
            }

            $definition = $field->getReferenceDefinition();
            if ($field instanceof ManyToManyAssociationField) {
                $definition = $field->getToManyReferenceDefinition();
            }

            if ($definition->isInheritanceAware() && $context->considerInheritance() && $parent = $definition->getField('parent')) {
                $resolverContext = new FieldResolverContext($currentPath, $alias, $parent, $definition, $rootDefinition, $query, $context, $criteriaPart);

                $this->callResolver($resolverContext);
            }
        }
    }

    public function resolveField(Field $field, EntityDefinition $definition, string $root, QueryBuilder $query, Context $context): void
    {
        $resolver = $field->getResolver();

        if ($resolver === null) {
            return;
        }

        $resolver->join(new FieldResolverContext($root, $root, $field, $definition, $definition, $query, $context, null));
    }

    /**
     * Adds the full translation select part to the provided sql query.
     * Considers the parent-child inheritance and provided context language inheritance.
     * The raw parameter allows to skip the parent-child inheritance.
     *
     * @param array<string, mixed> $partial
     */
    /**
     * @param array<string, mixed> $partial
     * @param list<string> $excludedFields
     */
    public function addTranslationSelect(string $root, EntityDefinition $definition, QueryBuilder $query, Context $context, array $partial = [], array $excludedFields = []): void
    {
        $translationDefinition = $definition->getTranslationDefinition();

        if (!$translationDefinition) {
            return;
        }

        $fields = $translationDefinition->getFields()->filter(
            static fn (Field $field): bool => $field instanceof StorageAware
                && $definition->getFields()->get($field->getPropertyName()) instanceof TranslatedField,
        );
        if ($partial !== []) {
            $fields = $fields->filter(static fn (Field $field): bool => isset($partial[$field->getPropertyName()]));
        }
        if ($excludedFields !== []) {
            // honor Criteria::excludeFields() for translated columns (e.g. product description)
            $fields = $fields->filter(static fn (Field $field): bool => !\in_array($field->getPropertyName(), $excludedFields, true));
        }

        $translationChain = self::buildTranslationChain(
            $root,
            $context,
            includeParent: $definition->isInheritanceAware() && $context->considerInheritance(),
        );

        foreach ($fields as $field) {
            $selects = [];
            foreach ($translationChain as $select) {
                $vars = [
                    '#root#' => $select,
                    '#field#' => $field->getPropertyName(),
                ];
                $select = str_replace(
                    array_keys($vars),
                    array_values($vars),
                    self::escape('#root#.#field#'),
                );

                $query->addSelect($select);
                $selects[] = $select;
            }

            $selects = array_unique($selects);

            if (\count($selects) === 1) {
                $query->addSelect(\sprintf('%s as %s', $selects[0], self::escape($root . '.' . $field->getPropertyName())));

                continue;
            }

            // add selection for resolved parent-child and language inheritance
            $query->addSelect(
                \sprintf('COALESCE(%s)', implode(',', $selects)) . ' as '
                . self::escape($root . '.' . $field->getPropertyName())
            );
        }
    }

    public function joinVersion(QueryBuilder $query, EntityDefinition $definition, string $root, Context $context): void
    {
        $table = $definition->getEntityName();
        $versionRoot = $root . '_version';

        $query->andWhere(
            str_replace(
                ['#root#', '#table#', '#version#'],
                [self::escape($root), self::escape($table), self::escape($versionRoot)],
                '#root#.version_id = COALESCE(
                    (SELECT DISTINCT version_id FROM #table# AS #version# WHERE #version#.`id` = #root#.`id` AND `version_id` = :version),
                    :liveVersion
                )'
            )
        );

        $query->setParameter('liveVersion', Uuid::fromHexToBytes(Defaults::LIVE_VERSION));
        $query->setParameter('version', Uuid::fromHexToBytes($context->getVersionId()));
    }

    public static function getTranslatedField(EntityDefinition $definition, TranslatedField $translatedField): Field
    {
        $translationDefinition = $definition->getTranslationDefinition();

        if ($translationDefinition === null) {
            throw DataAbstractionLayerException::noTranslationDefinition($definition->getEntityName());
        }

        $field = $translationDefinition->getFields()->get($translatedField->getPropertyName());

        if (!$field instanceof StorageAware) {
            throw DataAbstractionLayerException::missingTranslatedStorageAwareProperty(
                $translatedField->getPropertyName(),
                $translationDefinition->getEntityName()
            );
        }

        return $field;
    }

    public static function getTranslationRoot(string $root, Context $context): string
    {
        $languageIndex = \count($context->getLanguageIdChain()) - 1;

        return $root . '.translation' . ($languageIndex > 0 ? '.override_' . $languageIndex : '');
    }

    /**
     * @return non-empty-list<string>
     */
    public static function buildTranslationChain(string $root, Context $context, bool $includeParent): array
    {
        $chain = [];
        $count = \count($context->getLanguageIdChain()) - 1;

        for ($i = $count; $i >= 1; --$i) {
            $chain[] = $root . '.translation.override_' . $i;
            if ($includeParent) {
                $chain[] = $root . '.parent.translation.override_' . $i;
            }
        }

        $chain[] = $root . '.translation';
        if ($includeParent) {
            $chain[] = $root . '.parent.translation';
        }

        return $chain;
    }

    /**
     * @param Criteria<string|array<string, string>> $criteria
     */
    public function addIdCondition(Criteria $criteria, EntityDefinition $definition, QueryBuilder $query): void
    {
        $primaryKeys = $criteria->getIds();
        $primaryKeys = array_values($primaryKeys);

        if ($primaryKeys === []) {
            return;
        }

        if (!\is_array($primaryKeys[0]) || \count($primaryKeys[0]) === 1) {
            $primaryKeyField = $definition->getPrimaryKeys()->first();
            if ($primaryKeyField instanceof IdField || $primaryKeyField instanceof FkField) {
                $primaryKeys = array_map(static function ($id): string {
                    if (\is_array($id)) {
                        $shiftedId = array_shift($id);
                        \assert(\is_string($shiftedId));

                        return Uuid::fromHexToBytes($shiftedId);
                    }

                    return Uuid::fromHexToBytes($id);
                }, $primaryKeys);
            }

            if (!$primaryKeyField instanceof StorageAware) {
                throw DataAbstractionLayerException::primaryKeyNotStorageAware();
            }

            $query->andWhere(\sprintf(
                '%s.%s IN (:ids)',
                EntityDefinitionQueryHelper::escape($definition->getEntityName()),
                EntityDefinitionQueryHelper::escape($primaryKeyField->getStorageName())
            ));

            $query->setParameter('ids', $primaryKeys, ArrayParameterType::BINARY);

            return;
        }

        $this->addIdConditionWithOr($criteria, $definition, $query);
    }

    public function addGroupBy(EntityDefinition $definition, Criteria $criteria, Context $context, QueryBuilder $query, string $table): void
    {
        if ($criteria->getGroupFields()) {
            foreach ($criteria->getGroupFields() as $grouping) {
                $accessor = $this->getFieldAccessor($grouping->getField(), $definition, $definition->getEntityName(), $context);

                $query->addGroupBy($accessor);
            }

            return;
        }

        if ($query->hasState(self::HAS_TO_MANY_JOIN)) {
            $query->addGroupBy(
                self::escape($table) . '.' . self::escape('id')
            );
        }
    }

    /**
     * @return array{Field, EntityDefinition, string, string}
     */
    private function resolveFieldAccessor(string $fieldName, EntityDefinition $definition, string $root): array
    {
        $fieldName = self::removeExtensionPathSegments($fieldName, $definition, $root);

        $original = $fieldName;
        $prefix = $root . '.';

        if (str_starts_with($fieldName, $prefix)) {
            $fieldName = mb_substr($fieldName, mb_strlen($prefix));
        } else {
            $original = $prefix . $original;
        }

        $fields = $definition->getFields();
        if ($fields->has($fieldName)) {
            $field = $fields->get($fieldName);

            return [$field, $definition, $root, $fieldName];
        }

        $parts = explode('.', $fieldName);
        $associationKey = array_shift($parts);

        if (!$fields->has($associationKey)) {
            throw DataAbstractionLayerException::unmappedField($original, $definition);
        }

        $field = $fields->get($associationKey);

        // case for json object fields, other fields has now same option to act with more point notations but hasn't to be an association field. E.g. price.gross
        if (!$field instanceof AssociationField && ($field instanceof StorageAware || $field instanceof TranslatedField)) {
            return [$field, $definition, $root, $fieldName];
        }

        if (!$field instanceof AssociationField) {
            throw DataAbstractionLayerException::unexpectedFieldType($associationKey, AssociationField::class);
        }

        $referenceDefinition = $field->getReferenceDefinition();
        if ($field instanceof ManyToManyAssociationField) {
            $referenceDefinition = $field->getToManyReferenceDefinition();
        }

        return $this->resolveFieldAccessor($original, $referenceDefinition, $root . '.' . $field->getPropertyName());
    }

    private function callResolver(FieldResolverContext $context): string
    {
        $resolver = $context->getField()->getResolver();

        if (!$resolver) {
            return $context->getAlias();
        }

        return $resolver->join($context);
    }

    private function addIdConditionWithOr(Criteria $criteria, EntityDefinition $definition, QueryBuilder $query): void
    {
        $wheres = [];

        foreach ($criteria->getIds() as $primaryKey) {
            if (!\is_array($primaryKey)) {
                $primaryKey = ['id' => $primaryKey];
            }

            $where = [];

            foreach ($primaryKey as $propertyName => $value) {
                $field = $definition->getFields()->get($propertyName);

                if (!$field) {
                    throw DataAbstractionLayerException::unmappedField($propertyName, $definition);
                }

                if (!$field instanceof StorageAware) {
                    throw DataAbstractionLayerException::onlyStorageAwareFieldsInReadCondition();
                }

                if ($field instanceof IdField || $field instanceof FkField) {
                    $value = Uuid::fromHexToBytes($value);
                }

                $key = 'pk' . Uuid::randomHex();

                $accessor = EntityDefinitionQueryHelper::escape($definition->getEntityName()) . '.' . EntityDefinitionQueryHelper::escape($field->getStorageName());

                $where[$accessor] = $accessor . ' = :' . $key;

                $query->setParameter($key, $value);
            }

            $wheres[] = '(' . implode(' AND ', $where) . ')';
        }

        $wheres = implode(' OR ', $wheres);

        $query->andWhere($wheres);
    }

    /**
     * @param list<string> $chain
     */
    private function getTranslationFieldAccessor(Field $field, string $accessor, array $chain, Context $context): string
    {
        if (!$field instanceof StorageAware) {
            throw DataAbstractionLayerException::onlyStorageAwareFieldsAsTranslated();
        }

        $selects = [];
        foreach ($chain as $part) {
            $select = $this->buildFieldSelector($part, $field, $context, $accessor);

            $selects[] = str_replace(
                '`.' . self::escape($field->getStorageName()),
                '.' . $field->getPropertyName() . '`',
                $select
            );
        }

        /*
         * Simplified Example:
         * COALESCE(
             JSON_UNQUOTE(JSON_EXTRACT(`tbl.translation.override_2`.`translated_attributes`, '$.path')) AS datetime(3), # child language
             JSON_UNQUOTE(JSON_EXTRACT(`tbl.translation.override_1`.`translated_attributes`, '$.path')) AS datetime(3), # root language
             JSON_UNQUOTE(JSON_EXTRACT(`tbl.translation`.`translated_attributes`, '$.path')) AS datetime(3) # system language
           );
         */
        return \sprintf('COALESCE(%s)', implode(',', $selects));
    }

    private function buildInheritedAccessor(
        Field $field,
        string $root,
        EntityDefinition $definition,
        Context $context,
        string $original
    ): string {
        if ($field->is(Projected::class) && !$field->is(ApiCriteriaAware::class)) {
            throw DataAbstractionLayerException::cannotBuildAccessor($original, $root);
        }

        if ($field instanceof TranslatedField) {
            $translationChain = self::buildTranslationChain(
                $root,
                $context,
                includeParent: $definition->isInheritanceAware() && $context->considerInheritance(),
            );

            $translatedField = self::getTranslatedField($definition, $field);

            return $this->getTranslationFieldAccessor($translatedField, $original, $translationChain, $context);
        }

        $select = $this->buildFieldSelector($root, $field, $context, $original);

        if (!$field->is(Inherited::class) || !$context->considerInheritance()) {
            return $select;
        }

        if ($field->getAccessorBuilder() instanceof NonInheritedFieldAccessorBuilderInterface) {
            return $select;
        }

        $parentSelect = $this->buildFieldSelector($root . '.parent', $field, $context, $original);

        return \sprintf('IFNULL(%s, %s)', $select, $parentSelect);
    }

    private function buildFieldSelector(string $root, Field $field, Context $context, string $accessor): string
    {
        $accessorBuilder = $field->getAccessorBuilder();
        if (!$accessorBuilder) {
            throw DataAbstractionLayerException::fieldAccessorBuilderNotFound($field->getPropertyName());
        }

        $accessor = $accessorBuilder->buildAccessor($root, $field, $context, $accessor);

        if (!$accessor) {
            throw DataAbstractionLayerException::cannotBuildAccessor($field->getPropertyName(), $root);
        }

        return $accessor;
    }
}
