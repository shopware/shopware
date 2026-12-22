<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\App;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @extends EntityCollection<AppCmsMigrationMappingEntity>
 */
#[Package('discovery')]
class AppCmsMigrationMappingCollection extends EntityCollection
{
    protected function getExpectedClass(): string
    {
        return AppCmsMigrationMappingEntity::class;
    }
}
