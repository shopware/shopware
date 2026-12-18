<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mutation;

use Shopware\Core\Framework\ContentSystem\Diagnostics\DiagnosticsReport;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutAnalysis;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Resolution\PropertyResolution;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
final readonly class MutationResult
{
    /**
     * @param array<string, list<PropertyResolution>> $resolutions keyed by element id
     * @param list<string> $affectedElementIds
     * @param list<StoredElement> $orphaned subtrees detached by the op, returned so the caller can re-place them
     * @param list<string> $droppedWiring wiring keys the op dropped, reported so the caller can re-wire
     * @param array<string, StoredValue> $droppedProperties static property values the op could not carry over, keyed by property key
     */
    private function __construct(
        public StoredTree $layout,
        public array $resolutions,
        public DiagnosticsReport $diagnostics,
        public array $affectedElementIds,
        public array $orphaned = [],
        public array $droppedWiring = [],
        public array $droppedProperties = [],
    ) {
    }

    /**
     * The single owner of the result assembly for a mutation that has been applied and diagnosed, so the rule
     * restricting the carried resolutions to the affected set is stated once for every runner.
     *
     * @param list<string> $seededElementIds the elements {@see SlotDefaultContentSeeder} added after the operation, affected as well
     */
    public static function fromAnalyzedMutation(StoredTree $mutated, LayoutAnalysis $analysis, LayoutMutation $mutation, array $seededElementIds = []): self
    {
        $affected = [...$mutation->affected(), ...$seededElementIds];

        return new self(
            $mutated,
            array_intersect_key($analysis->resolutions, array_flip($affected)),
            $analysis->report,
            $affected,
            $mutation->orphaned(),
            $mutation->droppedWiring(),
            $mutation->droppedProperties(),
        );
    }

    /**
     * This result for the tree the write boundary admitted from {@see $layout}, which can differ from it by seeded
     * defaults, so the returned tree and its diagnostics describe what was stored.
     */
    public function withStoredLayout(StoredTree $stored, LayoutAnalysis $analysis): self
    {
        return new self(
            $stored,
            array_intersect_key($analysis->resolutions, array_flip($this->affectedElementIds)),
            $analysis->report,
            $this->affectedElementIds,
            $this->orphaned,
            $this->droppedWiring,
            $this->droppedProperties,
        );
    }

    /**
     * @param array<string, list<PropertyResolution>> $resolutions keyed by element id
     * @param list<string> $affectedElementIds
     * @param list<StoredElement> $orphaned
     * @param list<string> $droppedWiring
     * @param array<string, StoredValue> $droppedProperties keyed by property key
     */
    public static function fromParts(
        StoredTree $layout,
        array $resolutions,
        DiagnosticsReport $diagnostics,
        array $affectedElementIds,
        array $orphaned = [],
        array $droppedWiring = [],
        array $droppedProperties = [],
    ): self {
        return new self($layout, $resolutions, $diagnostics, $affectedElementIds, $orphaned, $droppedWiring, $droppedProperties);
    }
}
