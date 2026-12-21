<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Mapping;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ContextConsumer;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ContextDefinitions;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingMetadata;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingToken;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingConsumers;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\Log\Package;

/**
 * The write gate and the diagnostics layer both ask whether a root-scoped consumer is an author's mapping or
 * the wiring `Mutation/ContextConsumerMirror` mirrored, and a disagreement between them is silently wrong in
 * both directions: a mapping the gate skips goes unvalidated, and wiring diagnostics reads as a mapping stops
 * demanding the loader input it genuinely needs. These pin the shared answer.
 *
 * @internal
 */
#[Package('framework')]
#[CoversClass(MappingConsumers::class)]
class MappingConsumersTest extends TestCase
{
    #[TestDox('reads a consumer carrying a source path as a mapping')]
    public function testAConsumerWithASourcePathIsAMapping(): void
    {
        static::assertTrue((new MappingConsumers())->isMapping($this->mapping('category.name')));
    }

    #[TestDox('does not read the undotted consumer the mutation layer mirrors for resolved wiring as a mapping')]
    public function testAnUndottedConsumerIsMirroredWiringRatherThanAMapping(): void
    {
        static::assertFalse((new MappingConsumers())->isMapping($this->rootConsumer('listing')));
    }

    #[TestDox('does not read a consumer with no property alias as a mapping')]
    public function testAConsumerWithoutAPropertyAliasIsNotAMapping(): void
    {
        $consumer = new ContextConsumer(type: ContextType::Single, required: false, scope: ConsumerScope::Root);

        static::assertFalse((new MappingConsumers())->isMapping($consumer));
    }

    #[TestDox('does not read a parent-scoped consumer as a mapping')]
    public function testAParentScopedConsumerIsNotAMapping(): void
    {
        $consumer = new ContextConsumer(
            type: ContextType::Single,
            required: false,
            propertyAlias: 'text',
            scope: ConsumerScope::Parent,
        );

        static::assertFalse((new MappingConsumers())->isMapping($consumer));
    }

    #[TestDox('tells an item-scoped mapping from a root-scoped mapping and from item scope without a source')]
    public function testRecognisesAnItemScopedMapping(): void
    {
        $consumers = new MappingConsumers();

        static::assertTrue($consumers->isItemMapping(new ContextConsumer(ContextType::Single, false, scope: ConsumerScope::Item, source: MappingSourceReference::root('product'))));
        static::assertFalse($consumers->isItemMapping($this->mapping('category.name')));
        static::assertFalse($consumers->isItemMapping(new ContextConsumer(ContextType::Single, false, scope: ConsumerScope::Item)));
    }

    #[TestDox('finds an item-scoped mapping on an element or at any depth below it')]
    public function testFindsAnItemMappingInASubtree(): void
    {
        $consumers = new MappingConsumers();
        $itemMapped = new StoredElement('price', 'Sw:Price', contextDefinitions: new ContextDefinitions([], [
            'product' => new ContextConsumer(ContextType::Single, false, scope: ConsumerScope::Item, source: MappingSourceReference::root('product')),
        ]));
        $rootMapped = new StoredElement('text', 'Sw:Text', contextDefinitions: new ContextDefinitions([], ['text' => $this->mapping('category.name')]));
        $container = new StoredElement('container', 'Sw:Container', slots: ['content' => [$rootMapped, $itemMapped]]);

        static::assertTrue($consumers->containItemMapping([$itemMapped], new InlineMappingMetadata()));
        static::assertTrue($consumers->containItemMapping([$rootMapped, $container], new InlineMappingMetadata()));
        static::assertFalse($consumers->containItemMapping([$rootMapped, new StoredElement('empty', 'Sw:Container', slots: ['content' => [$rootMapped]])], new InlineMappingMetadata()));
        static::assertFalse($consumers->containItemMapping([], new InlineMappingMetadata()));
    }

    #[TestDox('counts an authored item token in a subtree as reading the current item')]
    public function testFindsAnItemTokenInASubtree(): void
    {
        $consumers = new MappingConsumers();
        $text = new StoredElement('text', 'Sw:Text');
        $container = new StoredElement('container', 'Sw:Container', slots: ['content' => [$text]]);
        $itemToken = new InlineMappingToken('product.name', '{{map:item@product.name}}', 0, scope: ConsumerScope::Item);

        static::assertTrue($consumers->containItemMapping([$container], new InlineMappingMetadata(['text' => ['text' => [$itemToken]]])));
        static::assertFalse($consumers->containItemMapping([$container], new InlineMappingMetadata(['other' => ['text' => [$itemToken]]])));
    }

    #[TestDox('collects only the properties a mapping fills, against their paths, ignoring mirrored wiring onto another property')]
    public function testCollectsTheMappedPathsAlone(): void
    {
        $element = new StoredElement(
            'el-1',
            'Sw:Media:Image',
            [],
            [],
            [],
            new ContextDefinitions([], [
                'media' => $this->mapping('category.media'),
                'productListing' => $this->rootConsumer('listing'),
            ]),
        );

        static::assertSame(['media' => 'category.media'], (new MappingConsumers())->mappedPaths($element));
    }

    private function rootConsumer(string $propertyAlias): ContextConsumer
    {
        return new ContextConsumer(
            type: ContextType::Single,
            required: false,
            propertyAlias: $propertyAlias,
            scope: ConsumerScope::Root,
        );
    }

    private function mapping(string $sourcePath): ContextConsumer
    {
        return new ContextConsumer(
            type: ContextType::Single,
            required: false,
            scope: ConsumerScope::Root,
            source: MappingSourceReference::fromRootPath($sourcePath),
        );
    }
}
