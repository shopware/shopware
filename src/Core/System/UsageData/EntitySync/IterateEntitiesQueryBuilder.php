<?php declare(strict_types=1);

namespace Shopware\Core\System\UsageData\EntitySync;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\Expression\CompositeExpression;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\QueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\UsageData\Services\EntityDefinitionService;
use Shopware\Core\System\UsageData\UsageDataException;

/**
 * @internal
 */
#[Package('data-services')]
class IterateEntitiesQueryBuilder
{
    public function __construct(
        private readonly EntityDefinitionService $entityDefinitionService,
        private readonly Connection $connection,
        private readonly int $batchSize,
    ) {
    }

    public function create(
        string $entityName,
        Operation $operation,
        \DateTimeImmutable $currentRun,
        ?\DateTimeImmutable $lastRun,
    ): QueryBuilder {
        $definition = $this->entityDefinitionService->getAllowedEntityDefinition($entityName);

        if ($definition === null) {
            // we can throw here as this should not happen as we will only dispatch messages for allowed entities
            throw UsageDataException::entityNotAllowed($entityName);
        }

        return match ($operation) {
            Operation::CREATE => $this->excludeTestRecords($definition, $this->createQueryForCreatedEntities($definition, $currentRun, $lastRun)),
            Operation::UPDATE => $this->excludeTestRecords($definition, $this->createQueryForUpdatedEntities($definition, $currentRun, $lastRun)),
            Operation::DELETE => $this->createQueryForDeletedEntities($definition, $currentRun, $lastRun),
        };
    }

    private function createQueryBuilder(): QueryBuilder
    {
        return new QueryBuilder($this->connection);
    }

    private function createQueryForCreatedEntities(
        EntityDefinition $definition,
        \DateTimeInterface $currentRun,
        ?\DateTimeImmutable $lastRun,
    ): QueryBuilder {
        if ($lastRun === null) {
            return $this->getBaseQuery($definition);
        }

        $iterableQuery = $this->getBaseQuery($definition);
        $iterableQuery->andWhere(
            'created_at > :lastRun',
            'created_at <= :currentRun',
        );

        $iterableQuery->andWhere(
            CompositeExpression::or(
                $iterableQuery->expr()->isNull('updated_at'),
                $iterableQuery->expr()->lte('updated_at', ':currentRun')
            )
        );

        $iterableQuery->setParameter('lastRun', $lastRun->format(Defaults::STORAGE_DATE_TIME_FORMAT));
        $iterableQuery->setParameter('currentRun', $currentRun->format(Defaults::STORAGE_DATE_TIME_FORMAT));

        return $iterableQuery;
    }

    private function createQueryForUpdatedEntities(
        EntityDefinition $definition,
        \DateTimeInterface $currentRun,
        ?\DateTimeImmutable $lastRun,
    ): QueryBuilder {
        if ($lastRun === null) {
            throw UsageDataException::unexpectedOperationInInitialRun(Operation::UPDATE);
        }

        $iterableQuery = $this->getBaseQuery($definition);
        $iterableQuery->andWhere(
            'created_at <= :lastRun',
            'updated_at > :lastRun',
            'updated_at <= :currentRun',
        );

        $iterableQuery->setParameter('lastRun', $lastRun->format(Defaults::STORAGE_DATE_TIME_FORMAT));
        $iterableQuery->setParameter('currentRun', $currentRun->format(Defaults::STORAGE_DATE_TIME_FORMAT));

        return $iterableQuery;
    }

    private function createQueryForDeletedEntities(
        EntityDefinition $definition,
        \DateTimeInterface $currentRunDate,
        ?\DateTimeImmutable $lastRun,
    ): QueryBuilder {
        if ($lastRun === null) {
            throw UsageDataException::unexpectedOperationInInitialRun(Operation::DELETE);
        }

        $entityName = $definition->getEntityName();
        $escapedIdFieldStorageName = EntityDefinitionQueryHelper::escape('id');

        $query = $this->createQueryBuilder();
        $query->setTitle("UsageData EntitySync - iterate entity deletions for '$entityName'");
        $query->select(\sprintf(
            'LOWER(HEX(%s)) as %s',
            $escapedIdFieldStorageName,
            $escapedIdFieldStorageName,
        ));
        $query->from(EntityDefinitionQueryHelper::escape('usage_data_entity_deletion'));
        $query->where($query->expr()->eq(EntityDefinitionQueryHelper::escape('entity_name'), ':entityName'));
        $query->andWhere($query->expr()->lte(EntityDefinitionQueryHelper::escape('deleted_at'), ':currentRunDate'));
        $query->setParameter('entityName', $entityName);
        $query->setParameter('currentRunDate', $currentRunDate->format(Defaults::STORAGE_DATE_TIME_FORMAT));
        $query->setMaxResults($this->batchSize);

        return $query;
    }

