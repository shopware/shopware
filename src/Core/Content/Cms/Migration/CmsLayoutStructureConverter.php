<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Content\Cms\Aggregate\CmsBlock\CmsBlockCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsBlock\CmsBlockEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionDefinition;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Framework\Log\Package;

/**
 * Rebuilds the old page structure out of grid containers: a section becomes a container, a sidebar section a
 * two-column container, and a block a container that places its slots in a row. Spacing is left to the container
 * defaults.
 *
 * @internal
 */
#[Package('discovery')]
class CmsLayoutStructureConverter
{
    /**
     * The type every block registered through the Admin Extension SDK is stored with.
     */
    public const APP_RENDERER_BLOCK = 'app-renderer';

    /**
     * The slot order of a block that is not registered through the Admin Extension SDK, left to right.
     */
    private const SLOT_ORDER = ['left-top', 'left-bottom', 'left', 'center-left', 'center', 'center-right', 'right', 'content'];

    public function __construct(
        private readonly CmsElementConverter $elements,
        private readonly CmsBlockPresetBuilder $presets,
    ) {
    }

    public function convertSection(CmsSectionEntity $section, string $rootSource): CmsMigrationNode
    {
        $blocks = $section->getBlocks() ?? new CmsBlockCollection();
        $convert = fn (CmsBlockCollection $blocks): array => array_values(array_map(
            fn (CmsBlockEntity $block): CmsMigrationNode => $this->convertBlock($block, $rootSource),
            $blocks->getElements(),
        ));

        $properties = [
            'fullWidth' => $section->getSizingMode() === 'full_width',
            ...$this->backgroundProperties($section->getBackgroundColor(), $section->getBackgroundMediaId(), $section->getBackgroundMediaMode(), true),
        ];
        $style = CmsMigrationLayout::visibility($section->getVisibility());

        if ($section->getType() !== CmsSectionDefinition::TYPE_SIDEBAR) {
            return CmsMigrationNode::container($convert($blocks), $properties, $style);
        }

        $properties = [...$properties, ...CmsMigrationLayout::SIDEBAR_SECTION_PROPERTIES];
        // The old CMS hides the sidebar on mobile only, so it stays visible above the content on tablets.
        $sidebarStyle = $section->getMobileBehavior() === 'hidden' ? CmsMigrationLayout::visibility(['mobile' => false]) : [];

        return CmsMigrationNode::container([
            // Like the old storefront, a sidebar section renders only the blocks positioned in either of its columns.
            CmsMigrationNode::container($convert($blocks->filterBySectionPosition('sidebar')), CmsMigrationLayout::SIDEBAR_COLUMN_PROPERTIES, $sidebarStyle),
            CmsMigrationNode::container($convert($blocks->filterBySectionPosition('main')), CmsMigrationLayout::SIDEBAR_COLUMN_PROPERTIES),
        ], $properties, $style);
    }

    /**
     * A block becomes a container holding the layout preset named like the block, of the core or of the extension
     * that ships the block, filled with the migrated slots, see {@see CmsBlockPresetBuilder}. Without such a preset, the container places the slots in one row,
     * which stacks into one column on mobile.
     */
    private function convertBlock(CmsBlockEntity $block, string $rootSource): CmsMigrationNode
    {
        $slots = $this->orderedSlots($block);

        // Each migrated element takes its own place; a mapping that wants several in one place wraps them in a container.
        $cells = [];
        foreach ($slots as $slot) {
            $converted = $this->elements->convertSlot(CmsSlotSource::fromSlot($slot, $block->getSectionPosition() ?? 'main'), $rootSource);
            array_push($cells, ...$converted);
        }

        $properties = $this->backgroundProperties($block->getBackgroundColor(), $block->getBackgroundMediaId(), $block->getBackgroundMediaMode(), false);
        $style = CmsMigrationLayout::visibility($block->getVisibility());

        $preset = $this->presets->build($this->blockName($block), $cells, $block->getType() === self::APP_RENDERER_BLOCK);
        if ($preset !== null) {
            return CmsMigrationNode::container($preset, $properties, $style);
        }

        $gridLayout = CmsMigrationLayout::equalColumns(\count($cells));
        if ($gridLayout !== null) {
            $properties['gridLayout'] = $gridLayout;
        }

        return CmsMigrationNode::container($cells, $properties, $style);
    }

    /**
     * Blocks registered through the Admin Extension SDK are all stored as `app-renderer` and keep their own name
     * in the custom fields, where the old storefront looks it up as well.
     */
    private function blockName(CmsBlockEntity $block): string
    {
        $appBlockName = $block->getCustomFields()['appBlockName'] ?? null;

        return $block->getType() === self::APP_RENDERER_BLOCK && \is_string($appBlockName) ? $appBlockName : $block->getType();
    }

    /**
     * The slots of a block in reading order. A block registered through the Admin Extension SDK names its slots
     * after the order the app declared them in, such as `text-0` and `image-1`. Any other block's slots are ordered
     * left to right by their name, or by the part before its first dash, so `left-image` and `left-text` come before
     * `center-image`.
     *
     * @return list<CmsSlotEntity>
     */
    private function orderedSlots(CmsBlockEntity $block): array
    {
        // The storefront renders one slot per name, the last row of it, see CmsSlotCollection::getSlot(), so a duplicate
        // row of a slot, which some shops hold, is not migrated a second time.
        $slots = [];
        foreach ($block->getSlots() ?? [] as $slot) {
            $slots[$slot->getSlot()] = $slot;
        }
        $slots = array_values($slots);
        $order = $block->getType() === self::APP_RENDERER_BLOCK
            ? static fn (CmsSlotEntity $slot): array => [(int) substr((string) strrchr($slot->getSlot(), '-'), 1), $slot->getSlot()]
            : fn (CmsSlotEntity $slot): array => [$this->slotRank($slot->getSlot()), $slot->getSlot()];
        usort($slots, static fn (CmsSlotEntity $a, CmsSlotEntity $b): int => $order($a) <=> $order($b));

        return $slots;
    }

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
}
