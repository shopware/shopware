<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\Mapping;

use Shopware\Core\Framework\Log\Package;

/**
 * Turns a mapping, as its file holds it, into the nodes the converter reads. The mapping must have passed
 * {@see CmsMigrationMappingValidator}.
 *
 * @internal
 */
#[Package('discovery')]
class CmsMigrationMappingSerializer
{
    /**
     * @param array<array-key, mixed> $mapping
     *
     * @return list<AbstractCmsMigrationMappingNode> the nodes the old element becomes
     */
    public function denormalize(array $mapping): array
    {
        return $this->nodes($mapping['layout']);
    }

    /**
     * @param list<array<string, mixed>> $nodes
     *
     * @return list<AbstractCmsMigrationMappingNode>
     */
    private function nodes(array $nodes): array
    {
        $denormalized = [];
        foreach ($nodes as $node) {
            if (isset($node['preset'])) {
                $denormalized[] = new CmsMigrationPresetMappingNode($node['preset']);

                continue;
            }

            $slots = [];
            foreach ($node['slots'] ?? [] as $name => $children) {
                $slots[$name] = $this->nodes($children);
            }

            $denormalized[] = new CmsMigrationElementMappingNode($node['component'], $node['properties'] ?? [], $slots, $node['style'] ?? [], $node['acceptsContext'] ?? []);
        }

        return $denormalized;
    }
}
