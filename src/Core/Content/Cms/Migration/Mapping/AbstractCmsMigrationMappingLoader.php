<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\Mapping;

use Shopware\Core\Framework\Log\Package;

/**
 * A source of migration mappings, mirroring the content-system type and preset loaders: files through
 * {@see YamlCmsMigrationMappingLoader}, stored app mappings through {@see DatabaseCmsMigrationMappingLoader}.
 *
 * @internal
 *
 * @phpstan-type Mappings array<string, array<string, mixed>>
 */
#[Package('discovery')]
abstract class AbstractCmsMigrationMappingLoader
{
    /**
     * @return Mappings validated mappings, keyed by the old element type
     */
    abstract public function load(): array;
}
