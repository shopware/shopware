<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Content\Cms\Aggregate\CmsBlock\CmsBlockCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsBlock\CmsBlockEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionDefinition;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Framework\Log\Package;

/**
 * Rebuilds the old page structure out of grid containers: a section becomes a container, a sidebar section a
 * two-column container, and a block a container that places its slots in a row. Spacing is left to the container
 * defaults.
 *
 * @internal
 *
 * @phpstan-import-type Node from CmsMigrationNodeFactory
 */
#[Package('discovery')]
class CmsLayoutStructureConverter
{
    /**
     * The slot order of a block, left to right.
     */
    private const SLOT_ORDER = ['left-top', 'left-bottom', 'left', 'center-left', 'center', 'center-right', 'right', 'content'];

    public function __construct(
        private readonly CmsElementConverter $elements,
        private readonly CmsMigrationNodeFactory $nodes,
    ) {
    }

    /**
     * @return Node
     */
    public function convertSection(CmsSectionEntity $section, string $rootSource, CmsMigrationNotes $notes): array
    {
        $blocks = $section->getBlocks() ?? new CmsBlockCollection();
        $convert = fn (CmsBlockCollection $blocks): array => array_values(array_map(
            fn (CmsBlockEntity $block): array => $this->convertBlock($block, $rootSource, $notes),
            $blocks->getElements(),
        ));

        $properties = [
            'fullWidth' => $section->getSizingMode() === 'full_width',
            ...$this->backgroundProperties($section->getBackgroundColor(), $section->getBackgroundMediaId(), $section->getBackgroundMediaMode(), true),
        ];
        $style = $this->visibilityStyle($section->getVisibility());

        if ($section->getType() !== CmsSectionDefinition::TYPE_SIDEBAR) {
            return $this->nodes->node(CmsMigrationNodeFactory::CONTAINER, $properties, ['content' => $convert($blocks)], $style);
        }

        // The old sidebar takes 4 of 12 columns from lg and 3 from xl, and stacks above the content below lg.
        $properties['align'] = 'start';
        $properties['gridLayout'] = [
            'lg' => ['columns' => [['type' => 'fraction', 'value' => 4], ['type' => 'fraction', 'value' => 8]], 'areas' => [['a1', 'a2']]],
            'xl' => ['columns' => [['type' => 'fraction', 'value' => 3], ['type' => 'fraction', 'value' => 9]], 'areas' => [['a1', 'a2']]],
            'sm' => ['columns' => [['type' => 'auto']], 'areas' => [['a1']]],
            'md' => ['columns' => [['type' => 'auto']], 'areas' => [['a1']]],
        ];
        // The old CMS hides the sidebar on mobile only, so it stays visible above the content on tablets.
        $sidebarStyle = $section->getMobileBehavior() === 'hidden'
            ? ['display' => ['xs' => false, 'sm' => false, 'md' => true, 'lg' => true, 'xl' => true, 'xxl' => true]]
            : [];

        return $this->nodes->node(CmsMigrationNodeFactory::CONTAINER, $properties, ['content' => [
            // Like the old storefront, a sidebar section renders only the blocks positioned in either of its columns.
            $this->nodes->node(CmsMigrationNodeFactory::CONTAINER, ['alignContent' => 'start'], ['content' => $convert($blocks->filterBySectionPosition('sidebar'))], $sidebarStyle),
            $this->nodes->node(CmsMigrationNodeFactory::CONTAINER, ['alignContent' => 'start'], ['content' => $convert($blocks->filterBySectionPosition('main'))]),
        ]], $style);
    }

    /**
     * A block becomes a container that places its slots in one row, which stacks into one column on mobile.
     * Only what the database holds is read, so the column widths of the old block templates are not carried over.
     *
     * @return Node
     */
    private function convertBlock(CmsBlockEntity $block, string $rootSource, CmsMigrationNotes $notes): array
    {
        $slots = array_values($block->getSlots()?->getElements() ?? []);
        usort($slots, fn (CmsSlotEntity $a, CmsSlotEntity $b): int => [$this->slotRank($a->getSlot()), $a->getSlot()] <=> [$this->slotRank($b->getSlot()), $b->getSlot()]);

        $properties = $this->backgroundProperties($block->getBackgroundColor(), $block->getBackgroundMediaId(), $block->getBackgroundMediaMode(), false);
        if (\count($slots) > 1) {
            $areas = array_map(static fn (int $index): string => 'a' . $index, range(1, \count($slots)));
            $properties['gridLayout'] = [
                'lg' => ['columns' => array_fill(0, \count($slots), ['type' => 'auto']), 'areas' => [$areas]],
                'sm' => ['columns' => [['type' => 'auto']], 'areas' => [['a1']]],
            ];
        }

        $children = [];
        foreach ($slots as $slot) {
            $converted = $this->elements->convertSlot(CmsSlotSource::fromSlot($slot, $block->getSectionPosition() ?? 'main'), $rootSource, $notes);
            // A grid area holds one child, so a slot migrated into several or no elements keeps its cell through a wrapper.
            $children[] = \count($converted) === 1 || \count($slots) === 1
                ? $converted[0] ?? $this->nodes->node(CmsMigrationNodeFactory::CONTAINER)
                : $this->nodes->node(CmsMigrationNodeFactory::CONTAINER, [], ['content' => $converted]);
        }

        return $this->nodes->node(CmsMigrationNodeFactory::CONTAINER, $properties, ['content' => $children], $this->visibilityStyle($block->getVisibility()));
    }

    /**
     * Ranks a slot left to right by its name, or by the part before its first dash, so `left-image` and
     * `left-text` sort before `center-image`.
     */
    private function slotRank(string $slotName): int
    {
        $rank = array_search($slotName, self::SLOT_ORDER, true);
        if ($rank === false) {
            $rank = array_search(explode('-', $slotName)[0], self::SLOT_ORDER, true);
        }

        return $rank === false ? \PHP_INT_MAX : $rank;
    }

    /**
     * @return array<string, mixed>
     */
    private function backgroundProperties(?string $color, ?string $mediaId, ?string $mediaMode, bool $fullWidth): array
    {
        $properties = [];
        if ($color !== null && $color !== '') {
            $properties['backgroundColor'] = $color;
        }

        if ($mediaId !== null) {
            $properties['backgroundImageId'] = $mediaId;
            $properties['backgroundImageMode'] = \in_array($mediaMode, ['auto', 'cover', 'contain'], true) ? $mediaMode : 'cover';
        }

        if ($properties !== []) {
            $properties['backgroundFullWidth'] = $fullWidth;
        }

        return $properties;
    }

    /**
     * Mobile covers the xs and sm breakpoints, tablet md and desktop the rest, as in the old CMS.
     *
     * @param array<string, mixed>|null $visibility
     *
     * @return array<string, mixed>
     */
    private function visibilityStyle(?array $visibility): array
    {
        $mobile = (bool) ($visibility['mobile'] ?? true);
        $tablet = (bool) ($visibility['tablet'] ?? true);
        $desktop = (bool) ($visibility['desktop'] ?? true);

        if ($mobile && $tablet && $desktop) {
            return [];
        }

        return ['display' => ['xs' => $mobile, 'sm' => $mobile, 'md' => $tablet, 'lg' => $desktop, 'xl' => $desktop, 'xxl' => $desktop]];
    }
}
