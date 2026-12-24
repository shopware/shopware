<?php declare(strict_types=1);

namespace Shopware\Core\Content\Seo\ScheduledTask;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Seo\SeoUrlRoute\EntitySeoUrlRouteInterface;
use Shopware\Core\Content\Seo\SeoUrlRoute\SeoUrlRouteRegistry;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableQuery;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Content\Seo\ScheduledTask\CleanupSeoUrlTaskHandlerTest
 */
#[Package('inventory')]
#[AsMessageHandler(handles: CleanupSeoUrlTask::class)]
final class CleanupSeoUrlTaskHandler extends ScheduledTaskHandler
{
    private const BATCH_SIZE = 1000;

    private const GRACE_PERIOD_DAYS = 30;

    /**
     * @param EntityRepository<ScheduledTaskCollection> $repository
     * @param iterable<EntitySeoUrlRouteInterface> $entitySeoUrlRoutes
     */
    public function __construct(
        EntityRepository $repository,
        LoggerInterface $logger,
        private readonly Connection $connection,
        private readonly SeoUrlRouteRegistry $seoUrlRouteRegistry,
        private readonly iterable $entitySeoUrlRoutes,
        private readonly ClockInterface $clock
    ) {
        parent::__construct($repository, $logger);
    }

    public function run(): void
    {
        $now = $this->clock->now();
        $gracePeriodStart = $now->sub(new \DateInterval('P' . self::GRACE_PERIOD_DAYS . 'D'));

        foreach ($this->getRouteNamesByEntity() as $entityName => $routeNames) {
            $table = EntityDefinitionQueryHelper::escape($entityName);
            $lastId = '';

            $this->unmarkSeoUrlsOfExistingEntities($table, $routeNames);

            while (($ids = $this->fetchOrphanedIds($table, $routeNames, $lastId)) !== []) {
                $this->markAsOrphaned($ids, $now);
                $this->deleteOrphanedBefore($table, $ids, $gracePeriodStart);

                $lastId = $ids[array_key_last($ids)];
            }
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private function getRouteNamesByEntity(): array
    {
        $routeNames = [];

        foreach ([...$this->seoUrlRouteRegistry->getSeoUrlRoutes(), ...$this->entitySeoUrlRoutes] as $route) {
            $config = $route->getConfig();
            $routeNames[$config->getDefinition()->getEntityName()][] = $config->getRouteName();
        }

        return $routeNames;
    }

    /**
     * @param list<string> $routeNames
     */
    private function unmarkSeoUrlsOfExistingEntities(string $table, array $routeNames): void
    {
        RetryableQuery::retryable($this->connection, function () use ($table, $routeNames): void {
            $this->connection->executeStatement(
                'UPDATE seo_url
                 SET orphaned_at = NULL
                 WHERE orphaned_at IS NOT NULL
                   AND route_name IN (:routeNames)
                   AND EXISTS (SELECT 1 FROM ' . $table . ' entity WHERE entity.id = seo_url.foreign_key)',
                ['routeNames' => $routeNames],
                ['routeNames' => ArrayParameterType::STRING]
            );
        });
    }

    /**
     * @param list<string> $ids
     */
    private function markAsOrphaned(array $ids, \DateTimeImmutable $now): void
    {
        RetryableQuery::retryable($this->connection, function () use ($ids, $now): void {
            $this->connection->executeStatement(
                'UPDATE seo_url SET orphaned_at = :now WHERE id IN (:ids) AND orphaned_at IS NULL',
                ['now' => $now->format(Defaults::STORAGE_DATE_TIME_FORMAT), 'ids' => $ids],
                ['ids' => ArrayParameterType::BINARY]
            );
        });
    }

    /**
     * @param list<string> $ids
     */
    private function deleteOrphanedBefore(string $table, array $ids, \DateTimeImmutable $gracePeriodStart): void
    {
        RetryableQuery::retryable($this->connection, function () use ($table, $ids, $gracePeriodStart): void {
            $this->connection->executeStatement(
                'DELETE FROM seo_url
                 WHERE id IN (:ids)
                   AND orphaned_at < :gracePeriodStart
                   AND NOT EXISTS (SELECT 1 FROM ' . $table . ' entity WHERE entity.id = seo_url.foreign_key)',
                ['ids' => $ids, 'gracePeriodStart' => $gracePeriodStart->format(Defaults::STORAGE_DATE_TIME_FORMAT)],
                ['ids' => ArrayParameterType::BINARY]
            );
        });
    }

    /**
     * @param list<string> $routeNames
     *
     * @return list<string>
     */
    private function fetchOrphanedIds(string $table, array $routeNames, string $lastId): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT seo_url.id
             FROM seo_url
             LEFT JOIN ' . $table . ' entity ON entity.id = seo_url.foreign_key
             WHERE seo_url.id > :lastId
               AND seo_url.route_name IN (:routeNames)
               AND entity.id IS NULL
             ORDER BY seo_url.id
             LIMIT ' . self::BATCH_SIZE,
            ['lastId' => $lastId, 'routeNames' => $routeNames],
            ['lastId' => ParameterType::BINARY, 'routeNames' => ArrayParameterType::STRING]
        );

        return $ids;
    }
}
