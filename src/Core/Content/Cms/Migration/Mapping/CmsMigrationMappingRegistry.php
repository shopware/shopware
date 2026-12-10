<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\Mapping;

use Shopware\Core\Framework\Log\Package;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Aggregates the tagged mapping loaders like the content-system type and preset registries do: files first, then
 * stored app mappings, so a later mapping of the same type replaces an earlier one. Only migrations read it, so
 * the result is kept for the process instead of a cache pool.
 *
 * @internal
 *
 * @phpstan-import-type Mappings from AbstractCmsMigrationMappingLoader
 */
#[Package('discovery')]
class CmsMigrationMappingRegistry implements ResetInterface
{
    /**
     * @var Mappings|null
     */
    private ?array $mappings = null;

    /**
     * @param iterable<AbstractCmsMigrationMappingLoader> $loaders
     */
    public function __construct(private readonly iterable $loaders)
    {
    }

    /**
     * @return array<string, mixed>|null the validated mapping, null when none exists for the type
     */
    public function get(CmsMigrationMappingKind $kind, string $type): ?array
    {
        if ($this->mappings === null) {
            $this->mappings = [];
            foreach ($this->loaders as $loader) {
                foreach ($loader->load() as $kindKey => $byType) {
                    $this->mappings[$kindKey] = [...$this->mappings[$kindKey] ?? [], ...$byType];
                }
            }
        }

        return $this->mappings[$kind->value][$type] ?? null;
    }

    public function reset(): void
    {
        $this->mappings = null;
    }
}
