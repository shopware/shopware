<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\Mapping;

use Shopware\Core\Framework\Log\Package;

/**
 * Whether a mapping migrates an old element or an old block; also the directory its files live in.
 *
 * @internal
 */
#[Package('discovery')]
enum CmsMigrationMappingKind: string
{
    case Element = 'elements';
    case Block = 'blocks';
}
