<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\Mapping;

use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Content\Cms\Migration\App\AppCmsMigrationMappingCollection;
use Shopware\Core\Content\Cms\Migration\App\CmsMigrationMappingPersister;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;

/**
 * Loads the mappings active apps stored on install and update through {@see CmsMigrationMappingPersister}.
 * Empty in the dev environment, where {@see YamlCmsMigrationMappingLoader} reads the app files directly.
 *
 * @internal
 */
#[Package('discovery')]
class DatabaseCmsMigrationMappingLoader extends AbstractCmsMigrationMappingLoader
{
    /**
     * @param EntityRepository<AppCmsMigrationMappingCollection> $repository
     */
    public function __construct(
        private readonly CmsMigrationMappingValidator $validator,
        private readonly EntityRepository $repository,
        private readonly string $environment,
    ) {
    }

    public function load(): array
    {
        if ($this->environment === 'dev') {
            return [];
        }

        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('app.active', true))
            ->addSorting(new FieldSorting('app.createdAt'));

        $mappings = [];
        foreach ($this->repository->search($criteria, Context::createDefaultContext())->getEntities() as $stored) {
            $origin = \sprintf('app_cms_migration_mapping %s/%s', $stored->getKind(), $stored->getType());
            $kind = CmsMigrationMappingKind::tryFrom($stored->getKind())
                ?? throw CmsException::migrationInvalidMapping($origin, 'kind', 'unknown kind');

            $mappings[$kind->value][$stored->getType()] = $this->validator->validate($stored->getMapping(), $origin, $kind === CmsMigrationMappingKind::Block);
        }

        return $mappings;
    }
}
