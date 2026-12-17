<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Mutation\Op;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\AttachElements;
use Shopware\Core\Framework\Log\Package;
use Shopware\Tests\Unit\Core\Framework\ContentSystem\Fixture\ScopedDefaultBindingFixture;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AttachElements::class)]
class AttachElementsTest extends TestCase
{
    #[TestDox('attaches every supplied element in order, aggregating affected and created across them')]
    public function testAttachesEveryElementInOrder(): void
    {
        $tree = new StoredTree([new StoredElement('existing', 'Sw:Block')], null, []);
        $elements = [
            new StoredElement('first', 'Sw:Card', [], [], [
                'content' => [new StoredElement('child', 'Sw:Card')],
            ]),
            new StoredElement('second', 'Sw:Block'),
        ];

        $op = $this->op($elements);
        $result = $op->apply($tree);

        static::assertSame(
            ['Sw:Block', 'Sw:Card', 'Sw:Block'],
            array_map(static fn (StoredElement $root): string => $root->component, $result->roots),
        );
        static::assertSame('existing', $result->roots[0]->id);

        $first = $result->roots[1];
        $second = $result->roots[2];
        $expected = [$first->id, $first->slots['content'][0]->id, $second->id];
        static::assertSame($expected, $op->affected());
        static::assertSame($expected, $op->created());
        static::assertSame([], $op->freshlyScaffolded());
    }

    #[TestDox('reports every root and nested preset node for default initialization')]
    public function testNewScaffoldsReportEveryNestedId(): void
    {
        $elements = [
            new StoredElement('first', 'Sw:Block', [], [], [
                'content' => [new StoredElement('child', 'Sw:Card')],
            ]),
            new StoredElement('second', 'Sw:Card'),
        ];
        $op = $this->op($elements, isNewScaffold: true);

        $result = $op->apply(new StoredTree([], null, []));

        static::assertSame([
            $result->roots[0]->id,
            $result->roots[0]->slots['content'][0]->id,
            $result->roots[1]->id,
        ], $op->freshlyScaffolded());
    }

    #[TestDox('reports only the last application when applied again, as a retried transaction does')]
    public function testReapplyingReportsOnlyTheLastApplication(): void
    {
        $op = $this->op([new StoredElement('first', 'Sw:Block')], isNewScaffold: true);
        $op->apply(new StoredTree([], null, []));

        $result = $op->apply(new StoredTree([], null, []));

        $expected = [$result->roots[0]->id];
        static::assertSame($expected, $op->affected());
        static::assertSame($expected, $op->created());
        static::assertSame($expected, $op->freshlyScaffolded());
    }

    #[TestDox('inserts every element at an explicit index, preserving their order')]
    public function testInsertsEveryElementAtIndexPreservingOrder(): void
    {
        $tree = new StoredTree([new StoredElement('parent', 'Sw:Block', [], [], [
            'content' => [new StoredElement('first', 'Sw:Card')],
        ])], null, []);
        $elements = [new StoredElement('a', 'Sw:Block'), new StoredElement('b', 'Sw:Card')];

        $result = $this->op($elements, 'parent', 'content', 0)->apply($tree);

        $children = $result->roots[0]->slots['content'];
        static::assertSame(
            ['Sw:Block', 'Sw:Card', 'Sw:Card'],
            array_map(static fn (StoredElement $child): string => $child->component, $children),
        );
        static::assertSame('first', $children[2]->id);
    }

    #[TestDox('inserts every element from a non-zero index on, between the existing children')]
    public function testInsertsEveryElementFromANonZeroIndex(): void
    {
        $tree = new StoredTree([new StoredElement('parent', 'Sw:Block', [], [], [
            'content' => [new StoredElement('first', 'Sw:Card'), new StoredElement('last', 'Sw:Card')],
        ])], null, []);
        $elements = [new StoredElement('a', 'Sw:Block'), new StoredElement('b', 'Sw:Block')];

        $op = $this->op($elements, 'parent', 'content', 1);
        $result = $op->apply($tree);

        static::assertSame(
            ['first', ...$op->created(), 'last'],
            array_map(static fn (StoredElement $child): string => $child->id, $result->roots[0]->slots['content']),
        );
    }

    #[TestDox('leaves the tree untouched for an empty element list')]
    public function testEmptyListInsertsNothing(): void
    {
        $tree = new StoredTree([new StoredElement('existing', 'Sw:Block')], null, []);
        $op = $this->op([]);

        $result = $op->apply($tree);

        static::assertSame($tree, $result);
        static::assertSame([], $op->affected());
    }

    #[TestDox('requests the root associations of the preset it inserts and removes none')]
    public function testRequestsThePresetRootAssociations(): void
    {
        $op = new AttachElements(
            $this->registry(),
            [new StoredElement('first', 'Sw:Block')],
            ['manufacturer', 'manufacturer.media'],
            static::createStub(AbstractContentSystemBindingSpecificationRegistry::class),
            new BindingApplicator(static::createStub(DataLoaderConfigSerializerProvider::class), $this->registry()),
        );

        static::assertSame(['manufacturer', 'manufacturer.media'], $op->requestedRootAssociations());
        static::assertSame([], $op->removedRootAssociations());
    }

    /**
     * @return iterable<string, array{bool, ?string}>
     */
    public static function rejectionElementIdProvider(): iterable
    {
        yield 'attach-element names the supplied element' => [false, 'category'];
        yield 'a preset insertion names the payload id of the element' => [true, 'category'];
        yield 'attach-element names the supplied element when the tree has no root source' => [false, null];
    }

    #[DataProvider('rejectionElementIdProvider')]
    #[TestDox('names the offending element when the type default of a later element rejects the root source: $_dataName')]
    public function testRejectionNamesTheOffendingElement(bool $isNewScaffold, ?string $rootSource): void
    {
        $bindingRegistry = static::createStub(AbstractContentSystemBindingSpecificationRegistry::class);
        $bindingRegistry->method('all')->willReturn(['core:Sw:Card' => ScopedDefaultBindingFixture::mediaScopedToProduct('Sw:Card', 'Card')]);

        $op = new AttachElements(
            $this->registry(),
            [new StoredElement('first', 'Sw:Block'), new StoredElement('second', 'Sw:Card')],
            [],
            $bindingRegistry,
            new BindingApplicator(static::createStub(DataLoaderConfigSerializerProvider::class), $this->registry()),
            isNewScaffold: $isNewScaffold,
        );

        $this->expectExceptionObject(ContentSystemException::bindingRootSourceNotScoped('core:Sw:Card', 'media', 'second', $rootSource));
        $op->apply(new StoredTree([], $rootSource, []));
    }

    /**
     * @param list<StoredElement> $elements
     */
    private function op(array $elements, ?string $parentElementId = null, ?string $slot = null, ?int $index = null, bool $isNewScaffold = false): AttachElements
    {
        return new AttachElements(
            $this->registry(),
            $elements,
            [],
            static::createStub(AbstractContentSystemBindingSpecificationRegistry::class),
            new BindingApplicator(static::createStub(DataLoaderConfigSerializerProvider::class), $this->registry()),
            $parentElementId,
            $slot,
            $index,
            isNewScaffold: $isNewScaffold,
        );
    }

    private function registry(): AbstractContentSystemElementTypeRegistry
    {
        $registered = ['Sw:Card', 'Sw:Block'];

        $registry = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $registry->method('has')->willReturnCallback(static fn (string $name): bool => \in_array($name, $registered, true));

        return $registry;
    }
}
