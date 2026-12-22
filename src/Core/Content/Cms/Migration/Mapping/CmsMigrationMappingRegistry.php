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
 */
#[Package('discovery')]
class CmsMigrationMappingRegistry implements ResetInterface
{
    /**
     * @var array<array-key, list<AbstractCmsMigrationMappingNode>>|null
     */
    private ?array $mappings = null;

    /**
     * @param iterable<AbstractCmsMigrationMappingLoader> $loaders
     */
    public function __construct(private readonly iterable $loaders)
    {
    }

    /**
     * @return list<AbstractCmsMigrationMappingNode>|null the nodes the old element becomes, null when no mapping exists for the element type
     */
    public function get(string $type): ?array
    {
        if ($this->mappings === null) {
            $this->mappings = [];
            foreach ($this->loaders as $loader) {
                $this->mappings = array_replace($this->mappings, $loader->load());
            }
        }

        return $this->mappings[$type] ?? null;
    }

    public function reset(): void
    {
        $this->mappings = null;
    }
}
