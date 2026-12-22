<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Aggregate\CmsBlock\CmsBlockCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsBlock\CmsBlockEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionDefinition;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\Migration\CmsBlockPresetBuilder;
use Shopware\Core\Content\Cms\Migration\CmsElementConverter;
use Shopware\Core\Content\Cms\Migration\CmsLayoutStructureConverter;
use Shopware\Core\Content\Cms\Migration\CmsMigrationLayout;
use Shopware\Core\Content\Cms\Migration\CmsMigrationNode;
use Shopware\Core\Content\Cms\Migration\CmsSlotSource;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsLayoutStructureConverter::class)]
class CmsLayoutStructureConverterTest extends TestCase
{
    public function testConvertsASectionIntoAContainerOfItsBlocks(): void
    {
        $section = $this->section('default', [
            $this->block('text', ['content']),
            $this->block('text', ['content']),
        ]);
        $section->setSizingMode('full_width');
        $section->setBackgroundColor('#fff');
        $section->setBackgroundMediaId('media-id');
        $section->setBackgroundMediaMode('stretch');
        $section->setVisibility(['mobile' => false]);

        $node = $this->converter()->convertSection($section, 'category');

        static::assertSame(CmsMigrationNode::CONTAINER, $node->component);
        static::assertSame([
            'fullWidth' => true,
            'backgroundColor' => '#fff',
            'backgroundImageId' => 'media-id',
            'backgroundImageMode' => 'cover',
            'backgroundFullWidth' => true,
        ], $node->properties);
        static::assertSame(CmsMigrationLayout::visibility(['mobile' => false]), $node->style);
        static::assertCount(2, $node->slots['content']);
    }

    public function testSplitsASidebarSectionIntoItsSidebarAndContentColumns(): void
    {
        $section = $this->section(CmsSectionDefinition::TYPE_SIDEBAR, [
            $this->block('text', ['content'], 'main'),
            $this->block('category-navigation', ['content'], 'sidebar'),
        ]);
        $section->setMobileBehavior('hidden');

        $node = $this->converter()->convertSection($section, 'category');

        static::assertSame(['fullWidth' => false, ...CmsMigrationLayout::SIDEBAR_SECTION_PROPERTIES], $node->properties);
        [$sidebar, $main] = $node->slots['content'];
        static::assertSame(CmsMigrationLayout::SIDEBAR_COLUMN_PROPERTIES, $sidebar->properties);
        static::assertSame(CmsMigrationLayout::visibility(['mobile' => false]), $sidebar->style);
        static::assertSame(['category-navigation:content:sidebar'], $this->convertedSlots($sidebar));
        static::assertSame([], $main->style);
        static::assertSame(['text:content:main'], $this->convertedSlots($main));
    }

    public function testPlacesTheSlotsOfABlockWithoutPresetInOneRowFromLeftToRight(): void
    {
        $block = $this->block('image-three-column', ['right', 'left-image', 'center', 'left', 'acme']);
        $block->setBackgroundColor('#000');
        $block->setVisibility(['desktop' => false]);

        $node = $this->converter()->convertSection($this->section('default', [$block]), 'category')->slots['content'][0];

        static::assertSame(['image-three-column:left:main', 'image-three-column:left-image:main', 'image-three-column:center:main', 'image-three-column:right:main', 'image-three-column:acme:main'], $this->convertedSlots($node));
        static::assertSame(['backgroundColor' => '#000', 'backgroundFullWidth' => false, 'gridLayout' => CmsMigrationLayout::equalColumns(5)], $node->properties);
        static::assertSame(CmsMigrationLayout::visibility(['desktop' => false]), $node->style);
    }

    public function testMigratesADuplicateSlotOnce(): void
    {
        $block = $this->block('text', ['content', 'content']);

        $node = $this->converter()->convertSection($this->section('default', [$block]), 'category')->slots['content'][0];

        static::assertSame(['text:content:main'], $this->convertedSlots($node));
        static::assertSame([], $node->properties);
    }

    public function testLeavesNoPlaceForASlotWhoseMappingDropsTheElement(): void
    {
        $elements = static::createStub(CmsElementConverter::class);
        $elements->method('convertSlot')->willReturnCallback(
            static fn (CmsSlotSource $source): array => $source->type === 'text-three-column:left' ? [] : [new CmsMigrationNode('Sw:Content:Text', id: $source->type)],
        );
        $presets = $this->createMock(CmsBlockPresetBuilder::class);
        $presets->expects($this->once())
            ->method('build')
            ->willReturnCallback(function (string $blockType, array $cells): ?array {
                static::assertSame(['text-three-column:center', 'text-three-column:right'], $this->names(array_values($cells)));

                return null;
            });

        $node = $this->converter($elements, $presets)->convertSection($this->section('default', [$this->block('text-three-column', ['left', 'center', 'right'])]), 'category')->slots['content'][0];

        static::assertSame(['text-three-column:center', 'text-three-column:right'], $this->names($node->slots['content']));
        static::assertSame(CmsMigrationLayout::equalColumns(2), $node->properties['gridLayout']);
    }

