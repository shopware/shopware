<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Migration\CmsMigrationNode;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsMigrationNode::class)]
class CmsMigrationNodeTest extends TestCase
{
    public function testGetsANewIdUnlessOneIsGiven(): void
    {
        $first = new CmsMigrationNode('Sw:Content:Text');
        $second = new CmsMigrationNode('Sw:Content:Text');

        static::assertTrue(Uuid::isValid($first->id));
        static::assertNotSame($first->id, $second->id);
        static::assertSame('given', (new CmsMigrationNode('Sw:Content:Text', id: 'given'))->id);
    }

    public function testHoldsTheChildrenOfAContainerInItsContentSlot(): void
    {
        $child = new CmsMigrationNode('Sw:Content:Text');

        $container = CmsMigrationNode::container([$child], ['gap' => 10], ['padding' => '16px']);

        static::assertSame(CmsMigrationNode::CONTAINER, $container->component);
        static::assertSame(['content' => [$child]], $container->slots);
        static::assertSame(['gap' => 10], $container->properties);
        static::assertSame(['padding' => '16px'], $container->style);
        static::assertSame(['content' => []], CmsMigrationNode::container()->slots);
    }

    public function testBuildsAPresetElementWithItsChildrenUnderNewIds(): void
    {
        $node = CmsMigrationNode::fromPreset([
            'id' => 'preset-container',
            'component' => CmsMigrationNode::CONTAINER,
            'properties' => ['gap' => 10],
            'style' => ['padding' => '16px'],
            'acceptsContext' => ['product' => ['source' => ['type' => 'root', 'id' => 'product']]],
            'slots' => ['content' => [['id' => 'preset-text', 'component' => 'Sw:Content:Text']]],
        ]);

        static::assertSame(CmsMigrationNode::CONTAINER, $node->component);
        static::assertSame(['gap' => 10], $node->properties);
        static::assertSame(['padding' => '16px'], $node->style);
        static::assertSame(['product' => ['source' => ['type' => 'root', 'id' => 'product']]], $node->acceptsContext);
        static::assertNotSame('preset-container', $node->id);
        static::assertSame('Sw:Content:Text', $node->slots['content'][0]->component);
        static::assertNotSame('preset-text', $node->slots['content'][0]->id);
    }

    public function testReplacesTheGivenPartsAndKeepsTheOthersAndTheId(): void
    {
        $node = new CmsMigrationNode('Sw:Content:Text', ['text' => 'a'], [], ['padding' => '4px'], [], 'node');
        $child = new CmsMigrationNode('Sw:Content:Text');

        $changed = $node->with(properties: ['text' => 'b'], slots: ['content' => [$child]]);

        static::assertSame(['text' => 'b'], $changed->properties);
        static::assertSame(['content' => [$child]], $changed->slots);
        static::assertSame(['padding' => '4px'], $changed->style);
        static::assertSame('node', $changed->id);
        static::assertSame(['text' => 'a'], $node->properties);
    }

    public function testListsTheChildrenOfAllSlotsInSlotOrder(): void
    {
        $first = new CmsMigrationNode('Sw:Content:Text', id: 'first');
        $second = new CmsMigrationNode('Sw:Content:Text', id: 'second');
        $third = new CmsMigrationNode('Sw:Content:Text', id: 'third');

        $node = new CmsMigrationNode('Sw:Tabs:Panel', slots: ['tab-1' => [$first, $second], 'tab-2' => [$third]]);

        static::assertSame([$first, $second, $third], $node->children());
        static::assertSame([], $first->children());
    }

    public function testEncodesTheElementWithItsChildrenAndWithoutEmptyParts(): void
    {
        $node = new CmsMigrationNode(
            CmsMigrationNode::CONTAINER,
            ['gap' => 10],
            ['content' => [new CmsMigrationNode('Sw:Content:Text', id: 'child')]],
            id: 'parent',
        );

        static::assertSame([
            'id' => 'parent',
            'component' => CmsMigrationNode::CONTAINER,
            'properties' => ['gap' => 10],
            'slots' => ['content' => [['id' => 'child', 'component' => 'Sw:Content:Text']]],
        ], $node->toArray());
    }
}
