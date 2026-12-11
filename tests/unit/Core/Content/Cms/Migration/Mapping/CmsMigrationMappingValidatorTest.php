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

        static::assertSame($mapping, (new CmsMigrationMappingValidator())->validate($mapping, 'buy-box.yaml'));
    }

    /**
     * @param array<string, mixed> $mapping
     */
    #[DataProvider('invalidMappings')]
    public function testRejectsAnInvalidMapping(array $mapping, string $path, string $reason): void
    {
        $this->expectExceptionObject(CmsException::migrationInvalidMapping('mapping.yaml', $path, $reason));

        (new CmsMigrationMappingValidator())->validate($mapping, 'mapping.yaml');
    }

    public static function invalidMappings(): \Generator
    {
        yield 'a mapping without layout' => [
            ['nodes' => []],
            '',
            'unknown key "nodes", allowed are: layout',
        ];

        yield 'a slot node' => [
            ['layout' => [['slot' => 'left']]],
            'layout.0',
            'unknown key "slot", allowed are: component, properties, slots, style, acceptsContext',
        ];

        yield 'a node without component' => [
            ['layout' => [['properties' => []]]],
            'layout.0',
            'a node needs a "component" or a "preset"',
        ];

        yield 'an expression that names a slot' => [
            ['layout' => [['component' => 'Sw:Content:Text', 'properties' => ['text' => ['config' => 'content', 'slot' => 'left']]]]],
            'layout.0.properties.text',
            'unknown key "slot", allowed are: config, map, default, mapTo, mappedFormat',
        ];

        yield 'a config path with an empty segment' => [
            ['layout' => [['component' => 'Sw:Media:Gallery', 'properties' => ['mediaIds' => ['config' => 'sliderItems..mediaId']]]]],
            'layout.0.properties.mediaIds.config',
            'must name a config key of the old element, optionally followed by a path like "sliderItems.*.mediaId"',
        ];

        yield 'a preset node with further keys' => [
            ['layout' => [['preset' => 'Sw:BuyBox', 'properties' => []]]],
            'layout.0',
            'unknown key "properties", allowed are: preset',
        ];

        yield 'a mappedFormat without a placeholder' => [
            ['layout' => [['component' => 'Sw:Content:Text', 'properties' => ['text' => ['config' => 'content', 'mappedFormat' => '<h1></h1>']]]]],
            'layout.0.properties.text.mappedFormat',
            'must contain "%s" exactly once',
        ];

        yield 'a block expression reading an unknown block field' => [
            ['layout' => [['component' => 'Sw:Filter:Panel', 'properties' => ['displayType' => ['block' => 'type']]]]],
            'layout.0.properties.displayType.block',
            'must name a field of the old block, allowed are: sectionPosition',
        ];

        yield 'a block expression with a config path' => [
            ['layout' => [['component' => 'Sw:Filter:Panel', 'properties' => ['displayType' => ['block' => 'sectionPosition', 'config' => 'filters']]]]],
            'layout.0.properties.displayType',
            'unknown key "config", allowed are: block, map, default',
        ];

        yield 'a block expression whose map is no map' => [
            ['layout' => [['component' => 'Sw:Filter:Panel', 'properties' => ['displayType' => ['block' => 'sectionPosition', 'map' => 'vertical']]]]],
            'layout.0.properties.displayType.map',
            'must map old values to new values',
        ];

        yield 'a nested node with an unknown key' => [
            ['layout' => [['component' => 'Sw:Grid:Container', 'slots' => ['content' => [['component' => 'Sw:Content:Text', 'propertys' => []]]]]]],
            'layout.0.slots.content.0',
            'unknown key "propertys", allowed are: component, properties, slots, style, acceptsContext',
        ];
    }
}
