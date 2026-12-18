<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mutation;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutDiagnostics;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\DefaultMappingSeeder;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\ContentSystem\Resolution\ProvidedContext;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @final
 */
#[Package('framework')]
class MutationPipeline
{
    public function __construct(
        private readonly LayoutDiagnostics $diagnostics,
        private readonly ContextConsumerMirror $contextMirror,
        private readonly DefaultMappingSeeder $defaultMappingSeeder,
        private readonly SlotDefaultContentSeeder $slotDefaultContentSeeder,
        private readonly StoredMappingInspector $mappingInspector,
        private readonly RepeatedSlotResolver $repeatedSlots,
    ) {
    }

    /**
     * @param StoredTree $tree the decoded draft tree
     * @param list<ProvidedContext>|null $rootContext the bound source's root-ambient context, or null when none is bound
     */
    public function run(LayoutMutation $mutation, StoredTree $tree, ?array $rootContext): MutationResult
    {
        $applied = $mutation->apply($tree);
        $this->rejectDetachedItemBindings($tree, $applied);

        $seeded = $this->slotDefaultContentSeeder->seed($applied, $mutation->freshlyScaffolded());
        $scaffoldedIds = [...$mutation->freshlyScaffolded(), ...$seeded['seededIds']];
        $mutated = $this->defaultMappingSeeder->seed($seeded['tree'], $scaffoldedIds);

        $analysis = $this->diagnostics->analyze($mutated->roots, $rootContext, $mutated->rootSource);

        $wired = $this->contextMirror->apply($mutated, $analysis->resolutions, $scaffoldedIds);

        // Re-analyze only when the wiring changed the tree, so the returned diagnostics and resolutions describe the returned tree.
        if ($wired !== $mutated) {
            $analysis = $this->diagnostics->analyze($wired->roots, $rootContext, $wired->rootSource);
        }

        return MutationResult::fromAnalyzedMutation($wired, $analysis, $mutation, $seeded['seededIds']);
    }

    // SYNC-WITH: sw-experience-studio/util/element-mapping.util.ts applies the same rule to a sidebar tree drop.
    /**
     * An edit never takes an existing element that reads the current item out of its item source: neither out of every
     * repeated slot nor into a slot repeating other items. An element new to the tree has no earlier item source and is
     * only kept from landing outside every repeated slot; whether the item catalogue of its target offers its bindings
     * is left to diagnostics and the write gate. An element that already sat outside every repeated slot is left to
     * them too, so an edit can still bring it back.
     */
    private function rejectDetachedItemBindings(StoredTree $before, StoredTree $after): void
    {
        $previousIds = array_flip($before->ids());
        $previousItemSources = $this->repeatedSlots->itemSources($before->roots);
        $itemSources = $this->repeatedSlots->itemSources($after->roots);

        foreach ($this->flatten($after->roots) as $element) {
            $previousItemSource = $previousItemSources[$element->id] ?? null;
            $itemSource = $itemSources[$element->id] ?? null;
            $isNew = !isset($previousIds[$element->id]);

            $keepsItemSource = $isNew
                ? $itemSource !== null
                : $previousItemSource === null || $previousItemSource === $itemSource;

            if ($keepsItemSource || !$this->mappingInspector->readsCurrentItem($element)) {
                continue;
            }

            throw ContentSystemException::mutationItemBindingDetached($element->id, $previousItemSource, $itemSource);
        }
    }

    /**
     * @param list<StoredElement> $roots
     *
     * @return \Generator<StoredElement>
     */
    private function flatten(array $roots): \Generator
    {
        foreach ($roots as $root) {
            yield $root;

            foreach ($root->slots as $children) {
                yield from $this->flatten($children);
            }
        }
    }
}
