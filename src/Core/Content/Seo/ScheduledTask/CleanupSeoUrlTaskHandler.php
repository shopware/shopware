<?php declare(strict_types=1);

namespace Shopware\Core\Content\Seo\ScheduledTask;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Seo\SeoUrlRoute\EntitySeoUrlRouteInterface;
use Shopware\Core\Content\Seo\SeoUrlRoute\SeoUrlRouteRegistry;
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

    /**
     * @param EntityRepository<ScheduledTaskCollection> $repository
     * @param iterable<EntitySeoUrlRouteInterface> $entitySeoUrlRoutes
     */
    public function __construct(
        EntityRepository $repository,
        LoggerInterface $logger,
        private readonly Connection $connection,
        private readonly SeoUrlRouteRegistry $seoUrlRouteRegistry,
        private readonly iterable $entitySeoUrlRoutes
    ) {
        parent::__construct($repository, $logger);
    }

    public function run(): void
    {
        foreach ($this->getRouteNamesByEntity() as $entityName => $routeNames) {
            $table = EntityDefinitionQueryHelper::escape($entityName);
            $lastId = '';

            while (($ids = $this->fetchOrphanedIds($table, $routeNames, $lastId)) !== []) {
                $this->deleteOrphaned($table, $ids);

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
     * @param list<string> $ids
     */
    private function deleteOrphaned(string $table, array $ids): void
    {
        RetryableQuery::retryable($this->connection, function () use ($table, $ids): void {
            $this->connection->executeStatement(
                'DELETE FROM seo_url
                 WHERE id IN (:ids)
                   AND NOT EXISTS (SELECT 1 FROM ' . $table . ' entity WHERE entity.id = seo_url.foreign_key)',
                ['ids' => $ids],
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