    public function testGivesEachElementOfASlotMigratedIntoSeveralItsOwnPlace(): void
    {
        $elements = static::createStub(CmsElementConverter::class);
        $elements->method('convertSlot')->willReturn([new CmsMigrationNode('Sw:Media:Image', id: 'image'), new CmsMigrationNode('Sw:Content:Text', id: 'text')]);

        $node = $this->converter($elements)->convertSection($this->section('default', [$this->block('text', ['content'])]), 'category')->slots['content'][0];

        static::assertSame(['image', 'text'], $this->names($node->slots['content']));
        static::assertSame(CmsMigrationLayout::equalColumns(2), $node->properties['gridLayout']);
    }

    public function testFillsThePresetOfTheBlock(): void
    {
        $preset = [new CmsMigrationNode('Sw:Content:Text', id: 'preset')];
        $presets = $this->createMock(CmsBlockPresetBuilder::class);
        $presets->expects($this->once())
            ->method('build')
            ->willReturnCallback(function (string $blockType, array $cells, bool $isAppBlock) use ($preset): array {
                static::assertSame('image-text-row', $blockType);
                static::assertFalse($isAppBlock);
                static::assertSame(['image-text-row:left:main', 'image-text-row:center:main', 'image-text-row:right:main'], $this->names(array_values($cells)));

                return $preset;
            });

        $block = $this->block('image-text-row', ['right', 'center', 'left']);
        $node = $this->converter(presets: $presets)->convertSection($this->section('default', [$block]), 'category')->slots['content'][0];

        static::assertSame($preset, $node->slots['content']);
        static::assertSame([], $node->properties);
    }

    public function testOrdersTheSlotsOfAnAppBlockAsTheAppDeclaredThem(): void
    {
        $presets = $this->createMock(CmsBlockPresetBuilder::class);
        $presets->expects($this->once())
            ->method('build')
            ->willReturnCallback(function (string $blockType, array $cells, bool $isAppBlock): ?array {
                static::assertSame('acme-teaser', $blockType);
                static::assertTrue($isAppBlock);
                static::assertSame(['app-renderer:text-0:main', 'app-renderer:image-1:main', 'app-renderer:text-10:main'], $this->names(array_values($cells)));

                return null;
            });

        $block = $this->block(CmsLayoutStructureConverter::APP_RENDERER_BLOCK, ['text-10', 'image-1', 'text-0']);
        $block->setCustomFields(['appBlockName' => 'acme-teaser']);

        $this->converter(presets: $presets)->convertSection($this->section('default', [$block]), 'category');
    }

    private function converter(?CmsElementConverter $elements = null, ?CmsBlockPresetBuilder $presets = null): CmsLayoutStructureConverter
    {
        if ($elements === null) {
            $elements = static::createStub(CmsElementConverter::class);
            $elements->method('convertSlot')->willReturnCallback(
                static fn (CmsSlotSource $source, string $rootSource): array => [new CmsMigrationNode('Sw:Content:Text', id: $source->type . ':' . $source->sectionPosition)],
            );
        }

        return new CmsLayoutStructureConverter($elements, $presets ?? static::createStub(CmsBlockPresetBuilder::class));
    }

    /**
     * @param list<CmsBlockEntity> $blocks
     */
    private function section(string $type, array $blocks): CmsSectionEntity
    {
        $section = new CmsSectionEntity();
        $section->setId(Uuid::randomHex());
        $section->setType($type);
        $section->setSizingMode('boxed');
        $section->setBlocks(new CmsBlockCollection($blocks));

        return $section;
    }

    /**
     * @param list<string> $slotNames
     */
    private function block(string $type, array $slotNames, string $sectionPosition = 'main'): CmsBlockEntity
    {
        $slots = new CmsSlotCollection();
        foreach ($slotNames as $slotName) {
            $slot = new CmsSlotEntity();
            $slot->setId(Uuid::randomHex());
            $slot->setSlot($slotName);
            // Each slot of the block has its own type, so a converted element tells which slot it came from.
            $slot->setType($type . ':' . $slotName);
            $slots->add($slot);
        }

        $block = new CmsBlockEntity();
        $block->setId(Uuid::randomHex());
        $block->setType($type);
        $block->setSectionPosition($sectionPosition);
        $block->setSlots($slots);

        return $block;
    }

    /**
     * The converted slots of the first block of a column, or of a block container.
     *
     * @return list<string>
     */
    private function convertedSlots(CmsMigrationNode $node): array
    {
        $first = $node->slots['content'][0];

        return $first->component === CmsMigrationNode::CONTAINER ? $this->names($first->slots['content']) : $this->names($node->slots['content']);
    }

    /**
     * @param list<CmsMigrationNode> $nodes
     *
     * @return list<string>
     */
    private function names(array $nodes): array
    {
        return array_map(static fn (CmsMigrationNode $node): string => $node->id, $nodes);
    }
}
