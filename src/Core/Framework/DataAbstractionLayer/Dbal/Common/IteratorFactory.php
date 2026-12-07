<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\QueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityTranslationDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @final
 */
#[Package('framework')]
class IteratorFactory
{
    /**
     * @internal
     *
     * @param positive-int $indexingBatchSize
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly DefinitionInstanceRegistry $registry,
        private readonly int $indexingBatchSize = ProductIndexer::DEFAULT_INDEXING_BATCH_SIZE
    ) {
    }

    /**
     * @param array{offset: int|null}|null $lastId
     */
    public function createIterator(string|EntityDefinition $definition, ?array $lastId = null, ?int $limit = null, ?string $versionId = null): IterableQuery
    {
        if (\is_string($definition)) {
            $definition = $this->registry->getByEntityName($definition);
        }

        $entity = $definition->getEntityName();

        $escaped = EntityDefinitionQueryHelper::escape($entity);
        $query = new QueryBuilder($this->connection);
        $query->from($escaped);
        $query->setMaxResults($limit ?? $this->indexingBatchSize);

        if ($definition->isVersionAware() && $versionId !== null) {
            $versionColumn = 'version_id';

            if ($definition instanceof EntityTranslationDefinition) {
                $parent = $definition->getParentDefinition()->getClass();
                $referenceVersion = $definition->getPrimaryKeys()->filter(
                    static fn (Field $field) => $field instanceof ReferenceVersionField && $field->getVersionReferenceClass() === $parent
                )->first();

                if (!$referenceVersion instanceof ReferenceVersionField) {
                    throw DataAbstractionLayerException::versionFieldNotFound($definition->getEntityName());
                }

                $versionColumn = $referenceVersion->getStorageName();
            }

            $query->andWhere($escaped . '.' . EntityDefinitionQueryHelper::escape($versionColumn) . ' = :versionId');
            $query->setParameter('versionId', Uuid::fromHexToBytes($versionId));
        }

        if ($definition->hasAutoIncrement()) {
            $query->select($escaped . '.auto_increment', 'LOWER(HEX(' . $escaped . '.id)) as id');
            $query->andWhere($escaped . '.auto_increment > :lastId');
            $query->addOrderBy($escaped . '.auto_increment');
            $query->setParameter('lastId', 0);

            if ($lastId !== null) {
                $query->setParameter('lastId', $lastId['offset']);
            }

            return new LastIdQuery($query);
        }

        $id = $escaped . '.id';

        if ($definition instanceof EntityTranslationDefinition) {
            $translationField = $definition->getParentDefinition()->getTranslationField();
            if ($translationField === null) {
                throw DataAbstractionLayerException::missingParentForeignKey($definition->getParentDefinition()->getEntityName());
            }

            $id = $escaped . '.' . EntityDefinitionQueryHelper::escape($translationField->getReferenceField());
            $query->distinct();
            $query->orderBy($id);
        }

        $query->select($id, 'LOWER(HEX(' . $id . '))');
        $query->setFirstResult(0);
        if ($lastId !== null) {
            $query->setFirstResult((int) $lastId['offset']);
        }

        return new OffsetQuery($query);
    }
}
