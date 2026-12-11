<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Content\Cms\Aggregate\CmsBlock\CmsBlockCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsBlock\CmsBlockEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionDefinition;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionEntity;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingKind;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingRegistry;
use Shopware\Core\Framework\Log\Package;

/**
 * Rebuilds the old page structure out of grid containers: a section becomes a container, a sidebar section a
 * two-column container, and a block a container whose grid places the block's slots. Only the grid placement is
 * carried over; spacing is left to the container defaults.
 *
 * @internal
 *
 * @phpstan-import-type Node from CmsMigrationNodeFactory
 */
#[Package('discovery')]
class CmsLayoutStructureConverter
{
    /**
     * The slot order of a block without a block mapping, left to right.
     */
    private const SLOT_ORDER = ['left-top', 'left-bottom', 'left', 'center-left', 'center', 'center-right', 'right', 'content'];

    public function __construct(
        private readonly CmsMigrationMappingRegistry $mappings,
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
     * @return Node
     */
    private function convertBlock(CmsBlockEntity $block, string $rootSource, CmsMigrationNotes $notes): array
    {
        $sources = [];
        foreach ($block->getSlots()?->getElements() ?? [] as $slot) {
            $sources[$slot->getSlot()] = CmsSlotSource::fromSlot($slot, $block->getSectionPosition() ?? 'main');
        }

        $properties = $this->backgroundProperties($block->getBackgroundColor(), $block->getBackgroundMediaId(), $block->getBackgroundMediaMode(), false);

        $mapping = $this->mappings->get(CmsMigrationMappingKind::Block, $block->getType());
        if (isset($mapping['layout'])) {
            $children = $this->convertBlockLayout($mapping['layout'], $block, $sources, $rootSource, $notes);
        } else {
            [$order, $gridLayout] = $this->blockGrid($mapping['gridLayout'] ?? null, array_map('strval', array_keys($sources)));
            if ($gridLayout !== null) {
                $properties['gridLayout'] = $gridLayout;
            }

            $children = [];
            foreach ($order as $slotName) {
                $converted = $this->elements->convertSlot($sources[$slotName], $rootSource, $notes);
                // A grid area holds one child, so a slot migrated into several or no elements keeps its cell through a wrapper.
                $children[] = \count($converted) === 1 || $gridLayout === null
                    ? $converted[0] ?? $this->nodes->node(CmsMigrationNodeFactory::CONTAINER)
                    : $this->nodes->node(CmsMigrationNodeFactory::CONTAINER, [], ['content' => $converted]);
            }
        }

        return $this->nodes->node(CmsMigrationNodeFactory::CONTAINER, $properties, ['content' => $children], $this->visibilityStyle($block->getVisibility()));
    }

    /**
     * A block mapping with its own layout places slots through `slot` nodes and may read slot config into other
     * elements, joining old elements. A slot it neither places nor reads is appended, so no content is lost.
     *
     * @param list<array<string, mixed>> $layout
     * @param array<string, CmsSlotSource> $sources
     *
     * @return list<Node>
     */
    private function convertBlockLayout(array $layout, CmsBlockEntity $block, array $sources, string $rootSource, CmsMigrationNotes $notes): array
    {
        $scope = new CmsConversionScope($sources, null, $rootSource, $notes, $block->getSectionPosition() ?? 'main');
        $children = $this->elements->convertNodes($layout, $scope);

        foreach ($sources as $slotName => $source) {
            if (!$scope->isPlaced($slotName) && !$scope->isRead($slotName)) {
                $notes->add(\sprintf('Block "%s": slot "%s" is not placed by its block mapping and was appended.', $block->getType(), $slotName));
                array_push($children, ...$this->elements->convertSlot($source, $rootSource, $notes));
            }
        }

        return $children;
    }

    /**
     * The order the slots are placed in and the grid that places them. Area ids of a block mapping are slot names,
     * which are renamed to the positional ids the grid editor writes, because the grid places its nth child into
     * the nth area in order of first appearance.
     *
     * @param list<string> $slotNames
     *
     * @return array{0: list<string>, 1: array<string, mixed>|null}
     */
    private function blockGrid(mixed $gridLayout, array $slotNames): array
    {
        if (!\is_array($gridLayout)) {
            $order = $this->defaultSlotOrder($slotNames);
            if (\count($order) < 2) {
                return [$order, null];
            }

            return [$order, [
                'lg' => ['columns' => array_fill(0, \count($order), ['type' => 'auto']), 'areas' => [$this->areaIds(\count($order))]],
                'sm' => ['columns' => [['type' => 'auto']], 'areas' => [['a1']]],
            ]];
        }

        $order = array_values(array_unique(array_merge(...array_map(
            static fn (array $row): array => array_map('strval', $row),
            $gridLayout['lg']['areas'],
        ))));

        $areaIds = array_combine($order, $this->areaIds(\count($order)));
        foreach ($gridLayout as $breakpoint => $configuration) {
            $gridLayout[$breakpoint]['areas'] = array_map(
                static fn (array $row): array => array_map(static fn (string $cell): string => $areaIds[$cell] ?? $cell, $row),
                $configuration['areas'] ?? [],
            );
        }

        $placed = array_values(array_intersect($order, $slotNames));

        return [[...$placed, ...array_values(array_diff($slotNames, $placed))], $gridLayout];
    }

    /**
     * @return list<string>
     */
    private function areaIds(int $count): array
    {
        return array_map(static fn (int $index): string => 'a' . $index, range(1, $count));
    }

    /**
     * @param list<string> $slotNames
     *
     * @return list<string>
     */
    private function defaultSlotOrder(array $slotNames): array
    {
        usort($slotNames, static function (string $a, string $b): int {
            $rankA = array_search($a, self::SLOT_ORDER, true);
            $rankB = array_search($b, self::SLOT_ORDER, true);

            return [$rankA === false ? \PHP_INT_MAX : $rankA, $a] <=> [$rankB === false ? \PHP_INT_MAX : $rankB, $b];
        });

        return $slotNames;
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
