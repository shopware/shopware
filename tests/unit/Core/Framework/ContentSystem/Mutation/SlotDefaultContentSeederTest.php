<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Mutation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Binding\Specification\BindingSpecification;
use Shopware\Core\Framework\ContentSystem\Binding\Specification\LoaderBinding;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\AbstractContentDataLoaderConfig;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotContentNode;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Mutation\SlotDefaultContentSeeder;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\ContentSystem\ContentSystemElementTypeSpecificationBuilder;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeRegistry;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SlotDefaultContentSeeder::class)]
class SlotDefaultContentSeederTest extends TestCase
{
    private AbstractContentSystemElementTypeRegistry $types;

    protected function setUp(): void
    {
        $this->types = TestElementTypeRegistry::of([
            'test:Listing' => ContentSystemElementTypeSpecificationBuilder::create('test:Listing')
                ->declared('listing', 'array')
                ->slot(new SlotSpecification('product-card', null, [], '', repeat: new SlotRepeatSpecification('listing', 'product'), defaultContent: [
                    new SlotContentNode('test:Card', properties: ['layout' => 'listing']),
                ]))
                ->slot(new SlotSpecification('pagination', null, [], ''))
                ->build(),
            'test:Card' => ContentSystemElementTypeSpecificationBuilder::create('test:Card')
                ->primitive('layout', 'string', default: 'default')
                ->primitive('border', 'boolean', default: false)
                ->slot(new SlotSpecification('badges', null, [], '', defaultContent: [new SlotContentNode('test:Text')]))
                ->slot(new SlotSpecification('footer', null, [], ''))
                ->build(),
            'test:Text' => ContentSystemElementTypeSpecificationBuilder::create('test:Text')
                ->primitive('text', 'string', default: 'Badge', translatable: true)
                ->build(),
            'test:Teaser' => ContentSystemElementTypeSpecificationBuilder::create('test:Teaser')
                ->slot(new SlotSpecification('content', null, [], '', defaultContent: [new SlotContentNode(
                    'test:Card',
                    properties: ['layout' => 'horizontal'],
                    slots: ['footer' => [new SlotContentNode('test:Text', properties: ['text' => 'Declared'])]],
                )]))
                ->build(),
        ]);
    }

    #[TestDox('seeds the declared element into an empty slot of a fresh scaffold, its stored defaults overlaid by the declared properties')]
    public function testSeedsTheDeclaredElementIntoAnEmptySlotOfAFreshScaffold(): void
    {
        $listing = new StoredElement('listing', 'test:Listing');

        $seeded = $this->seeder()->seed(new StoredTree([$listing], 'category'), ['listing']);

        $card = $seeded['tree']->roots[0]->slots['product-card'][0] ?? null;
        static::assertNotNull($card);
        static::assertSame('test:Card', $card->component);
        static::assertNotSame('listing', $card->id);
        static::assertEquals(['layout' => StoredValue::ofString('listing'), 'border' => StoredValue::ofBool(false)], $card->properties());
        static::assertSame('category', $seeded['tree']->rootSource);
        static::assertArrayNotHasKey('pagination', $seeded['tree']->roots[0]->slots);

        $badge = $card->slots['badges'][0] ?? null;
        static::assertNotNull($badge, 'A seeded element is a fresh scaffold and receives its own default content.');
        static::assertEquals(['text' => StoredValue::ofMap([Defaults::LANGUAGE_SYSTEM => StoredValue::ofString('Badge')])], $badge->properties());
        static::assertSame([$card->id, $badge->id], $seeded['seededIds']);
    }

    #[TestDox('builds declared nested elements and gives their own empty slots their default content')]
    public function testBuildsDeclaredNestedElements(): void
    {
        $seeded = $this->seeder()->seed(new StoredTree([new StoredElement('teaser', 'test:Teaser')]), ['teaser']);

        $card = $seeded['tree']->roots[0]->slots['content'][0];
        static::assertSame('horizontal', $card->property('layout')?->jsonSerialize());
        static::assertSame([Defaults::LANGUAGE_SYSTEM => 'Declared'], $card->slots['footer'][0]->property('text')?->jsonSerialize());
        static::assertSame([Defaults::LANGUAGE_SYSTEM => 'Badge'], $card->slots['badges'][0]->property('text')?->jsonSerialize());
        static::assertSame([$card->id, $card->slots['footer'][0]->id, $card->slots['badges'][0]->id], $seeded['seededIds']);
    }

