<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Overview;

use Shopware\Core\Framework\Log\Package;

/**
 * Counts, per layout, the entities of one assignable type that resolve to it in at least one sales channel. It
 * applies the order of `Adapter/FactoryHelper/EntityLayoutContextFactory::resolveLayoutId()` to every entity and
 * sales channel at once: the entity's assignment for the sales channel, its assignment for all sales channels, the
 * same two of its parent, then the default of the sales channel, which replaces the default for all sales channels
 * as soon as the sales channel has a config value of its own.
 *
 * A variant resolves on its own but counts with its parent: an entity and its variants are one unit, counted once
 * for each layout one of them resolves to.
 *
 * @internal
 */
#[Package('framework')]
final class LayoutUsageCalculator
{
    private const ALL_SALES_CHANNELS = '';

    /**
     * @param list<string> $salesChannelIds every sales channel an entity can be resolved in
     * @param array<string, string|null> $salesChannelDefaults the default layout of each sales channel that has a
     *                                                         config value of its own, `null` for a value naming no layout
     * @param list<array{entityId: string, parentId: string|null, salesChannelId: string|null, layoutId: string}> $assignments
     * @param int $unitCount the number of entities without a parent, assigned or not
     *
     * @return array<string, int> the usage, keyed by layout id; a layout nothing resolves to is missing
     */
    public function calculate(array $salesChannelIds, ?string $globalDefault, array $salesChannelDefaults, array $assignments, int $unitCount): array
    {
        $defaults = [];
        foreach ($salesChannelIds as $salesChannelId) {
            $defaults[$salesChannelId] = \array_key_exists($salesChannelId, $salesChannelDefaults) ? $salesChannelDefaults[$salesChannelId] : $globalDefault;
        }

        $assigned = [];
        $units = [];
        foreach ($assignments as $assignment) {
            $assigned[$assignment['entityId']][$assignment['salesChannelId'] ?? self::ALL_SALES_CHANNELS] = $assignment['layoutId'];
            $units[$assignment['parentId'] ?? $assignment['entityId']][$assignment['entityId']] = true;
        }

        $usage = [];
        foreach ($units as $unitId => $members) {
            // The unit's parent stands for every member without an assignment of its own: they resolve alike.
            $members[$unitId] = true;
            $layoutIds = [];

            foreach (array_keys($members) as $entityId) {
                foreach ($defaults as $salesChannelId => $default) {
                    $layoutId = $this->findAssignedLayoutId($assigned[$entityId] ?? [], $salesChannelId)
                        ?? $this->findAssignedLayoutId($assigned[$unitId] ?? [], $salesChannelId)
                        ?? $default;

                    if ($layoutId !== null) {
                        $layoutIds[$layoutId] = true;
                    }
                }
            }

            foreach (array_keys($layoutIds) as $layoutId) {
                $usage[$layoutId] = ($usage[$layoutId] ?? 0) + 1;
            }
        }

        $unassignedUnits = $unitCount - \count($units);
        if ($unassignedUnits > 0) {
            foreach (array_unique(array_filter($defaults)) as $layoutId) {
                $usage[$layoutId] = ($usage[$layoutId] ?? 0) + $unassignedUnits;
            }
        }

        return $usage;
    }

    /**
     * @param array<string, string> $assigned the layout an entity is assigned to, keyed by sales channel id
     */
    private function findAssignedLayoutId(array $assigned, string $salesChannelId): ?string
    {
        return $assigned[$salesChannelId] ?? $assigned[self::ALL_SALES_CHANNELS] ?? null;
    }
}
