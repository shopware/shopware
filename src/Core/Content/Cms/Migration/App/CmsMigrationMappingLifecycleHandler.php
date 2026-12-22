<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\App;

use Shopware\Core\Framework\App\Lifecycle\Context\AppPersistContext;
use Shopware\Core\Framework\App\Lifecycle\Handler\AbstractLifecycleHandler;
use Shopware\Core\Framework\Log\Package;

/**
 * Stores an app's mappings on install and update; deleting the app deletes them through the foreign key.
 *
 * @internal only for use by the app-system
 */
#[Package('discovery')]
class CmsMigrationMappingLifecycleHandler extends AbstractLifecycleHandler
{
    public function __construct(private readonly CmsMigrationMappingPersister $persister)
    {
    }

    public function install(AppPersistContext $context): void
    {
        $this->persister->persist($context);
    }

    public function update(AppPersistContext $context): void
    {
        $this->persister->persist($context);
    }
}
