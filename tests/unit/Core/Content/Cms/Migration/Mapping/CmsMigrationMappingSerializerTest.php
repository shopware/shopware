<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration\Mapping;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationElementMappingNode;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingSerializer;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationPresetMappingNode;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsMigrationMappingSerializer::class)]
class CmsMigrationMappingSerializerTest extends TestCase
{
    public function testTurnsTheNodesOfAMappingIntoElementAndPresetNodes(): void
    {
        $mapping = ['layout' => [[
            'component' => 'Sw:Grid:Container',
            'properties' => ['gap' => 10],
            'style' => ['display' => ['xs' => false]],
            'acceptsContext' => ['product' => ['type' => 'single', 'required' => false, 'scope' => 'root']],
            'slots' => ['content' => [
                ['component' => 'Sw:Content:Text', 'properties' => ['text' => ['config' => 'content']]],
                ['preset' => 'Sw:BuyBox'],
            ]],
        ]]];

        static::assertEquals([new CmsMigrationElementMappingNode(
            'Sw:Grid:Container',
            ['gap' => 10],
            ['content' => [
                new CmsMigrationElementMappingNode('Sw:Content:Text', ['text' => ['config' => 'content']]),
                new CmsMigrationPresetMappingNode('Sw:BuyBox'),
            ]],
            ['display' => ['xs' => false]],
            ['product' => ['type' => 'single', 'required' => false, 'scope' => 'root']],
        )], (new CmsMigrationMappingSerializer())->denormalize($mapping));
    }

    public function testTurnsAnEmptyMappingIntoNoNodes(): void
    {
        static::assertSame([], (new CmsMigrationMappingSerializer())->denormalize(['layout' => []]));
    }
}
