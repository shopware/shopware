<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Dbal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ChildrenAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\AsArray;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\CascadeDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Extension;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Inherited;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Projected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Runtime;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ParentAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ParentFkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Read\EntityReaderInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Parser\SqlQueryParser;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\DataAbstractionLayer\Dbal\EntityReaderTest
 */
#[Package('framework')]
class EntityReader implements EntityReaderInterface
{
    final public const INTERNAL_MAPPING_STORAGE = 'internal_mapping_storage';
    final public const FOREIGN_KEYS = 'foreignKeys';

    /**
     * Marks temporary queries that select limited ids for to-many associations.
     *
     * EntityReader sets this state before applying association criteria in loadManyToManyWithCriteria() and
     * fetchPaginatedOneToManyMapping(). Those queries are later wrapped as subqueries to enforce per-parent limits.
     * They intentionally do not add their own GROUP BY, so CriteriaQueryBuilder must keep ORDER BY expressions
     * unaggregated even when filters add to-many joins and mark the query as grouped.
     */
    final public const TO_MANY_ASSOCIATION_LIMIT_QUERY = 'to_many_association_limit_query';

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityHydrator $hydrator,
        private readonly EntityDefinitionQueryHelper $queryHelper,
        private readonly SqlQueryParser $parser,
        private readonly CriteriaQueryBuilder $criteriaQueryBuilder,
        private readonly LoggerInterface $logger,
        private readonly CriteriaFieldsResolver $criteriaFieldsResolver,
        private readonly ?ContainerInterface $projections = null,
    ) {
    }

    /**
     * @return EntityCollection<Entity>
     */
    public function read(EntityDefinition $definition, Criteria $criteria, Context $context): EntityCollection
    {
        $criteria->resetSorting();
        $criteria->resetQueries();

        /** @var EntityCollection<Entity> $collectionClass */
        $collectionClass = $definition->getCollectionClass();

        $fieldsForPartialLoading = $this->criteriaFieldsResolver->resolve($criteria, $definition);

        if ($criteria->getExcludedFields() !== []) {
            $this->assertExcludableFields($definition, $criteria->getExcludedFields());
        }

        return $this->_read(
            $criteria,
            $definition,
            $context,
            new $collectionClass(),
            $definition->getFields()->getBasicFields(),
            true,
            $fieldsForPartialLoading,
            $fieldsForPartialLoading !== [],
        );
    }

    protected function getParser(): SqlQueryParser
    {
        return $this->parser;
    }

    /**
     * Rejects unknown fields and Required/WriteProtected fields — they back non-nullable entity
     * properties that must not be left unset. The actual omission happens in {@see joinBasic()}.
     *
     * @param list<string> $excludedFields
     */
    private function assertExcludableFields(EntityDefinition $definition, array $excludedFields): void
    {
        foreach ($excludedFields as $propertyName) {
            $field = $definition->getFields()->get($propertyName);

            if ($field === null) {
                throw DataAbstractionLayerException::cannotExcludeUnknownField($propertyName, $definition->getEntityName());
            }

            if ($field->is(Required::class)) {
                throw DataAbstractionLayerException::fieldCannotBeExcluded($propertyName, $definition->getEntityName(), 'it is required');
            }

            if ($field->is(WriteProtected::class)) {
                throw DataAbstractionLayerException::fieldCannotBeExcluded($propertyName, $definition->getEntityName(), 'it is write-protected and maps to a non-nullable property that would be left uninitialized');
            }
        }
    }

    /**
     * @param array<string, mixed> $fieldsForPartialLoading
     */
    private function hasInheritedToManyField(EntityDefinition $definition, array $fieldsForPartialLoading): bool
    {
        if (!$definition->isInheritanceAware()) {
            return false;
        }

        foreach (array_keys($fieldsForPartialLoading) as $propertyName) {
            $field = $definition->getFields()->get($propertyName);

            if (($field instanceof OneToManyAssociationField || $field instanceof ManyToManyAssociationField) && $field->is(Inherited::class)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $fieldsForPartialLoading
     *
     * @return array<string, mixed>
     */
    private function addParentIdForInheritedToManyFields(EntityDefinition $definition, array $fieldsForPartialLoading): array
    {
        if ($this->hasInheritedToManyField($definition, $fieldsForPartialLoading)) {
            $parentFkField = $definition->getFields()->filterInstance(ParentFkField::class)->first();
            if ($parentFkField instanceof Field) {
                $fieldsForPartialLoading[$parentFkField->getPropertyName()] = [];
            }
        }

        foreach ($fieldsForPartialLoading as $propertyName => $nestedFields) {
            $field = $definition->getFields()->get($propertyName);

            if (($field instanceof ManyToOneAssociationField || $field instanceof OneToOneAssociationField) && \is_array($nestedFields) && $nestedFields !== []) {
                $fieldsForPartialLoading[$propertyName] = $this->addParentIdForInheritedToManyFields($field->getReferenceDefinition(), $nestedFields);
            }
        }

        return $fieldsForPartialLoading;
    }

    /**
     * @param EntityCollection<Entity> $collection
     * @param array<string, mixed> $fieldsForPartialLoading
     *
     * @return EntityCollection<Entity>
     */
    private function _read(
        Criteria $criteria,
        EntityDefinition $definition,
        Context $context,
        EntityCollection $collection,
        FieldCollection $fields,
        bool $performEmptySearch,
        array $fieldsForPartialLoading,
        bool $isPartialLoading,
    ): EntityCollection {
        $hasFilters = $criteria->getFilters() !== [] || $criteria->getPostFilters() !== [];
        $hasIds = $criteria->getIds() !== [];

        if (!$performEmptySearch && !$hasFilters && !$hasIds) {
            return $collection;
        }

        // Do not re-use `$isPartialLoading` here, as this method could be called for associations
        // and only the initial call is relevant for marking the whole read as partial
        if ($fieldsForPartialLoading !== []) {
            if ($context->considerInheritance()) {
                $fieldsForPartialLoading = $this->addParentIdForInheritedToManyFields($definition, $fieldsForPartialLoading);
            }

            $fields = $definition->getFields()->filter(static function (Field $field) use (&$fieldsForPartialLoading): bool {
                if ($field->getFlag(PrimaryKey::class)) {
                    $fieldsForPartialLoading[$field->getPropertyName()] = [];

                    return true;
                }

                return isset($fieldsForPartialLoading[$field->getPropertyName()]);
            });
        }

        // always add the criteria fields to the collection, otherwise we have conflicts between criteria.fields and criteria.association logic
        $fields = $this->addAssociationFieldsToCriteria($criteria, $definition, $fields);

        if ($definition->isInheritanceAware() && $criteria->hasAssociation('parent')) {
            throw DataAbstractionLayerException::parentAssociationCannotBeFetched();
        }

        $rows = $this->fetch($criteria, $definition, $context, $fields, $fieldsForPartialLoading);

        $collection = $this->hydrator->hydrate(
            $collection,
            $definition->getEntityClass(),
            $definition,
            $rows,
            $definition->getEntityName(),
            $context,
            $fieldsForPartialLoading,
        );

        $collection = $this->fetchAssociations(
            $criteria,
            $definition,
            $context,
            $collection,
            $fields,
            $fieldsForPartialLoading,
            $isPartialLoading,
        );

        $hasIds = $criteria->getIds() !== [];
        if ($hasIds && $criteria->getSorting() === []) {
            $collection->sortByIdArray($criteria->getIds());
        }

        return $collection;
    }

    /**
     * @param array<string, mixed> $fieldsForPartialLoading
     */
    private function joinBasic(
        EntityDefinition $definition,
        Context $context,
        string $root,
        QueryBuilder $query,
        FieldCollection $fields,
        ?Criteria $criteria = null,
        array $fieldsForPartialLoading = [],
    ): void {
        $isPartial = $fieldsForPartialLoading !== [];
        $excludedFields = $criteria?->getExcludedFields() ?? [];
        $filtered = $fields->filter(static function (Field $field) use ($isPartial, $fieldsForPartialLoading): bool {
            if ($field->is(Runtime::class)) {
                return false;
            }

            if (!$isPartial || $field->getFlag(PrimaryKey::class)) {
                return true;
            }

            return isset($fieldsForPartialLoading[$field->getPropertyName()]);
        });

        $parentAssociation = null;

        if ($definition->isInheritanceAware() && $context->considerInheritance()) {
            $parentAssociation = $definition->getFields()->get('parent');

            if ($parentAssociation !== null) {
                $this->queryHelper->resolveField($parentAssociation, $definition, $root, $query, $context);
            }
        }

        $addTranslation = false;

        foreach ($filtered as $field) {
            // skip fields excluded via Criteria::excludeFields() (primary keys are always kept)
            if ($excludedFields !== [] && !$field->getFlag(PrimaryKey::class) && \in_array($field->getPropertyName(), $excludedFields, true)) {
                continue;
            }

            $projected = $field->getFlag(Projected::class);
            if ($projected !== null) {
                $projection = $this->projections?->has($projected->serviceId)
                    ? $this->projections->get($projected->serviceId)
                    : null;
                if (!$projection instanceof Projection) {
                    throw DataAbstractionLayerException::invalidProjection($projected->serviceId);
                }
                $projection->project($criteria, $definition, $field, $root, $query, $context);

                continue;
            }

            // translated fields are handled after loop all together
            if ($field instanceof TranslatedField) {
                $this->queryHelper->resolveField($field, $definition, $root, $query, $context);

                $addTranslation = true;

                continue;
            }

            // self references can not be resolved if set to autoload, otherwise we get an endless loop
            if (!$field instanceof ParentAssociationField
                && $field instanceof AssociationField
                && $field->getAutoload()
                && $field->getReferenceDefinition() === $definition
            ) {
                continue;
            }

            // many-to-one associations can be directly fetched in same query
            if ($field instanceof ManyToOneAssociationField || $field instanceof OneToOneAssociationField) {
                $reference = $field->getReferenceDefinition();

                $basics = $reference->getFields()->getBasicFields();

                $this->queryHelper->resolveField($field, $definition, $root, $query, $context);

                $fieldPropertyName = $field->getPropertyName();
                $alias = $root . '.' . $fieldPropertyName;

                $joinCriteria = null;
                if ($criteria && $criteria->hasAssociation($fieldPropertyName)) {
                    $joinCriteria = $criteria->getAssociation($fieldPropertyName);
                    $basics = $this->addAssociationFieldsToCriteria($joinCriteria, $reference, $basics);
                }

                $referenceField = $reference->getFields()->getByStorageName($field->getReferenceField());
                if ($isPartial && $referenceField
                    && !isset($fieldsForPartialLoading[$fieldPropertyName][$referenceField->getPropertyName()])
                ) {
                    $fieldsForPartialLoading[$fieldPropertyName] ??= [];
                    $fieldsForPartialLoading[$fieldPropertyName][$referenceField->getPropertyName()] = [];
                }

                $this->joinBasic(
                    $reference,
                    $context,
                    $alias,
                    $query,
                    $basics,
                    $joinCriteria,
                    $fieldsForPartialLoading[$field->getPropertyName()] ?? [],
                );

                continue;
            }

            // add sub select for many to many field
            if ($field instanceof ManyToManyAssociationField) {
                /**
                 * When the association is filtered or sorted we do a seperate query to load the ids of the association.
                 * Therefore we do not need to add the select here to the main query.
                 *
                 * @see self::loadManyToManyWithCriteria()
                 */
                if ($this->isAssociationRestricted($criteria, $field->getPropertyName())) {
                    continue;
                }

                /**
                 * When the association is not filtered we select the ids of the association directly in the main query.
                 *
                 * @see self::loadManyToManyOverExtension()
                 */
                $this->addManyToManySelect($definition, $root, $field, $query, $context);

                continue;
            }

            // other associations like OneToManyAssociationField fetched lazy by additional query
            if ($field instanceof AssociationField) {
                continue;
            }

            if ($parentAssociation !== null
                && $field instanceof StorageAware
                && $field->is(Inherited::class)
                && $context->considerInheritance()
            ) {
                $parentAlias = $root . '.' . $parentAssociation->getPropertyName();

                // contains the field accessor for the child value (eg. `product.name`.`name`)
                $childAccessor = EntityDefinitionQueryHelper::escape($root) . '.'
                    . EntityDefinitionQueryHelper::escape($field->getStorageName());

                // contains the field accessor for the parent value (eg. `product.parent`.`name`)
                $parentAccessor = EntityDefinitionQueryHelper::escape($parentAlias) . '.'
                    . EntityDefinitionQueryHelper::escape($field->getStorageName());

                // contains the alias for the resolved field (eg. `product.name`)
                $fieldAlias = EntityDefinitionQueryHelper::escape($root . '.' . $field->getPropertyName());

                if ($field instanceof JsonField) {
                    // merged in hydrator
                    $parentFieldAlias = EntityDefinitionQueryHelper::escape($root . '.' . $field->getPropertyName() . '.inherited');
                    $query->addSelect(\sprintf('%s as %s', $parentAccessor, $parentFieldAlias));
                }
                // add selection for resolved parent-child inheritance field
                $query->addSelect(\sprintf('COALESCE(%s, %s) as %s', $childAccessor, $parentAccessor, $fieldAlias));

                continue;
            }

            // all other StorageAware fields are stored inside the main entity
            if ($field instanceof StorageAware) {
                $query->addSelect(
                    EntityDefinitionQueryHelper::escape($root) . '.'
                    . EntityDefinitionQueryHelper::escape($field->getStorageName()) . ' as '
                    . EntityDefinitionQueryHelper::escape($root . '.' . $field->getPropertyName())
                );
            }
        }

        if ($addTranslation) {
            $this->queryHelper->addTranslationSelect(
                $root,
                $definition,
                $query,
                $context,
                $fieldsForPartialLoading,
                $excludedFields,
            );
        }
    }

    /**
     * @param array<string, mixed> $fieldsForPartialLoading
     *
     * @return list<array<string, mixed>>
     */
    private function fetch(
        Criteria $criteria,
        EntityDefinition $definition,
        Context $context,
        FieldCollection $fields,
        array $fieldsForPartialLoading = [],
    ): array {
        $table = $definition->getEntityName();

        $query = $this->criteriaQueryBuilder->build(
            new QueryBuilder($this->connection),
            $definition,
            $criteria,
            $context
        );

        $this->joinBasic(
            $definition,
            $context,
            $table,
            $query,
            $fields,
            $criteria,
            $fieldsForPartialLoading,
        );

        if ($criteria->getIds() !== []) {
            $this->queryHelper->addIdCondition($criteria, $definition, $query);
        }

        $this->queryHelper->addGroupBy($definition, $criteria, $context, $query, $table);

        if ($criteria->getTitle()) {
            $query->setTitle($criteria->getTitle() . '::read');
        }

        return $query->executeQuery()->fetchAllAssociative();
    }

    /**
     * @param EntityCollection<Entity> $collection
     * @param array<string, mixed> $fieldsForPartialLoading
     */
    private function loadManyToMany(
        Criteria $criteria,
        EntityDefinition $definition,
        ManyToManyAssociationField $association,
        Context $context,
        EntityCollection $collection,
        array $fieldsForPartialLoading,
        bool $isPartialLoading,
    ): void {
        $associationCriteria = $criteria->getAssociation($association->getPropertyName());

        if (!$associationCriteria->getTitle() && $criteria->getTitle()) {
            $associationCriteria->setTitle(
                $criteria->getTitle() . '::association::' . $association->getPropertyName()
            );
        }

        // check if the requested criteria is restricted (limit, offset, sorting, filtering)
        if ($this->isAssociationRestricted($criteria, $association->getPropertyName())) {
            // if restricted load paginated list of many to many
            $this->loadManyToManyWithCriteria(
                $definition,
                $associationCriteria,
                $association,
                $context,
                $collection,
                $fieldsForPartialLoading,
                $isPartialLoading,
            );

            return;
        }

        // otherwise the association is loaded in the root query of the entity as sub select which contains all ids
        // the ids are extracted in the entity hydrator (see: \Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityHydrator::extractManyToManyIds)
        $this->loadManyToManyOverExtension(
            $associationCriteria,
            $association,
            $context,
            $collection,
            $fieldsForPartialLoading,
            $isPartialLoading,
        );
    }

    private function addManyToManySelect(
        EntityDefinition $definition,
        string $root,
        ManyToManyAssociationField $field,
        QueryBuilder $query,
        Context $context
    ): void {
        $mapping = $field->getMappingDefinition();

        $source = EntityDefinitionQueryHelper::escape($root) . '.' . EntityDefinitionQueryHelper::escape($field->getLocalField());
        if ($field->is(Inherited::class) && $context->considerInheritance()) {
            $source = EntityDefinitionQueryHelper::escape($root) . '.' . EntityDefinitionQueryHelper::escape($field->getPropertyName());
        }

        $alias = EntityDefinitionQueryHelper::escape($root . '.' . $field->getPropertyName() . '.mapping');
        [$localVersionColumn, $referenceVersionColumn] = $this->getMappingVersionColumns($definition, $field);

        $versionCondition = '';
        if ($localVersionColumn !== null) {
            $sourceVersion = $this->buildSourceVersion($definition, EntityDefinitionQueryHelper::escape($root), $source, $query, $context);
            $versionCondition .= ' AND ' . $this->buildLocalVersionCondition($field, $alias . '.' . $localVersionColumn, $sourceVersion, $query, $context);
        }
        if ($referenceVersionColumn !== null) {
            $versionCondition .= ' AND ' . $this->buildReferenceVersionCondition($field, $alias, $localVersionColumn, $referenceVersionColumn, $query, $context);
        }

        $parameters = [
            '#alias#' => $alias,
            '#mapping_reference_column#' => EntityDefinitionQueryHelper::escape($field->getMappingReferenceColumn()),
            '#mapping_table#' => EntityDefinitionQueryHelper::escape($mapping->getEntityName()),
            '#mapping_local_column#' => EntityDefinitionQueryHelper::escape($field->getMappingLocalColumn()),
            '#source#' => $source,
            '#property#' => EntityDefinitionQueryHelper::escape($root . '.' . $field->getPropertyName() . '.id_mapping'),
        ];

        $query->addSelect(
            str_replace(
                array_keys($parameters),
                array_values($parameters),
                '(SELECT GROUP_CONCAT(HEX(#alias#.#mapping_reference_column#) SEPARATOR \'||\')
                  FROM #mapping_table# #alias#
                  WHERE #alias#.#mapping_local_column# = #source#'
                  . $versionCondition
                  . ' ) as #property#'
            )
        );
    }

    /**
     * Returns the escaped version columns of the mapping table for the local and for the reference side.
     *
     * If both sides share one column, it belongs to the local side and says nothing about the version of the reference.
     *
     * @return array{?string, ?string}
     */
    private function getMappingVersionColumns(EntityDefinition $definition, ManyToManyAssociationField $association): array
    {
        $mapping = $association->getMappingDefinition();

        $local = $this->getMappingVersionColumn($mapping, $definition, $association->getMappingLocalColumn());
        $reference = $this->getMappingVersionColumn($mapping, $association->getToManyReferenceDefinition(), $association->getMappingReferenceColumn());

        if ($reference === $local) {
            $reference = null;
        }

        return [$local, $reference];
    }

    private function getMappingVersionColumn(EntityDefinition $mapping, EntityDefinition $definition, string $foreignKey): ?string
    {
        if (!$definition->isVersionAware()) {
            return null;
        }

        // the definition alone is ambiguous when a mapping references the same entity on both sides
        $versionColumn = preg_replace('/_id\z/', '', $foreignKey) . '_version_id';
        if ($mapping->getFields()->getByStorageName($versionColumn) instanceof ReferenceVersionField) {
            return EntityDefinitionQueryHelper::escape($versionColumn);
        }

        foreach ($mapping->getFields()->filterInstance(ReferenceVersionField::class) as $field) {
            \assert($field instanceof ReferenceVersionField);
            if ($field->getVersionReferenceDefinition()->getEntityName() === $definition->getEntityName()) {
                return EntityDefinitionQueryHelper::escape($field->getStorageName());
            }
        }

        return null;
    }

    /**
     * The version of the entity whose links are loaded. This is the version of the already resolved root row,
     * unless the links are inherited from the parent, which can have a different version than the child.
     */
    private function buildSourceVersion(EntityDefinition $definition, string $root, string $source, QueryBuilder $query, Context $context): string
    {
        $rootId = $root . '.`id`';
        $rootVersion = $root . '.`version_id`';

        if ($source === $rootId || $context->getVersionId() === Defaults::LIVE_VERSION) {
            return $rootVersion;
        }

        return \sprintf(
            'IF(%s = %s, %s, %s)',
            $source,
            $rootId,
            $rootVersion,
            $this->buildVersionWithLiveFallback($definition, $source, $query, $context)
        );
    }

    private function buildLocalVersionCondition(
        ManyToManyAssociationField $association,
        string $mappingVersion,
        string $sourceVersion,
        QueryBuilder $query,
        Context $context
    ): string {
        if ($association->is(CascadeDelete::class)) {
            return $mappingVersion . ' = ' . $sourceVersion;
        }

        // cloning the local entity does not clone the links, so its draft still uses the live ones
        $this->bindVersions($query, $context);

        return $mappingVersion . ' IN (' . $sourceVersion . ', :liveVersion)';
    }

    private function buildReferenceVersionCondition(
        ManyToManyAssociationField $association,
        string $mappingAlias,
        ?string $localVersionColumn,
        string $referenceVersionColumn,
        QueryBuilder $query,
        Context $context
    ): string {
        $mappingVersion = $mappingAlias . '.' . $referenceVersionColumn;

        if ($context->getVersionId() !== Defaults::LIVE_VERSION && !$this->hasReferenceOwnDraftLinks($association)) {
            // the draft of the reference still uses the live links
            $this->bindVersions($query, $context);

            return $mappingVersion . ' IN (:version, :liveVersion)';
        }

        $referenceId = $mappingAlias . '.' . EntityDefinitionQueryHelper::escape($association->getMappingReferenceColumn());
        $condition = $mappingVersion . ' = '
            . $this->buildVersionWithLiveFallback($association->getToManyReferenceDefinition(), $referenceId, $query, $context);

        if ($context->getVersionId() === Defaults::LIVE_VERSION || $localVersionColumn === null) {
            return $condition;
        }

        // cloning the local entity links the live version of a reference, even if the reference is part of the same draft
        return '(' . $condition . ' OR ' . $mappingAlias . '.' . $localVersionColumn . ' = :version)';
    }

    /**
     * Whether a draft of the reference has its own links. They are cloned with the reference or, for `CascadeDelete(false)`,
     * written by an indexer. A write protected association is skipped by the clone, so nothing writes links for the draft.
     *
     * @see \Shopware\Core\Framework\DataAbstractionLayer\Write\ClonePayloadBuilder
     */
    private function hasReferenceOwnDraftLinks(ManyToManyAssociationField $association): bool
    {
        $mapping = $association->getMappingDefinition()->getEntityName();

        foreach ($association->getToManyReferenceDefinition()->getFields()->filterInstance(ManyToManyAssociationField::class) as $field) {
            \assert($field instanceof ManyToManyAssociationField);
            if ($field->getMappingDefinition()->getEntityName() !== $mapping
                || $field->getMappingLocalColumn() !== $association->getMappingReferenceColumn()
            ) {
                continue;
            }

            $cascadeDelete = $field->getFlag(CascadeDelete::class);
            if ($cascadeDelete === null) {
                continue;
            }

            $writeProtected = $field->getFlag(WriteProtected::class);
            if (!$cascadeDelete->isCloneRelevant() || $writeProtected === null || $writeProtected->isAllowed(Context::SYSTEM_SCOPE)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves to the context version if the entity exists in it, otherwise to the live version.
     *
     * @see EntityDefinitionQueryHelper::joinVersion() for the same rule on the root table
     */
    private function buildVersionWithLiveFallback(EntityDefinition $definition, string $id, QueryBuilder $query, Context $context): string
    {
        $this->bindVersions($query, $context);

        if ($context->getVersionId() === Defaults::LIVE_VERSION) {
            return ':liveVersion';
        }

        return \sprintf(
            'COALESCE((SELECT `m2m_v`.`version_id` FROM %s `m2m_v` WHERE `m2m_v`.`id` = %s AND `m2m_v`.`version_id` = :version), :liveVersion)',
            EntityDefinitionQueryHelper::escape($definition->getEntityName()),
            $id
        );
    }

    /**
     * The version in which the entity was loaded. It can differ from the version of the context and from the live version,
     * for example when a document joins the order in the version it was created for.
     *
     * @param EntityCollection<Entity> $collection
     */
    private function buildLoadedVersion(EntityCollection $collection, string $id, QueryBuilder $query): string
    {
        $idsByVersion = [];
        foreach ($collection as $entity) {
            $idsByVersion[$entity->get('versionId')][] = $entity->getUniqueIdentifier();
        }

        if (\count($idsByVersion) === 1) {
            $query->setParameter('loadedVersion', Uuid::fromHexToBytes((string) array_key_first($idsByVersion)));

            return ':loadedVersion';
        }

        $cases = [];
        foreach (array_keys($idsByVersion) as $index => $versionId) {
            $query->setParameter('loadedVersion' . $index, Uuid::fromHexToBytes((string) $versionId));
            $query->setParameter('loadedIds' . $index, Uuid::fromHexToBytesList($idsByVersion[$versionId]), ArrayParameterType::BINARY);

            $cases[] = \sprintf('WHEN %s IN (:loadedIds%d) THEN :loadedVersion%d', $id, $index, $index);
        }

        return 'CASE ' . implode(' ', $cases) . ' END';
    }

    private function bindVersions(QueryBuilder $query, Context $context): void
    {
        $query->setParameter('liveVersion', Uuid::fromHexToBytes(Defaults::LIVE_VERSION));

        if ($context->getVersionId() !== Defaults::LIVE_VERSION) {
            $query->setParameter('version', Uuid::fromHexToBytes($context->getVersionId()));
        }
    }

    /**
     * @param EntityCollection<Entity> $collection
     *
     * @return array<string>
     */
    private function collectManyToManyIds(EntityCollection $collection, AssociationField $association): array
    {
        $ids = [];
        $property = $association->getPropertyName();
        foreach ($collection as $struct) {
            $ext = $struct->getExtension(self::INTERNAL_MAPPING_STORAGE);
            if (!$ext instanceof ArrayStruct) {
                continue;
            }
            foreach ($ext->get($property) as $id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param EntityCollection<Entity> $collection
     * @param array<string, mixed> $fieldsForPartialLoading
     */
    private function loadOneToMany(
        Criteria $criteria,
        EntityDefinition $definition,
        OneToManyAssociationField $association,
        Context $context,
        EntityCollection $collection,
        array $fieldsForPartialLoading,
        bool $isPartialLoading,
    ): void {
        $fieldCriteria = new Criteria();
        if ($criteria->hasAssociation($association->getPropertyName())) {
            $fieldCriteria = $criteria->getAssociation($association->getPropertyName());
        }

        if (!$fieldCriteria->getTitle() && $criteria->getTitle()) {
            $fieldCriteria->setTitle(
                $criteria->getTitle() . '::association::' . $association->getPropertyName()
            );
        }

        // association should not be paginated > load data over foreign key condition
        if ($fieldCriteria->getLimit() === null) {
            $this->loadOneToManyWithoutPagination(
                $definition,
                $association,
                $context,
                $collection,
                $fieldCriteria,
                $fieldsForPartialLoading,
                $isPartialLoading,
            );

            return;
        }

        // load association paginated > use internal counter loops
        $this->loadOneToManyWithPagination(
            $definition,
            $association,
            $context,
            $collection,
            $fieldCriteria,
            $fieldsForPartialLoading,
            $isPartialLoading,
        );
    }

    /**
     * @param EntityCollection<Entity> $collection
     * @param array<string, mixed> $fieldsForPartialLoading
     */
    private function loadOneToManyWithoutPagination(
        EntityDefinition $definition,
        OneToManyAssociationField $association,
        Context $context,
        EntityCollection $collection,
        Criteria $fieldCriteria,
        array $fieldsForPartialLoading,
        bool $isPartialLoading,
    ): void {
        $ref = $association->getReferenceDefinition()->getFields()->getByStorageName(
            $association->getReferenceField()
        );

        if (!$ref instanceof Field) {
            throw DataAbstractionLayerException::referenceFieldByStorageNameNotFound(
                $association->getReferenceDefinition()->getEntityName(),
                $association->getReferenceField()
            );
        }

        $propertyName = $ref->getPropertyName();
        if ($association instanceof ChildrenAssociationField) {
            $propertyName = 'parentId';
        }

        // build orm property accessor to add field sortings and conditions `customer_address.customerId`
        $propertyAccessor = $association->getReferenceDefinition()->getEntityName() . '.' . $propertyName;

        $ids = array_values($collection->getIds());

        $isInheritanceAware = $definition->isInheritanceAware() && $context->considerInheritance();

        if ($isInheritanceAware) {
            $parentIds = array_values(\array_filter($collection->map(static fn (Entity $entity) => $entity->get('parentId'))));

            $ids = array_values(array_unique([...$ids, ...$parentIds]));
        }

        $fieldCriteria->addFilter(new EqualsAnyFilter($propertyAccessor, $ids));

        $referenceClass = $association->getReferenceDefinition();
        /** @var EntityCollection<Entity> $collectionClass */
        $collectionClass = $referenceClass->getCollectionClass();

        if ($isPartialLoading) {
            // Make sure our collection index will be loaded
            $fieldsForPartialLoading[$propertyName] = [];
            $collectionClass = EntityCollection::class;
        }

        $data = $this->_read(
            $fieldCriteria,
            $referenceClass,
            $context,
            new $collectionClass(),
            $referenceClass->getFields()->getBasicFields(),
            false,
            $fieldsForPartialLoading,
            $isPartialLoading,
        );

        $grouped = [];
        foreach ($data as $entity) {
            $fk = $entity->get($propertyName);

            $grouped[$fk][] = $entity;
        }

        // assign loaded data to root entities
        foreach ($collection as $entity) {
            $structData = new $collectionClass();
            if (isset($grouped[$entity->getUniqueIdentifier()])) {
                $structData->fill($grouped[$entity->getUniqueIdentifier()]);
            }

            // assign data of child immediately
            if ($association->is(Extension::class)) {
                $entity->addExtension($association->getPropertyName(), $structData);
            } else {
                if ($association->is(AsArray::class)) {
                    $structData = $structData->getElements();
                }

                // otherwise the data will be assigned directly as properties
                $entity->assign([$association->getPropertyName() => $structData]);
            }

            if (!$association->is(Inherited::class) || \count($structData) > 0 || !$context->considerInheritance()) {
                continue;
            }

            // if association can be inherited by the parent and the struct data is empty, filter again for the parent id
            $structData = new $collectionClass();
            $parentId = $entity->get('parentId');
            if ($parentId !== null && isset($grouped[$parentId])) {
                $structData->fill($grouped[$parentId]);
            }

            if ($association->is(Extension::class)) {
                $entity->addExtension($association->getPropertyName(), $structData);

                continue;
            }

            if ($association->is(AsArray::class)) {
                $structData = $structData->getElements();
            }

            $entity->assign([$association->getPropertyName() => $structData]);
        }
    }

    /**
     * @param EntityCollection<Entity> $collection
     * @param array<string, mixed> $fieldsForPartialLoading
     */
    private function loadOneToManyWithPagination(
        EntityDefinition $definition,
        OneToManyAssociationField $association,
        Context $context,
        EntityCollection $collection,
        Criteria $fieldCriteria,
        array $fieldsForPartialLoading,
        bool $isPartialLoading,
    ): void {
        // Do not re-use `$isPartialLoading` here, as this method could be called for associations
        // and only the initial call is relevant for marking the whole read as partial
        if ($fieldsForPartialLoading !== []) {
            // Make sure our collection index will be loaded
            $fieldsForPartialLoading[$association->getPropertyName()] = [];
        }

        $ids = array_values($collection->getIds());

        $isInheritanceAware = $definition->isInheritanceAware() && $context->considerInheritance();
        if ($isInheritanceAware) {
            $parentIds = array_values(\array_filter($collection->map(static fn (Entity $entity) => $entity->get('parentId'))));

            $ids = array_values(array_unique([...$ids, ...$parentIds]));
        }

        $fieldCriteria->addFilter(
            new EqualsAnyFilter($this->buildOneToManyPropertyAccessor($definition, $association), $ids)
        );

        $mapping = $this->fetchPaginatedOneToManyMapping($definition, $association, $context, $collection, $fieldCriteria);

        $ids = [];
        foreach ($mapping as $associationIds) {
            foreach ($associationIds as $associationId) {
                $ids[] = $associationId;
            }
        }

        $filteredIds = \array_filter($ids);
        if ($filteredIds !== []) {
            $fieldCriteria->setIds($filteredIds);
        }

        $fieldCriteria->resetSorting();
        $fieldCriteria->resetFilters();
        $fieldCriteria->resetPostFilters();

        $referenceClass = $association->getReferenceDefinition();
        /** @var EntityCollection<Entity> $collectionClass */
        $collectionClass = $referenceClass->getCollectionClass();

        $data = $this->_read(
            $fieldCriteria,
            $referenceClass,
            $context,
            new $collectionClass(),
            $referenceClass->getFields()->getBasicFields(),
            false,
            $fieldsForPartialLoading,
            $isPartialLoading,
        );

        // assign loaded reference collections to root entities
        foreach ($collection as $entity) {
            // extract mapping ids for the current entity
            $mappingIds = $mapping[$entity->getUniqueIdentifier()] ?? [];

            $structData = $data->getList($mappingIds);

            // assign data of child immediately
            if ($association->is(Extension::class)) {
                $entity->addExtension($association->getPropertyName(), $structData);
            } else {
                if ($association->is(AsArray::class)) {
                    $structData = $structData->getElements();
                }

                $entity->assign([$association->getPropertyName() => $structData]);
            }

            if (!$association->is(Inherited::class) || \count($structData) || !$context->considerInheritance()) {
                continue;
            }

            $parentId = $entity->get('parentId');

            if ($parentId === null) {
                continue;
            }

            // extract mapping ids for the current entity
            $mappingIds = $mapping[$parentId];

            $structData = $data->getList($mappingIds);

            // assign data of child immediately
            if ($association->is(Extension::class)) {
                $entity->addExtension($association->getPropertyName(), $structData);
            } else {
                if ($association->is(AsArray::class)) {
                    $structData = $structData->getElements();
                }

                $entity->assign([$association->getPropertyName() => $structData]);
            }
        }
    }

    /**
     * @param EntityCollection<Entity> $collection
     * @param array<string, mixed> $fieldsForPartialLoading
     */
    private function loadManyToManyOverExtension(
        Criteria $criteria,
        ManyToManyAssociationField $association,
        Context $context,
        EntityCollection $collection,
        array $fieldsForPartialLoading,
        bool $isPartialLoading,
    ): void {
        // collect all ids of many-to-many association which already stored inside the struct instances
        $ids = $this->collectManyToManyIds($collection, $association);

        $referenceClass = $association->getToManyReferenceDefinition();
        /** @var EntityCollection<Entity> $collectionClass */
        $collectionClass = $referenceClass->getCollectionClass();

        if ($criteria->getIds() !== []) {
            $ids = array_values(array_intersect($ids, $criteria->getIds()));
        }

        if ($ids !== []) {
            $criteria->setIds($ids);

            $data = $this->_read(
                $criteria,
                $referenceClass,
                $context,
                new $collectionClass(),
                $referenceClass->getFields()->getBasicFields(),
                false,
                $fieldsForPartialLoading,
                $isPartialLoading,
            );
        } else {
            $data = new $collectionClass();
        }

        foreach ($collection as $struct) {
            $extension = $struct->getExtension(self::INTERNAL_MAPPING_STORAGE);
            if (!$extension instanceof ArrayStruct) {
                continue;
            }

            $fks = $extension->get($association->getPropertyName()) ?? [];

            // use assign function to avoid setter name building
            $structData = $data->getList($fks);

            // if the association is added as extension (for plugins), we have to add the data as extension
            if ($association->is(Extension::class)) {
                $struct->addExtension($association->getPropertyName(), $structData);
            } else {
                if ($association->is(AsArray::class)) {
                    $structData = $structData->getElements();
                }

                $struct->assign([$association->getPropertyName() => $structData]);
            }
        }
    }

    /**
     * @param EntityCollection<Entity> $collection
     * @param array<string, mixed> $fieldsForPartialLoading
     */
    private function loadManyToManyWithCriteria(
        EntityDefinition $definition,
        Criteria $fieldCriteria,
        ManyToManyAssociationField $association,
        Context $context,
        EntityCollection $collection,
        array $fieldsForPartialLoading,
        bool $isPartialLoading,
    ): void {
        $fields = $association->getToManyReferenceDefinition()->getFields();
        $reference = null;
        foreach ($fields as $field) {
            if (!$field instanceof ManyToManyAssociationField) {
                continue;
            }

            if ($field->getReferenceDefinition() !== $association->getReferenceDefinition()) {
                continue;
            }

            $reference = $field;

            break;
        }

        if (!$reference) {
            throw DataAbstractionLayerException::noInverseAssociationFound($association->getPropertyName());
        }

        $root = EntityDefinitionQueryHelper::escape(
            $association->getToManyReferenceDefinition()->getEntityName() . '.' . $reference->getPropertyName() . '.mapping'
        );

        $query = new QueryBuilder($this->connection);
        // To-many criteria can add joins that mark the query as grouped. In that case the order by parts are executed
        // with MIN/MAX aggregation, but this limit query is moved into a subquery without its own group by.
        // The state prevents aggregate sorting for those temporary to-many association limit queries.
        $query->addState(self::TO_MANY_ASSOCIATION_LIMIT_QUERY);

        $query = $this->criteriaQueryBuilder->build(
            $query,
            $association->getToManyReferenceDefinition(),
            $fieldCriteria,
            $context
        );

        $localColumn = EntityDefinitionQueryHelper::escape($association->getMappingLocalColumn());
        $referenceColumn = EntityDefinitionQueryHelper::escape($association->getMappingReferenceColumn());

        $referenceTable = EntityDefinitionQueryHelper::escape($association->getToManyReferenceDefinition()->getEntityName());
        $definitionTable = EntityDefinitionQueryHelper::escape($definition->getEntityName());
        [$localVersionColumn, $referenceVersionColumn] = $this->getMappingVersionColumns($definition, $association);

        $condition = $root . '.' . $referenceColumn . ' = ' . $referenceTable . '.id';
        if ($referenceVersionColumn !== null) {
            $condition .= ' AND ' . $this->buildReferenceVersionCondition($association, $root, $localVersionColumn, $referenceVersionColumn, $query, $context);
        }

        $query
            ->leftJoin(
                $referenceTable,
                EntityDefinitionQueryHelper::escape($association->getMappingDefinition()->getEntityName()),
                $root,
                $condition
            );

        if (!$association->is(Inherited::class)) {
            $query->andWhere($root . '.' . $localColumn . ' IN (:localIds)');
            $query->setParameter('localIds', Uuid::fromHexToBytesList($collection->getIds()), ArrayParameterType::BINARY);

            if ($localVersionColumn !== null) {
                $loadedVersion = $this->buildLoadedVersion($collection, $root . '.' . $localColumn, $query);
                $query->andWhere($this->buildLocalVersionCondition($association, $root . '.' . $localVersionColumn, $loadedVersion, $query, $context));
            }
        } else {
            // When the association is inherited, we need to join the base entity to the local table
            // the "join column" (column name = property name) contains the id of the parent entity if the association is inherited
            $source = $definitionTable . '.' . EntityDefinitionQueryHelper::escape($association->getPropertyName());
            $joinCondition = $root . '.' . $localColumn . ' = ' . $source;

            if ($localVersionColumn !== null) {
                $sourceVersion = $this->buildSourceVersion($definition, $definitionTable, $source, $query, $context);
                $joinCondition .= ' AND ' . $this->buildLocalVersionCondition($association, $root . '.' . $localVersionColumn, $sourceVersion, $query, $context);
            }
            $query->innerJoin(
                $root,
                $definitionTable,
                $definitionTable,
                $joinCondition
            );

            $query->andWhere($definitionTable . '.id IN (:localIds)');
            $query->setParameter('localIds', Uuid::fromHexToBytesList($collection->getIds()), ArrayParameterType::BINARY);

            if ($definition->isVersionAware()) {
                $query->andWhere($definitionTable . '.`version_id` = '
                    . $this->buildLoadedVersion($collection, $definitionTable . '.`id`', $query));
            }
        }

        $orderBy = '';
        $parts = $query->getOrderByParts();
        if ($parts !== []) {
            $orderBy = ' ORDER BY ' . implode(', ', $parts);
            $query->resetOrderBy();
        }

        $limitQuery = null;
        if ($fieldCriteria->getLimit() !== null) {
            $limitQuery = $this->buildManyToManyLimitQuery(clone $query, $root, $localColumn, $referenceColumn, $parts);
        }

        // order by is handled in group_concat
        // Order of IDs in criteria will determine result order, when no order by is given
        $fieldCriteria->resetSorting();

        $query->select(
            'LOWER(HEX(' . $root . '.' . $localColumn . ')) as `key`',
            'GROUP_CONCAT(LOWER(HEX(' . $root . '.' . $referenceColumn . ')) ' . $orderBy . ') as `value`',
        );

        $query->addGroupBy($root . '.' . $localColumn);

        if ($limitQuery !== null) {
            $params = [
                '#source_column#' => EntityDefinitionQueryHelper::escape($association->getMappingLocalColumn()),
                '#reference_column#' => EntityDefinitionQueryHelper::escape($association->getMappingReferenceColumn()),
                '#table#' => $root,
            ];
            $query->innerJoin(
                $root,
                '(' . $limitQuery . ')',
                'counter_table',
                str_replace(
                    array_keys($params),
                    array_values($params),
                    'counter_table.#source_column# = #table#.#source_column# AND
                     counter_table.#reference_column# = #table#.#reference_column# AND
                     counter_table.id_count <= :limit'
                )
            );
            $query->setParameter('limit', $fieldCriteria->getLimit());
        }

        $mapping = $query->executeQuery()->fetchAllKeyValue();

        $ids = [];
        foreach ($mapping as &$row) {
            $row = \array_filter(explode(',', (string) $row));
            foreach ($row as $id) {
                $ids[] = $id;
            }
        }
        unset($row);

        $referenceClass = $association->getToManyReferenceDefinition();
        /** @var EntityCollection<Entity> $collectionClass */
        $collectionClass = $referenceClass->getCollectionClass();

        if ($fieldCriteria->getIds() !== []) {
            $ids = array_values(array_intersect($ids, $fieldCriteria->getIds()));
        }

        if ($ids !== []) {
            // only read data when we have found mapped IDs
            // otherwise we would load the whole reference table
            $fieldCriteria->setIds($ids);

            $data = $this->_read(
                $fieldCriteria,
                $referenceClass,
                $context,
                new $collectionClass(),
                $referenceClass->getFields()->getBasicFields(),
                false,
                $fieldsForPartialLoading,
                $isPartialLoading,
            );
        } else {
            $data = new $collectionClass();
        }

        foreach ($collection as $struct) {
            $structData = new $collectionClass();

            $id = $struct->getUniqueIdentifier();

            $parentId = $struct->has('parentId') ? $struct->get('parentId') : null;

            if (\array_key_exists($struct->getUniqueIdentifier(), $mapping)) {
                // filter mapping list of whole data array
                $structData = $data->getList($mapping[$id]);

                // sort list by ids if the criteria contained a sorting
                $structData->sortByIdArray($mapping[$id]);
            } elseif ($parentId !== null && \array_key_exists($parentId, $mapping) && $association->is(Inherited::class) && $context->considerInheritance()) {
                // filter mapping for the inherited parent association
                $structData = $data->getList($mapping[$parentId]);

                // sort list by ids if the criteria contained a sorting
                $structData->sortByIdArray($mapping[$parentId]);
            }

            // if the association is added as extension (for plugins), we have to add the data as extension
            if ($association->is(Extension::class)) {
                $struct->addExtension($association->getPropertyName(), $structData);
            } else {
                if ($association->is(AsArray::class)) {
                    $structData = $structData->getElements();
                }

                $struct->assign([$association->getPropertyName() => $structData]);
            }
        }
    }

    /**
     * @param EntityCollection<Entity> $collection
     *
     * @return array<string, string[]>
     */
    private function fetchPaginatedOneToManyMapping(
        EntityDefinition $definition,
        OneToManyAssociationField $association,
        Context $context,
        EntityCollection $collection,
        Criteria $fieldCriteria
    ): array {
        $query = new QueryBuilder($this->connection);
        $query->addState(self::TO_MANY_ASSOCIATION_LIMIT_QUERY);

        // build query based on provided association criteria (sortings, search, filter)
        $query = $this->criteriaQueryBuilder->build(
            $query,
            $association->getReferenceDefinition(),
            $fieldCriteria,
            $context
        );

        $foreignKey = $association->getReferenceField();

        if (!$association->getReferenceDefinition()->getField('id')) {
            throw DataAbstractionLayerException::noIdForAssociation(
                $definition->getEntityName(),
                $association->getPropertyName()
            );
        }

        // build sql accessor for foreign key field in reference table `customer_address.customer_id`
        $sqlAccessor = EntityDefinitionQueryHelper::escape($association->getReferenceDefinition()->getEntityName()) . '.'
            . EntityDefinitionQueryHelper::escape($foreignKey);

        $primaryKeyAccessor = EntityDefinitionQueryHelper::escape($association->getReferenceDefinition()->getEntityName()) . '.id';

        $orderByParts = $query->getOrderByParts();
        $scoreExpression = null;

        if ($query->hasState(Criteria::SCORE_FIELD)) {
            foreach ($query->getSelectParts() as $select) {
                if (!str_ends_with($select, ' as ' . Criteria::SCORE_FIELD)) {
                    continue;
                }

                $scoreExpression = substr($select, 0, -\strlen(' as ' . Criteria::SCORE_FIELD));

                break;
            }

            \assert($scoreExpression !== null, 'A query with the _score state must select the _score expression.');
        }

        $windowOrderByParts = $orderByParts;
        if ($scoreExpression !== null) {
            $windowOrderByParts = array_map(
                static fn (string $sorting): string => str_replace(Criteria::SCORE_FIELD, $scoreExpression, $sorting),
                $orderByParts
            );
        }

        // Always end the window ordering with the reference primary key so ROW_NUMBER() produces a deterministic
        // total order within each partition. The criteria sortings may be absent or non-unique (e.g. sorting by a
        // shared `name`); without a unique tie-breaker the row numbering is undefined within a parent and paginated
        // reads (limit/offset) of the association can return overlapping rows across separate queries.
        $windowOrderBy = implode(', ', [...$windowOrderByParts, $primaryKeyAccessor]);

        // ROW_NUMBER() OVER (PARTITION BY ... ORDER BY ...) guarantees that rows are numbered in the declared sort
        // order within each parent entity, regardless of how the database engine executes the surrounding query, which
        // is essential when the sort references a joined table: a declarative window function always sees the fully
        // joined and sorted rowset, so id_count = 1 reliably identifies the top-ranked child.
        $query->select(
            "ROW_NUMBER() OVER (PARTITION BY {$sqlAccessor} ORDER BY {$windowOrderBy}) as id_count",

            // add select for foreign key for join condition
            $sqlAccessor,

            // add primary key select to group concat them
            $primaryKeyAccessor,
        );

        if ($scoreExpression !== null) {
            $query->addSelect($scoreExpression . ' as ' . Criteria::SCORE_FIELD);
            $query->addGroupBy($primaryKeyAccessor);
        }

        foreach ($orderByParts as $i => $sorting) {
            if ($scoreExpression !== null) {
                $sorting = str_replace(Criteria::SCORE_FIELD, $scoreExpression, $sorting);
            }

            // Strip the ASC/DESC at the end of the sort
            $query->addSelect(\sprintf('%s as sort_%d', substr((string) $sorting, 0, -4), $i));
        }

        $root = EntityDefinitionQueryHelper::escape($definition->getEntityName());

        // create a wrapper query which select the root primary key and the grouped reference ids
        $wrapper = $this->connection->createQueryBuilder();
        $wrapper->select(
            'LOWER(HEX(' . $root . '.id)) as id',
            'LOWER(HEX(child.id)) as child_id',
        );

        foreach ($orderByParts as $i => $sorting) {
            $wrapper->addOrderBy(\sprintf('sort_%s', $i), trim(substr((string) $sorting, -4)));
        }

        $wrapper->from($root, $root);

        // wrap query into a sub select to restrict the association count from the outer query
        $wrapper->leftJoin(
            $root,
            '(' . $query->getSQL() . ')',
            'child',
            'child.' . $foreignKey . ' = ' . $root . '.id AND id_count >= :offset AND id_count <= :limit'
        );

        // filter result to loaded root entities
        $wrapper->andWhere($root . '.id IN (:rootIds)');

        $bytes = $collection->map(
            static fn (Entity $entity): string => Uuid::fromHexToBytes($entity->getUniqueIdentifier())
        );

        if ($definition->isInheritanceAware() && $context->considerInheritance()) {
            foreach ($collection->getElements() as $entity) {
                if ($entity->get('parentId')) {
                    $bytes[$entity->get('parentId')] = Uuid::fromHexToBytes($entity->get('parentId'));
                }
            }
        }

        $wrapper->setParameter('rootIds', $bytes, ArrayParameterType::BINARY);

        $limit = (int) $fieldCriteria->getOffset() + (int) $fieldCriteria->getLimit();
        $offset = (int) $fieldCriteria->getOffset() + 1;

        $wrapper->setParameter('limit', $limit);
        $wrapper->setParameter('offset', $offset);

        foreach ($query->getParameters() as $key => $value) {
            $type = $query->getParameterType($key);
            $wrapper->setParameter($key, $value, $type);
        }

        $rows = $wrapper->executeQuery()->fetchAllAssociative();

        $grouped = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];

            if (!isset($grouped[$id])) {
                $grouped[$id] = [];
            }

            if ($row['child_id'] === null) {
                continue;
            }

            $grouped[$id][] = (string) $row['child_id'];
        }

        return $grouped;
    }

    /**
     * @param array<string> $orderByParts
     */
    private function buildManyToManyLimitQuery(
        QueryBuilder $query,
        string $table,
        string $sourceColumn,
        string $referenceColumn,
        array $orderByParts
    ): QueryBuilder {
        $sourceAccessor = $table . '.' . $sourceColumn;
        $referenceAccessor = $table . '.' . $referenceColumn;

        $windowOrderBy = implode(', ', [...$orderByParts, $referenceAccessor]);

        $query->select(
            "ROW_NUMBER() OVER (PARTITION BY {$sourceAccessor} ORDER BY {$windowOrderBy}) as position",
            $referenceAccessor,
            $sourceAccessor,
        );

        $limitQuery = new QueryBuilder($this->connection);
        $limitQuery->select(
            "ROW_NUMBER() OVER (PARTITION BY ranked.{$sourceColumn} ORDER BY MIN(ranked.position)) as id_count",
            'ranked.' . $referenceColumn,
            'ranked.' . $sourceColumn,
        );
        $limitQuery->from('(' . $query . ')', 'ranked');
        $limitQuery->groupBy('ranked.' . $sourceColumn, 'ranked.' . $referenceColumn);

        return $limitQuery;
    }

    private function buildOneToManyPropertyAccessor(EntityDefinition $definition, OneToManyAssociationField $association): string
    {
        $reference = $association->getReferenceDefinition();

        if ($association instanceof ChildrenAssociationField) {
            return $reference->getEntityName() . '.parentId';
        }

        $ref = $reference->getFields()->getByStorageName(
            $association->getReferenceField()
        );

        if (!$ref) {
            throw DataAbstractionLayerException::referenceFieldNotFound(
                $association->getReferenceField(),
                $reference->getEntityName(),
                $definition->getEntityName()
            );
        }

        return $reference->getEntityName() . '.' . $ref->getPropertyName();
    }

    private function isAssociationRestricted(?Criteria $criteria, string $accessor): bool
    {
        if ($criteria === null) {
            return false;
        }

        if (!$criteria->hasAssociation($accessor)) {
            return false;
        }

        $fieldCriteria = $criteria->getAssociation($accessor);

        return $fieldCriteria->getOffset() !== null
            || $fieldCriteria->getLimit() !== null
            || $fieldCriteria->getSorting() !== []
            || $fieldCriteria->getFilters() !== []
            || $fieldCriteria->getPostFilters() !== []
        ;
    }

    private function addAssociationFieldsToCriteria(
        Criteria $criteria,
        EntityDefinition $definition,
        FieldCollection $fields
    ): FieldCollection {
        foreach ($criteria->getAssociations() as $fieldName => $_fieldCriteria) {
            $field = $definition->getFields()->get($fieldName);
            if (!$field) {
                $this->logger->warning(
                    \sprintf('Criteria association "%s" could not be resolved. Double check your Criteria!', $fieldName)
                );

                continue;
            }

            $fields->add($field);
        }

        return $fields;
    }

    /**
     * @param EntityCollection<Entity> $collection
     * @param array<string, mixed> $fieldsForPartialLoading
     */
    private function loadToOne(
        AssociationField $association,
        Context $context,
        EntityCollection $collection,
        Criteria $criteria,
        array $fieldsForPartialLoading,
        bool $isPartialLoading,
    ): void {
        if (!$association instanceof OneToOneAssociationField && !$association instanceof ManyToOneAssociationField) {
            return;
        }

        if (!$criteria->hasAssociation($association->getPropertyName())) {
            return;
        }

        $associationCriteria = $criteria->getAssociation($association->getPropertyName());
        if (!$associationCriteria->getAssociations()) {
            return;
        }

        if (!$associationCriteria->getTitle() && $criteria->getTitle()) {
            $associationCriteria->setTitle(
                $criteria->getTitle() . '::association::' . $association->getPropertyName()
            );
        }

        $related = \array_filter($collection->map(static function (Entity $entity) use ($association) {
            if ($association->is(Extension::class)) {
                return $entity->getExtension($association->getPropertyName());
            }

            return $entity->get($association->getPropertyName());
        }));

        $referenceDefinition = $association->getReferenceDefinition();
        $collectionClass = $referenceDefinition->getCollectionClass();

        if ($isPartialLoading) {
            $collectionClass = EntityCollection::class;
        }

        $fields = $referenceDefinition->getFields()->getBasicFields();
        $fields = $this->addAssociationFieldsToCriteria($associationCriteria, $referenceDefinition, $fields);

        // This line removes duplicate entries, so after fetchAssociations the association must be reassigned
        $relatedCollection = new $collectionClass();
        if (!$relatedCollection instanceof EntityCollection) {
            throw DataAbstractionLayerException::notAnInstanceOfEntityCollection($collectionClass);
        }

        $relatedCollection->fill($related);

        $this->fetchAssociations(
            $associationCriteria,
            $referenceDefinition,
            $context,
            $relatedCollection,
            $fields,
            $fieldsForPartialLoading,
            $isPartialLoading,
        );

        foreach ($collection as $entity) {
            if ($association->is(Extension::class)) {
                $item = $entity->getExtension($association->getPropertyName());
            } else {
                $item = $entity->get($association->getPropertyName());
            }

            if (!$item instanceof Entity) {
                continue;
            }

            if ($association->is(Extension::class)) {
                $extension = $relatedCollection->get($item->getUniqueIdentifier());
                if ($extension !== null) {
                    $entity->addExtension($association->getPropertyName(), $extension);
                }

                continue;
            }

            $entity->assign([
                $association->getPropertyName() => $relatedCollection->get($item->getUniqueIdentifier()),
            ]);
        }
    }

    /**
     * @param EntityCollection<Entity> $collection
     * @param array<string, mixed> $fieldsForPartialLoading
     *
     * @return EntityCollection<Entity>
     */
    private function fetchAssociations(
        Criteria $criteria,
        EntityDefinition $definition,
        Context $context,
        EntityCollection $collection,
        FieldCollection $fields,
        array $fieldsForPartialLoading,
        bool $isPartialLoading,
    ): EntityCollection {
        if ($collection->count() <= 0) {
            return $collection;
        }

        foreach ($fields as $association) {
            if (!$association instanceof AssociationField) {
                continue;
            }

            // Do not re-use `$isPartialLoading` here, as this method could be called for associations
            // and only the initial call is relevant for marking the whole read as partial
            if ($fieldsForPartialLoading !== [] && !\array_key_exists($association->getPropertyName(), $fieldsForPartialLoading)) {
                continue;
            }

            if ($association instanceof OneToOneAssociationField || $association instanceof ManyToOneAssociationField) {
                $this->loadToOne(
                    $association,
                    $context,
                    $collection,
                    $criteria,
                    $fieldsForPartialLoading[$association->getPropertyName()] ?? [],
                    $isPartialLoading,
                );

                continue;
            }

            if ($association instanceof OneToManyAssociationField) {
                $this->loadOneToMany(
                    $criteria,
                    $definition,
                    $association,
                    $context,
                    $collection,
                    $fieldsForPartialLoading[$association->getPropertyName()] ?? [],
                    $isPartialLoading,
                );

                continue;
            }

            if ($association instanceof ManyToManyAssociationField) {
                $this->loadManyToMany(
                    $criteria,
                    $definition,
                    $association,
                    $context,
                    $collection,
                    $fieldsForPartialLoading[$association->getPropertyName()] ?? [],
                    $isPartialLoading,
                );
            }
        }

        foreach ($collection as $struct) {
            $struct->removeExtension(self::INTERNAL_MAPPING_STORAGE);
        }

        return $collection;
    }
}
