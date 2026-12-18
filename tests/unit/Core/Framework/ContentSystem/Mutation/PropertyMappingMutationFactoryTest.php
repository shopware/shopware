<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Mutation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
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
use Shopware\Core\Framework\ContentSystem\Mutation\PropertyMappingMutationFactory;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\ContentSystem\ContentSystemElementTypeSpecificationBuilder;
use Shopware\Core\Test\Stub\ContentSystem\StoredElementBuilder;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeRegistry;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(PropertyMappingMutationFactory::class)]
class PropertyMappingMutationFactoryTest extends TestCase
{
    public function testBuildsAMapMutationFromTheSuppliedSourceAndTarget(): void
    {
        $factory = $this->factory();
        $tree = new StoredTree([
            new StoredElement(
                'element-1',
                'Sw:Text',
                properties: ['text' => StoredValue::ofString('fallback')],
            ),
        ], 'product');

        $mapped = $factory->map(
            'element-1',
            'text',
            MappingSourceReference::fromRootPath('product.name'),
        );

        $tree = $mapped->apply($tree);
        static::assertSame('product.name', $tree->roots[0]->contextDefinitions->getAllConsumers()['text']->source?->displayName());
    }

    public function testBuildsAnItemScopedMapMutation(): void
    {
        $tree = new StoredTree([
            new StoredElement('listing', 'Sw:Listing', slots: ['card' => [new StoredElement('element-1', 'Sw:Text')]]),
        ], 'product');

        $tree = $this->factory()
            ->map('element-1', 'text', MappingSourceReference::fromRootPath('product.name'), ConsumerScope::Item)
            ->apply($tree);

        $consumer = $tree->find('element-1')?->contextDefinitions->getAllConsumers()['text'] ?? null;
        static::assertSame(ConsumerScope::Item, $consumer?->scope);
        static::assertSame('product.name', $consumer->source?->displayName());
    }

    public function testBuildsAnUnmapMutationFromTheSuppliedTarget(): void
    {
        $element = StoredElementBuilder::create('Sw:Text', 'element-1')
            ->withProperty('text', 'fallback')
            ->withConsumer('text', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::root('product', 'name'))->build();
        $tree = new StoredTree([$element], 'product');

        $result = $this->factory()->unmap('element-1', 'text')->apply($tree);

        static::assertArrayNotHasKey('text', $result->roots[0]->contextDefinitions->getAllConsumers());
        static::assertSame('fallback', $result->roots[0]->property('text')?->asString());
    }

    private function factory(): PropertyMappingMutationFactory
    {
        $typeRegistry = TestElementTypeRegistry::of([
            'Sw:Text' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Text')
                ->primitive('text', 'string', mappable: true)
                ->build(),
            'Sw:Listing' => new ContentSystemElementTypeSpecification(
                'Sw:Listing',
                'Listing',
                '',
                null,
                null,
                new CopilotSpecification('', []),
                [],
                [new SlotSpecification('card', null, [], '', repeat: new SlotRepeatSpecification('products', 'product'))],
            ),
        ]);

        $candidateRegistry = static::createStub(AbstractContentSystemMappingCandidateRegistry::class);
        $candidateRegistry->method('forRootSource')->willReturn([
            'product.name' => new MappingCandidate(
                'product.name',
                'product name',
                'The product name',
                'basic',
                'string',
                ContextType::Single,
            ),
        ]);

        return new PropertyMappingMutationFactory($typeRegistry, new StoredMappingInspector(
            $typeRegistry,
            $candidateRegistry,
            new MappingTypeCompatibility(),
            new MappingConsumers(),
            new InlineMappingTokenParser(),
            new RepeatedSlotResolver($typeRegistry)
        ));
    }
}