    #[TestDox('treats an empty slot list like an absent slot')]
    public function testTreatsAnEmptySlotListLikeAnAbsentSlot(): void
    {
        $listing = new StoredElement('listing', 'test:Listing', slots: ['product-card' => []]);

        $seeded = $this->seeder()->seed(new StoredTree([$listing]), ['listing']);

        static::assertCount(1, $seeded['tree']->roots[0]->slots['product-card']);
    }

    public function testLeavesASlotThatHoldsAnElement(): void
    {
        $authored = new StoredElement('authored', 'test:Text');
        $listing = new StoredElement('listing', 'test:Listing', slots: ['product-card' => [$authored]]);
        $tree = new StoredTree([$listing]);

        $seeded = $this->seeder()->seed($tree, ['listing']);

        static::assertSame($tree, $seeded['tree']);
        static::assertSame([], $seeded['seededIds']);
    }

    #[TestDox('never refills the slot of an element that is no fresh scaffold, such as one an author emptied')]
    public function testLeavesElementsThatAreNoFreshScaffold(): void
    {
        $tree = new StoredTree([new StoredElement('listing', 'test:Listing', slots: ['product-card' => []])]);

        $seeded = $this->seeder()->seed($tree, []);

        static::assertSame($tree, $seeded['tree']);
        static::assertSame([], $seeded['seededIds']);
    }

    #[TestDox('skips an id missing from the tree and an unregistered component')]
    public function testSkipsUnknownIdsAndUnregisteredComponents(): void
    {
        $tree = new StoredTree([new StoredElement('foreign', 'test:Unregistered')]);

        $seeded = $this->seeder()->seed($tree, ['missing', 'foreign']);

        static::assertSame($tree, $seeded['tree']);
    }

    #[TestDox('leaves a repeated slot empty when its element sits inside another repeated slot')]
    public function testLeavesANestedRepeatedSlotEmpty(): void
    {
        $inner = new StoredElement('inner', 'test:Listing');
        $outer = new StoredElement('outer', 'test:Listing', slots: ['product-card' => [$inner]]);

        $seeded = $this->seeder()->seed(new StoredTree([$outer]), ['inner']);

        static::assertArrayNotHasKey('product-card', $seeded['tree']->roots[0]->slots['product-card'][0]->slots);
        static::assertSame([], $seeded['seededIds']);
    }

    #[TestDox('still seeds a slot rendered once inside a repeated slot')]
    public function testSeedsASlotRenderedOnceInsideARepeatedSlot(): void
    {
        $card = new StoredElement('card', 'test:Card');
        $listing = new StoredElement('listing', 'test:Listing', slots: ['product-card' => [$card]]);

        $seeded = $this->seeder()->seed(new StoredTree([$listing]), ['card']);

        static::assertCount(1, $seeded['tree']->roots[0]->slots['product-card'][0]->slots['badges']);
    }

    public function testFillAppliesTheDefaultBindingOfASeededElement(): void
    {
        $config = static::createStub(AbstractContentDataLoaderConfig::class);
        $bindingRegistry = static::createStub(AbstractContentSystemBindingSpecificationRegistry::class);
        $bindingRegistry->method('all')->willReturn(['core:test:Card' => new BindingSpecification(
            'test:Card',
            'test:Card',
            'Card',
            ['product' => new LoaderBinding('entity', ['entity' => 'product', 'property' => 'productId'])],
            [],
            'core',
        )]);
        $serializers = static::createStub(DataLoaderConfigSerializerProvider::class);
        $serializers->method('decode')->willReturn($config);
        $seeder = new SlotDefaultContentSeeder($this->types, $bindingRegistry, new BindingApplicator($serializers, $this->types), new RepeatedSlotResolver($this->types));

        $seeded = $seeder->seed(new StoredTree([new StoredElement('listing', 'test:Listing')]), ['listing']);

        $card = $seeded['tree']->roots[0]->slots['product-card'][0];
        static::assertSame(['product'], array_keys($card->dataRequirements));
        static::assertSame(['product' => 'core:test:Card'], $card->attributedSpecifications);
    }

    private function seeder(): SlotDefaultContentSeeder
    {
        return new SlotDefaultContentSeeder(
            $this->types,
            static::createStub(AbstractContentSystemBindingSpecificationRegistry::class),
            new BindingApplicator(static::createStub(DataLoaderConfigSerializerProvider::class), $this->types),
            new RepeatedSlotResolver($this->types),
        );
    }
}
