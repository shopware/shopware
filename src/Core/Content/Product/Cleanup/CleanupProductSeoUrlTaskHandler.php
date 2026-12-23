<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\Cleanup;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Seo\SeoUrlRoute\ProductStoreApiUrlRoute;
use Shopware\Core\Content\Seo\SeoUrlRoute\SeoUrlRouteRegistry;
use Shopware\Core\Defaults;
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
 * @see \Shopware\Tests\Integration\Core\Content\Product\Cleanup\CleanupProductSeoUrlTaskHandlerTest
 */
#[Package('inventory')]
#[AsMessageHandler(handles: CleanupProductSeoUrlTask::class)]
final class CleanupProductSeoUrlTaskHandler extends ScheduledTaskHandler
{
    private const BATCH_SIZE = 1000;

    private const GRACE_PERIOD_DAYS = 30;

    /**
     * @param EntityRepository<ScheduledTaskCollection> $repository
     */
    public function __construct(
        EntityRepository $repository,
        LoggerInterface $logger,
        private readonly Connection $connection,
        private readonly SeoUrlRouteRegistry $seoUrlRouteRegistry,
        private readonly ClockInterface $clock
    ) {
        parent::__construct($repository, $logger);
    }

    public function run(): void
    {
        $routeNames = $this->getProductRouteNames();
        $now = $this->clock->now();
        $gracePeriodStart = $now->sub(new \DateInterval('P' . self::GRACE_PERIOD_DAYS . 'D'));
        $lastId = '';

        $this->unmarkSeoUrlsOfExistingProducts();

        while (($ids = $this->fetchOrphanedIds($routeNames, $lastId)) !== []) {
            $this->markAsOrphaned($ids, $now);
            $this->deleteOrphanedBefore($ids, $gracePeriodStart);

            $lastId = $ids[array_key_last($ids)];
        }
    }

    private function unmarkSeoUrlsOfExistingProducts(): void
    {
        RetryableQuery::retryable($this->connection, function (): void {
            $this->connection->executeStatement(
                'UPDATE seo_url
                 SET orphaned_at = NULL
                 WHERE orphaned_at IS NOT NULL
                   AND EXISTS (SELECT 1 FROM product WHERE product.id = seo_url.foreign_key)'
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
    private function deleteOrphanedBefore(array $ids, \DateTimeImmutable $gracePeriodStart): void
    {
        RetryableQuery::retryable($this->connection, function () use ($ids, $gracePeriodStart): void {
            $this->connection->executeStatement(
                'DELETE FROM seo_url
                 WHERE id IN (:ids)
                   AND orphaned_at < :gracePeriodStart
                   AND NOT EXISTS (SELECT 1 FROM product WHERE product.id = seo_url.foreign_key)',
                ['ids' => $ids, 'gracePeriodStart' => $gracePeriodStart->format(Defaults::STORAGE_DATE_TIME_FORMAT)],
                ['ids' => ArrayParameterType::BINARY]
            );
        });
    }

    /**
     * @return list<string>
     */
    private function getProductRouteNames(): array
    {
        $routeNames = [ProductStoreApiUrlRoute::ROUTE_NAME];

        foreach ($this->seoUrlRouteRegistry->findByDefinition(ProductDefinition::ENTITY_NAME) as $route) {
            $routeNames[] = $route->getConfig()->getRouteName();
        }

        return $routeNames;
    }

    /**
     * @param list<string> $routeNames
     *
     * @return list<string>
     */
    private function fetchOrphanedIds(array $routeNames, string $lastId): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT seo_url.id
             FROM seo_url
             LEFT JOIN product ON product.id = seo_url.foreign_key
             WHERE seo_url.id > :lastId
               AND seo_url.route_name IN (:routeNames)
               AND product.id IS NULL
             ORDER BY seo_url.id
             LIMIT ' . self::BATCH_SIZE,
            ['lastId' => $lastId, 'routeNames' => $routeNames],
            ['lastId' => ParameterType::BINARY, 'routeNames' => ArrayParameterType::STRING]
        );

        return $ids;
    }
}
