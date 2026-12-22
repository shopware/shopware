<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\Mapping;

use Shopware\Core\Framework\Log\Package;

/**
 * A source of migration mappings, mirroring the content-system type and preset loaders: files through
 * {@see YamlCmsMigrationMappingLoader}, stored app mappings through {@see DatabaseCmsMigrationMappingLoader}.
 *
 * @internal
 */
#[Package('discovery')]
abstract class AbstractCmsMigrationMappingLoader
{
    /**
     * @return array<array-key, list<AbstractCmsMigrationMappingNode>> the nodes of each mapping, keyed by the old element type, an int key for a type named like a number
     */
    abstract public function load(): array;
}
