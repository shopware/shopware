<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration\Mapping;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingValidator;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsMigrationMappingValidator::class)]
class CmsMigrationMappingValidatorTest extends TestCase
{
    public function testAcceptsAnElementMappingThatSplitsIntoSeveralElements(): void
    {
        $mapping = ['layout' => [[
            'component' => 'Sw:Grid:Container',
            'slots' => ['content' => [
                ['component' => 'Sw:Product:PriceDisplay', 'properties' => ['productId' => ['config' => 'product'], 'large' => true]],
                ['component' => 'Sw:Media:Gallery', 'properties' => ['mediaIds' => ['config' => 'sliderItems.*.mediaId']]],
                ['preset' => 'Sw:BuyBox'],
                ['component' => 'Sw:Content:Text', 'properties' => ['text' => ['config' => 'content', 'mappedFormat' => '<h1>%s</h1>']]],
                ['component' => 'Sw:Filter:Panel', 'properties' => ['displayType' => ['block' => 'sectionPosition', 'map' => ['sidebar' => 'vertical'], 'default' => 'inline']]],
            ]],
        ]]];

        static::assertSame($mapping, (new CmsMigrationMappingValidator())->validate($mapping, 'buy-box.yaml', false));
    }

    public function testAcceptsABlockMappingThatJoinsSlots(): void
    {
        $mapping = ['layout' => [
            ['slot' => 'left'],
            ['component' => 'Sw:Content:Text', 'properties' => ['text' => ['slot' => 'right', 'config' => 'content']]],
        ]];

        static::assertSame($mapping, (new CmsMigrationMappingValidator())->validate($mapping, 'block.yaml', true));
    }

    /**
     * @param array<string, mixed> $mapping
     */
    #[DataProvider('invalidMappings')]
    public function testRejectsAnInvalidMapping(array $mapping, bool $isBlock, string $path, string $reason): void
    {
        $this->expectExceptionObject(CmsException::migrationInvalidMapping('mapping.yaml', $path, $reason));

        (new CmsMigrationMappingValidator())->validate($mapping, 'mapping.yaml', $isBlock);
    }

    public static function invalidMappings(): \Generator
    {
        yield 'an element mapping without layout' => [
            ['nodes' => []],
            false,
            '',
            'unknown key "nodes", allowed are: layout',
        ];

        yield 'a block mapping with both a grid and a layout' => [
            ['gridLayout' => ['lg' => ['areas' => [['left']]]], 'layout' => []],
            true,
            '',
            'a block mapping declares exactly one of "gridLayout" and "layout"',
        ];

        yield 'a block grid without the lg areas' => [
            ['gridLayout' => ['sm' => ['areas' => [['left']]]]],
            true,
            'gridLayout',
            'the "lg" breakpoint with its "areas" is required',
        ];

        yield 'a slot node in an element mapping' => [
            ['layout' => [['slot' => 'left']]],
            false,
            'layout.0',
            'a "slot" node names an old slot and is only allowed in a block mapping',
        ];

        yield 'a node with neither component nor slot' => [
            ['layout' => [['properties' => []]]],
            false,
            'layout.0',
            'a node needs a "component", a "preset" or a "slot"',
        ];

        yield 'a block expression that names no slot' => [
            ['layout' => [['component' => 'Sw:Content:Text', 'properties' => ['text' => ['config' => 'content']]]]],
            true,
            'layout.0.properties.text.slot',
            'a block mapping names the old slot to read from',
        ];

        yield 'an element expression that names a slot' => [
            ['layout' => [['component' => 'Sw:Content:Text', 'properties' => ['text' => ['config' => 'content', 'slot' => 'left']]]]],
            false,
            'layout.0.properties.text.slot',
            'an element mapping reads its own config and names no slot',
        ];

        yield 'a config path with an empty segment' => [
            ['layout' => [['component' => 'Sw:Media:Gallery', 'properties' => ['mediaIds' => ['config' => 'sliderItems..mediaId']]]]],
            false,
            'layout.0.properties.mediaIds.config',
            'must name a config key of the old element, optionally followed by a path like "sliderItems.*.mediaId"',
        ];

        yield 'a preset node with further keys' => [
            ['layout' => [['preset' => 'Sw:BuyBox', 'properties' => []]]],
            false,
            'layout.0',
            'unknown key "properties", allowed are: preset',
        ];

        yield 'a mappedFormat without a placeholder' => [
            ['layout' => [['component' => 'Sw:Content:Text', 'properties' => ['text' => ['config' => 'content', 'mappedFormat' => '<h1></h1>']]]]],
            false,
            'layout.0.properties.text.mappedFormat',
            'must contain "%s" exactly once',
        ];

        yield 'a block expression reading an unknown block field' => [
            ['layout' => [['component' => 'Sw:Filter:Panel', 'properties' => ['displayType' => ['block' => 'type']]]]],
            false,
            'layout.0.properties.displayType.block',
            'must name a field of the old block, allowed are: sectionPosition',
        ];

        yield 'a block expression with a config path' => [
            ['layout' => [['component' => 'Sw:Filter:Panel', 'properties' => ['displayType' => ['block' => 'sectionPosition', 'config' => 'filters']]]]],
            false,
            'layout.0.properties.displayType',
            'unknown key "config", allowed are: block, map, default',
        ];

        yield 'a block expression whose map is no map' => [
            ['layout' => [['component' => 'Sw:Filter:Panel', 'properties' => ['displayType' => ['block' => 'sectionPosition', 'map' => 'vertical']]]]],
            false,
            'layout.0.properties.displayType.map',
            'must map old values to new values',
        ];

        yield 'a nested node with an unknown key' => [
            ['layout' => [['component' => 'Sw:Grid:Container', 'slots' => ['content' => [['component' => 'Sw:Content:Text', 'propertys' => []]]]]]],
            false,
            'layout.0.slots.content.0',
            'unknown key "propertys", allowed are: component, properties, slots, style, acceptsContext',
        ];
    }
}
