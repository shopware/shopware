<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\Cleanup;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Seo\SeoUrlRoute\ProductStoreApiUrlRoute;
use Shopware\Core\Content\Seo\SeoUrlRoute\SeoUrlRouteRegistry;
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

    /**
     * @param EntityRepository<ScheduledTaskCollection> $repository
     */
    public function __construct(
        EntityRepository $repository,
        LoggerInterface $logger,
        private readonly Connection $connection,
        private readonly SeoUrlRouteRegistry $seoUrlRouteRegistry
    ) {
        parent::__construct($repository, $logger);
    }

    public function run(): void
    {
        $routeNames = $this->getProductRouteNames();
        $lastId = '';

        while (($ids = $this->fetchOrphanedIds($routeNames, $lastId)) !== []) {
            RetryableQuery::retryable($this->connection, function () use ($ids): void {
                $this->connection->executeStatement(
                    'DELETE FROM seo_url WHERE id IN (:ids)',
                    ['ids' => $ids],
                    ['ids' => ArrayParameterType::BINARY]
                );
            });

            $lastId = $ids[array_key_last($ids)];
        }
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
