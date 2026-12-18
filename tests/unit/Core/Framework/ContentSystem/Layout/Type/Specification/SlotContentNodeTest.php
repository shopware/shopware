<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Specification;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotContentNode;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SlotContentNode::class)]
class SlotContentNodeTest extends TestCase
{
    public function testKeepsANestedTree(): void
    {
        $text = new SlotContentNode('Sw:Content:Text', properties: ['text' => 'Badge']);

        $card = new SlotContentNode('Sw:Product:Card', ['layout' => 'listing'], ['footer-bottom' => [$text], 'badge' => []]);

        static::assertSame('Sw:Product:Card', $card->component);
        static::assertSame(['layout' => 'listing'], $card->properties);
        static::assertSame(['footer-bottom' => [$text], 'badge' => []], $card->slots);
    }

    public function testDeclaresNoPropertiesAndSlotsByDefault(): void
    {
        $node = new SlotContentNode('Sw:Content:Text');

        static::assertSame([], $node->properties);
        static::assertSame([], $node->slots);
    }

    public function testRejectsABlankComponent(): void
    {
        $this->expectExceptionObject(ContentSystemException::invalidFieldValueType('Slot content component', 'non-empty string', 'blank string'));

        new SlotContentNode(' ');
    }

    public function testRejectsANumericPropertyKey(): void
    {
        $this->expectExceptionObject(ContentSystemException::invalidMapKey('Slot content property map', 'int'));

        // @phpstan-ignore argument.type (the guard serves callers without static analysis)
        new SlotContentNode('Sw:Content:Text', properties: ['Badge']);
    }

    /**
     * @param array<array-key, mixed> $slots
     */
    #[DataProvider('malformedSlotsProvider')]
    public function testRejectsMalformedSlots(array $slots, ContentSystemException $expected): void
    {
        $this->expectExceptionObject($expected);

        new SlotContentNode('Sw:Product:Card', slots: $slots);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, ContentSystemException}>
     */
    public static function malformedSlotsProvider(): iterable
    {
        yield 'a slot map keyed by position instead of slot name' => [
            [[new SlotContentNode('Sw:Content:Text')]],
            ContentSystemException::invalidMapKey('Slot content slot map', 'int'),
        ];

        yield 'a single node in place of the slot\'s list' => [
            ['badge' => new SlotContentNode('Sw:Content:Text')],
            ContentSystemException::invalidMapValue('Slot content slot map', 'badge', 'list', SlotContentNode::class),
        ];

        yield 'children keyed by name instead of position' => [
            ['badge' => ['first' => new SlotContentNode('Sw:Content:Text')]],
            ContentSystemException::invalidMapValue('Slot content slot map', 'badge', 'list', 'array'),
        ];

        yield 'a child in its declared array shape instead of a node' => [
            ['badge' => [['component' => 'Sw:Content:Text']]],
            ContentSystemException::invalidMapValue('Slot content child list', 'badge', SlotContentNode::class, 'array'),
        ];
    }
}
