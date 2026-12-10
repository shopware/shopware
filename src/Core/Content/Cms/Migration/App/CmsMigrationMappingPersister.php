<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\App;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingRegistry;
use Shopware\Core\Content\Cms\Migration\Mapping\YamlCmsMigrationMappingLoader;
use Shopware\Core\Framework\App\Lifecycle\Context\AppPersistContext;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Lock\LockFactory;

/**
 * Replaces the stored mappings of an app with the ones its files ship, validated like every other mapping, the way
 * the content system persists an app's presets and types.
 *
 * @internal
 */
#[Package('discovery')]
class CmsMigrationMappingPersister
{
    /**
     * @param EntityRepository<AppCmsMigrationMappingCollection> $repository
     */
    public function __construct(
        private readonly EntityRepository $repository,
        private readonly YamlCmsMigrationMappingLoader $loader,
        private readonly CmsMigrationMappingRegistry $registry,
        private readonly Connection $connection,
        private readonly LockFactory $lockFactory,
    ) {
    }

    public function persist(AppPersistContext $context): void
    {
        $appId = $context->app->getId();
        $mappings = $this->loader->loadDirectory($context->appFilesystem->path(YamlCmsMigrationMappingLoader::DIRECTORY));

        // Serialize concurrent persists of one app, so the replaced set is never computed from a stale snapshot.
        $lock = $this->lockFactory->createLock('cms_migration_mapping_persist_' . $appId, 15.0);
        $lock->acquire(true);

        try {
            $existingIds = $this->repository->searchIds((new Criteria())->addFilter(new EqualsFilter('appId', $appId)), $context->context)->getIds();
            if ($mappings === [] && $existingIds === []) {
                return;
            }

            $rows = [];
            foreach ($mappings as $kind => $byType) {
                foreach ($byType as $type => $mapping) {
                    $rows[] = ['id' => Uuid::randomHex(), 'appId' => $appId, 'kind' => $kind, 'type' => (string) $type, 'mapping' => $mapping];
                }
            }

            $this->connection->transactional(function () use ($existingIds, $rows, $context): void {
                if ($existingIds !== []) {
                    $this->repository->delete(array_map(static fn (string $id): array => ['id' => $id], array_values(array_filter($existingIds, \is_string(...)))), $context->context);
                }

                if ($rows !== []) {
                    $this->repository->create($rows, $context->context);
                }
            });
        } finally {
            $lock->release();
        }

        $this->registry->reset();
    }
}