    private function getBaseQuery(EntityDefinition $definition): QueryBuilder
    {
        $entityName = $definition->getEntityName();
        $escapedEntityName = EntityDefinitionQueryHelper::escape($entityName);

        $primaryKeys = $definition->getPrimaryKeys();
        $selections = [];

        foreach ($primaryKeys as $primaryKey) {
            if (!$primaryKey instanceof StorageAware) {
                continue;
            }

            if ($primaryKey instanceof VersionField) {
                continue;
            }

            if ($primaryKey instanceof ReferenceVersionField) {
                continue;
            }

            $escapedFieldStorageName = EntityDefinitionQueryHelper::escape($primaryKey->getStorageName());

            $selections[] = \sprintf(
                'LOWER(HEX(%s.%s)) as %s',
                $escapedEntityName,
                $escapedFieldStorageName,
                $escapedFieldStorageName,
            );
        }

        $queryBuilder = $this->createQueryBuilder();
        $queryBuilder->setTitle("UsageData EntitySync - iterate entities for '$entityName'");
        $queryBuilder->from($escapedEntityName);
        $queryBuilder->select(...$selections);
        $queryBuilder->setMaxResults($this->batchSize);
        $queryBuilder->setFirstResult(0);

        $queryBuilder = $this->checkLiveVersion($definition, $queryBuilder);

        return $queryBuilder;
    }

    /**
     * Created and updated test records are not sent: neither a row flagged with `isTest`, like a test order,
     * nor a row that belongs to a test order, like a line item or the refund of a capture of one of its transactions.
     * The path from a row to its order only passes through entities that usage data collects, see findPathToOrder().
     * Deleted rows are recorded without this check, so their ids are still sent, see EntityDeleteSubscriber.
     *
     * The condition comes after the ones of the operation: databases may check conditions in the order they are written,
     * and the lookup of the order is the most expensive one.
     */
    private function excludeTestRecords(EntityDefinition $definition, QueryBuilder $queryBuilder): QueryBuilder
    {
        $table = EntityDefinitionQueryHelper::escape($definition->getEntityName());
        $isTest = EntityDefinitionQueryHelper::escape('is_test');

        $isTestField = $definition->getField('isTest');
        if ($isTestField instanceof BoolField) {
            $queryBuilder->andWhere(\sprintf('%s.%s = 0', $table, EntityDefinitionQueryHelper::escape($isTestField->getStorageName())));

            return $queryBuilder;
        }

        $path = $this->findPathToOrder($definition);

        if ($path === null) {
            return $queryBuilder;
        }

        // the conditions of the operation and of the live version use unqualified columns like created_at,
        // which a join would make ambiguous, so the order is looked up in a subquery instead
        $testOrder = $this->createQueryBuilder();
        $testOrder->select('1');

        $previousAlias = $table;
        foreach ($path as $index => $foreignKey) {
            $reference = $foreignKey->getReferenceDefinition();
            $alias = 'test_order_path_' . $index;

            $condition = \sprintf(
                '%s.%s = %s.%s',
                $alias,
                EntityDefinitionQueryHelper::escape($foreignKey->getReferenceField()),
                $previousAlias,
                EntityDefinitionQueryHelper::escape($foreignKey->getStorageName()),
            );

            // the row itself is a live one, so it belongs to the live version of the order
            if ($reference->isVersionAware()) {
                $condition .= \sprintf(' AND %s.%s = :testOrderVersionId', $alias, EntityDefinitionQueryHelper::escape('version_id'));
            }

            if ($index === 0) {
                $testOrder->from(EntityDefinitionQueryHelper::escape($reference->getEntityName()), $alias);
                $testOrder->where($condition);
            } else {
                $testOrder->innerJoin($previousAlias, EntityDefinitionQueryHelper::escape($reference->getEntityName()), $alias, $condition);
            }

            $previousAlias = $alias;
        }

        $testOrder->andWhere(\sprintf('%s.%s = 1', $previousAlias, $isTest));

        $queryBuilder->andWhere(\sprintf('NOT EXISTS (%s)', $testOrder->getSQL()));
        $queryBuilder->setParameter('testOrderVersionId', Uuid::fromHexToBytes(Defaults::LIVE_VERSION));

        return $queryBuilder;
    }

    /**
     * Finds the shortest chain of foreign keys from the entity to the order its rows belong to,
     * for example from a refund through its capture and transaction.
     * It only passes through collected entities,
     * so the rows of an entity that reaches its order only through an entity that is not collected are still sent.
     *
     * @return non-empty-list<FkField>|null null when the rows of the entity do not belong to an order
     */
    private function findPathToOrder(EntityDefinition $definition): ?array
    {
        $visited = [$definition->getEntityName() => true];
        $queue = [[$definition, []]];

        while ($queue !== []) {
            [$current, $path] = array_shift($queue);

            foreach ($current->getFields() as $field) {
                if (!$field instanceof FkField || $field instanceof VersionField || $field instanceof ReferenceVersionField) {
                    continue;
                }

                $reference = $field->getReferenceDefinition();
                $referenceName = $reference->getEntityName();

                if ($referenceName === OrderDefinition::ENTITY_NAME) {
                    return [...$path, $field];
                }

                if (isset($visited[$referenceName]) || $this->entityDefinitionService->getAllowedEntityDefinition($referenceName) === null) {
                    continue;
                }

                $visited[$referenceName] = true;
                $queue[] = [$reference, [...$path, $field]];
            }
        }

        return null;
    }

    private function checkLiveVersion(EntityDefinition $definition, QueryBuilder $queryBuilder): QueryBuilder
    {
        $hasVersionFields = false;

        foreach ($definition->getFields() as $field) {
            if ($field instanceof VersionField || $field instanceof ReferenceVersionField) {
                $hasVersionFields = true;
                $queryBuilder->andWhere(
                    \sprintf('%s = :versionId', EntityDefinitionQueryHelper::escape($field->getStorageName())),
                );
            }
        }

        if ($hasVersionFields) {
            $queryBuilder->setParameter('versionId', Uuid::fromHexToBytes(Defaults::LIVE_VERSION));
        }

        return $queryBuilder;
    }
}
