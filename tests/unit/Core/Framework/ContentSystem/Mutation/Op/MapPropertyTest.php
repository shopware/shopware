<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Mutation\Op;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ContextConsumer;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\CopilotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingTokenParser;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingCandidate;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingConsumers;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingTypeCompatibility;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\MapProperty;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\ContentSystem\ContentSystemElementTypeSpecificationBuilder;
use Shopware\Core\Test\Stub\ContentSystem\StoredElementBuilder;
use Shopware\Core\Test\Stub\ContentSystem\StubLoaderConfig;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeRegistry;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MapProperty::class)]
class MapPropertyTest extends TestCase
{
    #[DataProvider('unboundSources')]
    public function testRejectsMappingAnUnboundTree(?string $rootSource): void
    {
        $tree = new StoredTree([new StoredElement('element-1', 'Sw:Text')], $rootSource);

        $this->expectExceptionObject(ContentSystemException::mappingRootSourceMissing('element-1', 'text'));

        $this->map('text', 'product.name')->apply($tree);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function unboundSources(): iterable
    {
        yield 'absent source' => [null];
        yield 'empty source' => [''];
    }

    public function testOneSourcePathCanFeedSeveralProperties(): void
    {
        $tree = new StoredTree([
            StoredElementBuilder::create('Sw:Text', 'element-1')
                ->withProperty('text', 'Text fallback')
                ->withProperty('headline', 'Headline fallback')
                ->build(),
        ], 'product');

        $tree = $this->map('text', 'product.name')->apply($tree);
        $tree = $this->map('headline', 'product.name')->apply($tree);

        $consumers = $tree->roots[0]->contextDefinitions->getAllConsumers();
        static::assertSame('product.name', $consumers['text']->source?->displayName());
        static::assertSame('product.name', $consumers['headline']->source?->displayName());
    }

    public function testMappingTheSamePropertyAgainReplacesOnlyThatMapping(): void
    {
        $element = StoredElementBuilder::create('Sw:Text', 'element-1')
            ->withConsumer('selectedHeadline', ContextType::Single, propertyAlias: 'headline')
            ->build();
        $tree = new StoredTree([$element], 'product');
        $tree = $this->map('text', 'product.name')->apply($tree);
        $tree = $this->map('text', 'product.metaTitle')->apply($tree);

        $consumers = $tree->roots[0]->contextDefinitions->getAllConsumers();

        static::assertCount(2, $consumers);
        static::assertSame('product.metaTitle', $consumers['text']->source?->displayName());
        static::assertSame($element->contextDefinitions->getAllConsumers()['selectedHeadline'], $consumers['selectedHeadline']);
    }

    #[DataProvider('conflictingConsumers')]
    public function testRejectsMappingOverAnOrdinaryConsumer(string $contextKey, ?string $propertyAlias): void
    {
        $element = StoredElementBuilder::create('Sw:Text', 'element-1')
            ->withConsumer($contextKey, ContextType::Single, propertyAlias: $propertyAlias)
            ->build();
        $tree = new StoredTree([$element], 'product');

        $this->expectExceptionObject(ContentSystemException::propertyAliasCollision('text', $contextKey, 'text'));

        $this->map('text', 'product.name')->apply($tree);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function conflictingConsumers(): iterable
    {
        yield 'same destination' => ['text', null];
        yield 'alias writes the destination' => ['selectedText', 'text'];
        yield 'dotted consumer holds the same base' => ['text.description', null];
        yield 'same consumer key with a different destination' => ['text', 'headline'];
    }

    public function testDottedConsumerAliasedToAnotherDestinationDoesNotBlockMapping(): void
    {
        $element = StoredElementBuilder::create('Sw:Text', 'element-1')
            ->withConsumer('text.description', ContextType::Single, propertyAlias: 'headline')
            ->build();

        $mapped = $this->map('text', 'product.name')->apply(new StoredTree([$element], 'product'))->roots[0];

        $consumers = $mapped->contextDefinitions->getAllConsumers();
        static::assertCount(2, $consumers);
        static::assertSame($element->contextDefinitions->getAllConsumers()['text.description'], $consumers['text.description']);
        static::assertSame('product.name', $consumers['text']->source?->displayName());
    }

    public function testMappingPreservesExistingDataRequirements(): void
    {
        $element = StoredElementBuilder::create('Sw:Text', 'element-1')
            ->withDataRequirement('selectedProduct', 'entity', new StubLoaderConfig())
            ->build();

        $mapped = $this->map('text', 'product.name')->apply(new StoredTree([$element], 'product'))->roots[0];

        static::assertSame($element->dataRequirements, $mapped->dataRequirements);
        static::assertSame('product.name', $mapped->contextDefinitions->getAllConsumers()['text']->source?->displayName());
    }

    public function testRejectsAnIncompatibleCandidateBeforeWriting(): void
    {
        $tree = new StoredTree([new StoredElement('element-1', 'Sw:Text')], 'product');

        $this->expectExceptionObject(ContentSystemException::mappingTypeMismatch('text', 'string', MediaEntity::class));

        $this->map('text', 'product.cover')->apply($tree);
    }

    public function testReportsTheMappedElementAsAffected(): void
    {
        $operation = $this->map('text', 'product.name');
        static::assertSame([], $operation->affected());

        $operation->apply(new StoredTree([new StoredElement('element-1', 'Sw:Text')], 'product'));

        static::assertSame(['element-1'], $operation->affected());
    }

    public function testRejectsAMissingTarget(): void
    {
        $this->expectExceptionObject(ContentSystemException::mutationTargetNotFound('element-1'));

        $this->map('text', 'product.name')->apply(new StoredTree([], 'product'));
    }

    public function testRejectsAnUnregisteredElementType(): void
    {
        $this->expectExceptionObject(ContentSystemException::mutationUnknownType('Sw:Unknown'));

        $this->map('text', 'product.name')->apply(new StoredTree([new StoredElement('element-1', 'Sw:Unknown')], 'product'));
    }

    #[TestDox('maps against the item source of the enclosing repeated slot, not the layout\'s root source')]
    public function testMapsAnElementInARepeatedSlotAgainstItsItemSource(): void
    {
        $tree = new StoredTree([$this->listing('card', [new StoredElement('element-1', 'Sw:Text')])], 'category');

        $consumer = $this->consumerOf($this->map('text', 'product.name', ConsumerScope::Item)->apply($tree));

        static::assertSame(ConsumerScope::Item, $consumer->scope);
        static::assertSame(ContextType::Single, $consumer->type);
        static::assertFalse($consumer->required);
        static::assertSame('product.name', $consumer->source?->displayName());
    }

    #[DataProvider('unboundSources')]
    public function testMapsAnItemSourceWithoutALayoutRootSource(?string $rootSource): void
    {
        $tree = new StoredTree([$this->listing('card', [new StoredElement('element-1', 'Sw:Text')])], $rootSource);

        $consumer = $this->consumerOf($this->map('text', 'product.name', ConsumerScope::Item)->apply($tree));

        static::assertSame(ConsumerScope::Item, $consumer->scope);
    }

    public function testRejectsAnItemMappingOutsideARepeatedSlot(): void
    {
        $tree = new StoredTree([$this->listing('header', [new StoredElement('element-1', 'Sw:Text')])], 'product');

        $this->expectExceptionObject(ContentSystemException::itemMappingOutsideRepeatedSlot('text', 'product.name'));

        $this->map('text', 'product.name', ConsumerScope::Item)->apply($tree);
    }

    #[TestDox('rejects an item mapping onto a path the item catalogue does not offer, even when the root catalogue does')]
    public function testRejectsAnItemMappingTheItemSourceDoesNotOffer(): void
    {
        $tree = new StoredTree([$this->categoryListing([new StoredElement('element-1', 'Sw:Text')])], 'product');

        $this->expectExceptionObject(ContentSystemException::unknownItemMappingPath('product.name', 'category'));

        $this->map('text', 'product.name', ConsumerScope::Item)->apply($tree);
    }

    #[TestDox('refuses the parent scope, which no mapping can carry, before reading the tree')]
    public function testRejectsTheParentScope(): void
    {
        $tree = new StoredTree([$this->listing('card', [new StoredElement('element-1', 'Sw:Text')])], 'product');

        $this->expectExceptionObject(ContentSystemException::invalidFieldValueType('scope', 'root|item', 'parent'));

        $this->map('text', 'product.name', ConsumerScope::Parent)->apply($tree);
    }

    /**
     * @return iterable<string, array{ConsumerScope::Root|ConsumerScope::Item, ConsumerScope::Root|ConsumerScope::Item}>
     */
    public static function scopeChanges(): iterable
    {
        yield 'a root mapping becomes an item mapping' => [ConsumerScope::Root, ConsumerScope::Item];
        yield 'an item mapping becomes a root mapping' => [ConsumerScope::Item, ConsumerScope::Root];
    }

    /**
     * @param ConsumerScope::Root|ConsumerScope::Item $before
     * @param ConsumerScope::Root|ConsumerScope::Item $after
     */
    #[DataProvider('scopeChanges')]
    public function testRemappingReplacesTheMappingWhateverItsScope(ConsumerScope $before, ConsumerScope $after): void
    {
        $tree = new StoredTree([$this->listing('card', [new StoredElement('element-1', 'Sw:Text')])], 'product');
        $tree = $this->map('text', 'product.name', $before)->apply($tree);

        $consumers = $this->listingChild($this->map('text', 'product.metaTitle', $after)->apply($tree))
            ->contextDefinitions->getAllConsumers();

        static::assertCount(1, $consumers);
        static::assertSame($after, $consumers['text']->scope);
        static::assertSame('product.metaTitle', $consumers['text']->source?->displayName());
    }

    private function map(string $propertyKey, string $sourcePath, ConsumerScope $scope = ConsumerScope::Root): MapProperty
    {
        return $this->mapSource($propertyKey, MappingSourceReference::fromRootPath($sourcePath), $scope);
    }

    private function mapSource(string $propertyKey, MappingSourceReference $source, ConsumerScope $scope = ConsumerScope::Root): MapProperty
    {
        $typeRegistry = TestElementTypeRegistry::of([
            'Sw:Text' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Text')
                ->primitive('text', 'string', mappable: true)
                ->primitive('headline', 'string', mappable: true)
                ->build(),
            'Sw:Listing' => $this->listingType('Sw:Listing', 'product'),
            'Sw:CategoryListing' => $this->listingType('Sw:CategoryListing', 'category'),
        ]);

        $candidateRegistry = static::createStub(AbstractContentSystemMappingCandidateRegistry::class);
        $candidateRegistry->method('forRootSource')->willReturnCallback(fn (string $rootSource): array => $rootSource === 'product' ? [
            'product.name' => $this->candidate('product.name'),
            'product.metaTitle' => $this->candidate('product.metaTitle'),
            'product.cover' => new MappingCandidate('product.cover', 'label', 'description', 'media', MediaEntity::class),
        ] : []);

        return new MapProperty(
            $typeRegistry,
            new StoredMappingInspector(
                $typeRegistry,
                $candidateRegistry,
                new MappingTypeCompatibility(),
                new MappingConsumers(),
                new InlineMappingTokenParser(),
                new RepeatedSlotResolver($typeRegistry)
            ),
            'element-1',
            $propertyKey,
            $source,
            $scope,
        );
    }

    private function listingType(string $name, string $itemSource): ContentSystemElementTypeSpecification
    {
        return new ContentSystemElementTypeSpecification(
            $name,
            'Listing',
            '',
            null,
            null,
            new CopilotSpecification('', []),
            [],
            [
                new SlotSpecification('header', null, [], ''),
                new SlotSpecification('card', null, [], '', repeat: new SlotRepeatSpecification('entries', $itemSource)),
            ],
        );
    }

    /**
     * @param list<StoredElement> $children
     */
    private function listing(string $slot, array $children): StoredElement
    {
        return new StoredElement(id: 'listing', component: 'Sw:Listing', slots: [$slot => $children]);
    }

    /**
     * @param list<StoredElement> $children
     */
    private function categoryListing(array $children): StoredElement
    {
        return new StoredElement(id: 'listing', component: 'Sw:CategoryListing', slots: ['card' => $children]);
    }

    private function listingChild(StoredTree $tree): StoredElement
    {
        $child = $tree->find('element-1');
        static::assertNotNull($child);

        return $child;
    }

    private function consumerOf(StoredTree $tree): ContextConsumer
    {
        $consumer = $this->listingChild($tree)->contextDefinitions->getAllConsumers()['text'] ?? null;
        static::assertNotNull($consumer);

        return $consumer;
    }

    private function candidate(string $path): MappingCandidate
    {
        return new MappingCandidate($path, 'label', 'description', 'basic', 'string');
    }
}
