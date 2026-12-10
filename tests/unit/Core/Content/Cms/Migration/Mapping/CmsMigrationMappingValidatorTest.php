<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration\Mapping;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingValidator;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredElementCodec;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsMigrationMappingValidator::class)]
class CmsMigrationMappingValidatorTest extends TestCase
{
    public static function validMappings(): \Generator
    {
        yield 'an element mapping that splits into several elements' => [['layout' => [[
            'component' => 'Sw:Grid:Container',
            'slots' => ['content' => [
                ['component' => 'Sw:Product:PriceDisplay', 'properties' => ['productId' => ['config' => 'product'], 'large' => true]],
                ['component' => 'Sw:Media:Gallery', 'properties' => ['mediaIds' => ['config' => 'sliderItems.*.mediaId']]],
                ['preset' => 'Sw:BuyBox'],
                ['component' => 'Sw:Content:Text', 'properties' => ['text' => ['config' => 'content', 'mappedFormat' => '<h1>%s</h1>']]],
                ['component' => 'Sw:Filter:Panel', 'properties' => ['displayType' => ['block' => 'sectionPosition', 'map' => ['sidebar' => 'vertical'], 'default' => 'inline']]],
            ]],
        ]]]];
    }

    #[DataProvider('validMappings')]
    #[DoesNotPerformAssertions]
    public function testAcceptsAValidMapping(mixed $mapping): void
    {
        $this->createValidator()->validate($mapping, 'buy-box.yaml');
    }

    #[DataProvider('invalidMappings')]
    public function testRejectsAnInvalidMapping(mixed $mapping, string $path, string $reason): void
    {
        $this->expectExceptionObject(CmsException::migrationInvalidMapping('mapping.yaml', $path, $reason));

        $this->createValidator()->validate($mapping, 'mapping.yaml');
    }

    #[DataProvider('malformedStyleAndContext')]
    public function testRejectsAStyleOrContextAStoredElementCouldNotHoldWithItsPosition(mixed $mapping): void
    {
        try {
            $this->createValidator()->validate($mapping, 'mapping.yaml');
            static::fail('The malformed node must be rejected.');
        } catch (CmsException $exception) {
            static::assertSame(CmsException::MIGRATION_INVALID_MAPPING, $exception->getErrorCode());
            static::assertStringContainsString('mapping.yaml', $exception->getMessage());
            static::assertStringContainsString('layout.0.slots.content.0', $exception->getMessage());
        }
    }

    public static function malformedStyleAndContext(): \Generator
    {
        yield 'a style value for an unknown breakpoint' => [self::inContainer(['component' => 'Sw:Content:Text', 'style' => ['padding' => ['huge' => 12]]])];
        yield 'an accepted context without source' => [self::inContainer(['component' => 'Sw:Media:Image', 'acceptsContext' => ['media' => ['type' => 'entity']]])];
    }

    public static function invalidMappings(): \Generator
    {
        yield 'a file that is no map' => [
            'layout',
            '',
            'the file must contain a map',
        ];

        yield 'a layout that is no list' => [
            ['layout' => 'Sw:Content:Text'],
            'layout',
            'a mapping declares a list of nodes, which may be empty',
        ];

        yield 'nodes keyed by name' => [
            ['layout' => ['text' => ['component' => 'Sw:Content:Text']]],
            'layout',
            'must be a list of nodes',
        ];

        yield 'a node that is no map' => [
            ['layout' => ['Sw:Content:Text']],
            'layout.0',
            'a node must be a map',
        ];

        yield 'a preset node naming no preset' => [
            ['layout' => [['preset' => ['Sw:BuyBox']]]],
            'layout.0',
            'a "preset" node names a layout preset, like "Sw:BuyBox"',
        ];

        yield 'a mapTo that is no string' => [
            ['layout' => [['component' => 'Sw:Media:Image', 'properties' => ['mediaId' => ['config' => 'media', 'mapTo' => ['media']]]]]],
            'layout.0.properties.mediaId.mapTo',
            'must be a string',
        ];

        yield 'an expression whose map is no map' => [
            ['layout' => [['component' => 'Sw:Content:Text', 'properties' => ['text' => ['config' => 'content', 'map' => 'text']]]]],
            'layout.0.properties.text.map',
            'must map old values to new values',
        ];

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

        yield 'an expression without config' => [
            ['layout' => [['component' => 'Sw:Content:Text', 'properties' => ['text' => ['conifg' => 'content', 'default' => 'Hello']]]]],
            'layout.0.properties.text',
            'an expression reads a "config" or a "block" value',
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

        yield 'properties that are no map' => [
            ['layout' => [['component' => 'Sw:Content:Text', 'properties' => 'text']]],
            'layout.0.properties',
            'must be a map',
        ];

        yield 'slots given as a list' => [
            ['layout' => [['component' => 'Sw:Grid:Container', 'slots' => [[['component' => 'Sw:Content:Text']]]]]],
            'layout.0.slots',
            'must be a map',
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

    /**
     * A mapping with the node as the first child of a container, so its position is `layout.0.slots.content.0`.
     *
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>
     */
    private static function inContainer(array $node): array
    {
        return ['layout' => [['component' => 'Sw:Grid:Container', 'slots' => ['content' => [$node]]]]];
    }

    private function createValidator(): CmsMigrationMappingValidator
    {
        return new CmsMigrationMappingValidator(new StoredElementCodec(static::createStub(DataLoaderConfigSerializerProvider::class)));
    }
}
