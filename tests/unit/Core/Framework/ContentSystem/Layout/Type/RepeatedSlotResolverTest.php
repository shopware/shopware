<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\CopilotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\ContentSystem\StoredElementBuilder;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeRegistry;

/**
 * `Sw:Listing` repeats `card` over its `listing` as `product` and renders `pagination` once; `Sw:Slider` repeats
 * `slide` over its `slides` as `media`.
 *
 * @internal
 */
#[Package('framework')]
#[CoversClass(RepeatedSlotResolver::class)]
class RepeatedSlotResolverTest extends TestCase
{
    private RepeatedSlotResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new RepeatedSlotResolver(TestElementTypeRegistry::of([
            'Sw:Listing' => $this->type('Sw:Listing', [
                new SlotSpecification('card', null, [], '', repeat: new SlotRepeatSpecification('listing', 'product')),
                new SlotSpecification('pagination', null, [], ''),
            ]),
            'Sw:Slider' => $this->type('Sw:Slider', [
                new SlotSpecification('slide', null, [], '', repeat: new SlotRepeatSpecification('slides', 'media')),
            ]),
            'Sw:Container' => $this->type('Sw:Container', [new SlotSpecification('content', null, [], '')]),
        ]));
    }

    /**
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function repeatProvider(): iterable
    {
        yield 'a repeated slot answers its item source' => ['Sw:Listing', 'card', 'product'];
        yield 'a slot rendered once has no repeat' => ['Sw:Listing', 'pagination', null];
        yield 'a slot the type does not declare has no repeat' => ['Sw:Listing', 'unknown', null];
        yield 'a slot of an unregistered component has no repeat' => ['Sw:Unregistered', 'card', null];
    }

    #[DataProvider('repeatProvider')]
    #[TestDox('reads the repeat declaration of one slot: $_dataName')]
    public function testRepeatOf(string $component, string $slotName, ?string $expectedItemSource): void
    {
        static::assertSame($expectedItemSource, $this->resolver->repeatOf($component, $slotName)?->as());
    }

    #[TestDox('answers the repeat over and as of a declared repeated slot')]
    public function testRepeatOfCarriesTheWholeDeclaration(): void
    {
        $repeat = $this->resolver->repeatOf('Sw:Listing', 'card');

        static::assertNotNull($repeat);
        static::assertSame('listing', $repeat->over());
    }

    #[TestDox('gives every element at any depth inside a repeated slot its item source and leaves the others out')]
    public function testItemSourcesCoverTheWholeSubtreeOfARepeatedSlot(): void
    {
        $price = new StoredElement('price', 'Sw:Price');
        $container = StoredElementBuilder::create('Sw:Container', 'container')->withSlot('content', [$price])->build();
        $pager = new StoredElement('pager', 'Sw:Pager');
        $listing = StoredElementBuilder::create('Sw:Listing', 'listing')
            ->withSlot('card', [$container])
            ->withSlot('pagination', [$pager])
            ->build();

        static::assertSame(
            ['container' => 'product', 'price' => 'product'],
            $this->resolver->itemSources([$listing, new StoredElement('outside', 'Sw:Text')]),
        );
    }

    #[TestDox('lets the closest enclosing repeated slot win for a nested repeated slot')]
    public function testItemSourcesOfANestedRepeatedSlotTakeTheInnerSource(): void
    {
        $image = new StoredElement('image', 'Sw:Image');
        $slider = StoredElementBuilder::create('Sw:Slider', 'slider')->withSlot('slide', [$image])->build();
        $listing = StoredElementBuilder::create('Sw:Listing', 'listing')->withSlot('card', [$slider])->build();

        static::assertSame(['slider' => 'product', 'image' => 'media'], $this->resolver->itemSources([$listing]));
    }

    #[TestDox('applies an enclosing item source to the given roots and their plain descendants')]
    public function testItemSourcesStartFromTheEnclosingItemSource(): void
    {
        $text = new StoredElement('text', 'Sw:Text');
        $container = StoredElementBuilder::create('Sw:Container', 'container')->withSlot('content', [$text])->build();

        static::assertSame(
            ['container' => 'product', 'text' => 'product'],
            $this->resolver->itemSources([$container], 'product'),
        );
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function enclosingItemSourceProvider(): iterable
    {
        yield 'an element deep inside a repeated slot takes its item source' => ['price', 'product'];
        yield 'the owner of the repeated slot sits in none' => ['listing', null];
        yield 'an element of a slot rendered once sits in none' => ['pager', null];
        yield 'an element in a nested repeated slot takes the inner source' => ['image', 'media'];
        yield 'an element missing from the forest has none' => ['missing', null];
    }

    #[DataProvider('enclosingItemSourceProvider')]
    #[TestDox('finds the item source of one element: $_dataName')]
    public function testEnclosingItemSource(string $elementId, ?string $expected): void
    {
        $price = new StoredElement('price', 'Sw:Price');
        $slider = StoredElementBuilder::create('Sw:Slider', 'slider')->withSlot('slide', [new StoredElement('image', 'Sw:Image')])->build();
        $container = StoredElementBuilder::create('Sw:Container', 'container')->withSlot('content', [$price, $slider])->build();
        $listing = StoredElementBuilder::create('Sw:Listing', 'listing')
            ->withSlot('card', [$container])
            ->withSlot('pagination', [new StoredElement('pager', 'Sw:Pager')])
            ->build();

        static::assertSame($expected, $this->resolver->enclosingItemSource([new StoredElement('first', 'Sw:Text'), $listing], $elementId));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function nestedRepeatedSlotProvider(): iterable
    {
        yield 'a repeated slot whose owner sits in a repeated slot nests' => ['inner-listing', 'card', true];
        yield 'a slot rendered once never nests' => ['inner-listing', 'pagination', false];
        yield 'a repeated slot whose owner sits in no repeated slot does not nest' => ['outer-listing', 'card', false];
    }

    #[DataProvider('nestedRepeatedSlotProvider')]
    #[TestDox('tells whether one slot is a repeated slot nested in another: $_dataName')]
    public function testIsNestedRepeatedSlot(string $ownerId, string $slotName, bool $expected): void
    {
        $inner = StoredElementBuilder::create('Sw:Listing', 'inner-listing')->build();
        $outer = StoredElementBuilder::create('Sw:Listing', 'outer-listing')->withSlot('card', [$inner])->build();
        $owner = $ownerId === 'outer-listing' ? $outer : $inner;

        static::assertSame($expected, $this->resolver->isNestedRepeatedSlot([$outer], $owner, $slotName));
    }

    #[TestDox('lists each filled repeated slot inside another at any depth, outer before inner, and skips empty ones and slots rendered once')]
    public function testFilledNestedRepeatedSlots(): void
    {
        $slider = StoredElementBuilder::create('Sw:Slider', 'slider')->withSlot('slide', [new StoredElement('image', 'Sw:Image')])->build();
        $innerListing = StoredElementBuilder::create('Sw:Listing', 'inner-listing')
            ->withSlot('card', [$slider])
            ->withSlot('pagination', [new StoredElement('pager', 'Sw:Pager')])
            ->build();
        $emptySlider = StoredElementBuilder::create('Sw:Slider', 'empty-slider')->withSlot('slide', [])->build();
        $container = StoredElementBuilder::create('Sw:Container', 'container')->withSlot('content', [$innerListing, $emptySlider])->build();
        $outer = StoredElementBuilder::create('Sw:Listing', 'outer-listing')->withSlot('card', [$container])->build();
        $standalone = StoredElementBuilder::create('Sw:Slider', 'standalone')->withSlot('slide', [new StoredElement('other', 'Sw:Image')])->build();

        static::assertSame(
            [
                ['elementId' => 'inner-listing', 'slot' => 'card'],
                ['elementId' => 'slider', 'slot' => 'slide'],
            ],
            $this->resolver->filledNestedRepeatedSlots([$outer, $standalone]),
        );
    }

    /**
     * @param list<SlotSpecification> $slots
     */
    private function type(string $name, array $slots): ContentSystemElementTypeSpecification
    {
        return new ContentSystemElementTypeSpecification($name, $name, '', null, null, new CopilotSpecification('', []), [], $slots);
    }
}
