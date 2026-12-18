<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Preset;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\AbstractContentLayoutAssignableDefinition;
use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\ContentSystem\Api\DraftLayoutDecoder;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Diagnostics\DiagnosticsReport;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\ContentSystemLayoutProvisioner;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\AbstractContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Specification\ContentSystemLayoutPresetSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mutation\LayoutMutation;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationPipeline;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationResult;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentSystemLayoutProvisioner::class)]
class ContentSystemLayoutProvisionerTest extends TestCase
{
    /**
     * @var list<list<array{id: string, expectedHeadRevisionId: string|null, layout: StoredTree, fields: array<string, mixed>}>>
     */
    private array $writes = [];

    /**
     * @var list<array{mutation: LayoutMutation, tree: StoredTree}>
     */
    private array $runs = [];

    /**
     * @var StaticEntityRepository<ProductContentLayoutCollection>
     */
    private StaticEntityRepository $assignmentRepository;

    protected function setUp(): void
    {
        $this->assignmentRepository = StaticEntityRepository::of(ProductContentLayoutCollection::class);
    }

    #[TestDox('creates a named layout for the root source from the mutated preset tree')]
    public function testCreatesLayout(): void
    {
        $layoutId = $this->provisioner()->provisionFromPreset('Product page', 'Sw:ProductDetailPage', 'product', Context::createDefaultContext());

        static::assertCount(1, $this->writes);
        $layout = $this->writes[0][0];
        static::assertSame($layoutId, $layout['id']);
        static::assertNull($layout['expectedHeadRevisionId']);
        static::assertSame(['name' => 'Product page', 'version' => '1.0.0', 'rootSource' => 'product'], $layout['fields']);
        static::assertSame(['el-1'], array_map(static fn (StoredElement $element): string => $element->id, $layout['layout']->roots));
        static::assertSame([], $this->assignmentRepository->creates);
    }

    #[TestDox('inserts the preset into an empty tree and an empty list, and writes the list the pipeline answers with the tree')]
    public function testInsertsThePresetIntoAnEmptyListAndWritesTheResultingList(): void
    {
        $this->provisioner()->provisionFromPreset('Product page', 'Sw:ProductDetailPage', 'product', Context::createDefaultContext());

        static::assertCount(1, $this->runs);
        static::assertSame([], $this->runs[0]['tree']->roots);
        static::assertSame([], $this->runs[0]['tree']->rootAssociations);
        static::assertSame('product', $this->runs[0]['tree']->rootSource);
        static::assertSame(['manufacturer.media', 'media.media'], $this->runs[0]['mutation']->requestedRootAssociations());
        static::assertSame(['manufacturer.media', 'media.media', 'seeded.path'], $this->writes[0][0]['layout']->rootAssociations);
    }

    #[TestDox('replaces the live revision of an existing layout, writing the given name, version and its root source')]
    public function testReplacesExistingLayout(): void
    {
        $layoutId = $this->provisioner('live-revision')->provisionFromPreset('Renamed', 'Sw:ProductDetailPage', 'product', Context::createDefaultContext(), 'existing-layout', version: '2.0.0');

        static::assertSame('existing-layout', $layoutId);
        $layout = $this->writes[0][0];
        static::assertSame('existing-layout', $layout['id']);
        static::assertSame('live-revision', $layout['expectedHeadRevisionId']);
        static::assertSame(['name' => 'Renamed', 'version' => '2.0.0', 'rootSource' => 'product'], $layout['fields']);
        static::assertSame(['el-1'], array_map(static fn (StoredElement $element): string => $element->id, $layout['layout']->roots));
    }

    #[TestDox('assigns the layout to the entity for all sales channels through the assignment definition of the root source')]
    public function testAssignsLayoutToEntity(): void
    {
        $layoutId = $this->provisioner()->provisionFromPreset('Product page', 'Sw:ProductDetailPage', 'product', Context::createDefaultContext(), entityId: 'product-1');

        static::assertCount(1, $this->assignmentRepository->creates);
        $assignment = $this->assignmentRepository->creates[0][0];
        static::assertSame('product-1', $assignment['productId']);
        static::assertNull($assignment['salesChannelId']);
        static::assertSame($layoutId, $assignment['contentLayoutId']);
    }

    #[TestDox('rejects an entity id for a root source without an assignment definition before writing')]
    public function testRejectsEntityIdForNonAssignableRootSource(): void
    {
        try {
            $this->provisioner()->provisionFromPreset('Header', 'Sw:Header', 'header', Context::createDefaultContext(), entityId: 'entity-1');
            static::fail('Expected the non-assignable root source to be rejected.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::UNKNOWN_ENTITY_TYPE, $exception->getErrorCode());
        }

        static::assertSame([], $this->writes);
    }

    private function provisioner(?string $liveRevisionId = null): ContentSystemLayoutProvisioner
    {
        $revisions = static::createStub(LayoutRevisionService::class);
        $revisions->method('liveRevisionId')->willReturnCallback(static fn (string $layoutId): string => $liveRevisionId ?? throw ContentSystemException::contentLayoutNotFound($layoutId));
        $revisions->method('write')->willReturnCallback(
            function (array $rows): array {
                /** @var list<array{id: string, expectedHeadRevisionId: string|null, layout: StoredTree, fields: array<string, mixed>}> $rows */
                $this->writes[] = $rows;

                return array_fill_keys(array_column($rows, 'id'), 'written');
            }
        );

        $presets = static::createStub(AbstractContentSystemLayoutPresetRegistry::class);
        $presets->method('get')->willReturn(new ContentSystemLayoutPresetSpecification('Sw:ProductDetailPage', 'Product detail page', null, null, [], ['manufacturer.media', 'media.media']));

        $pipeline = static::createStub(MutationPipeline::class);
        $pipeline->method('run')->willReturnCallback(function (LayoutMutation $mutation, StoredTree $tree): MutationResult {
            $this->runs[] = ['mutation' => $mutation, 'tree' => $tree];

            return MutationResult::fromParts(
                new StoredTree([new StoredElement('el-1', 'Sw:Content:Text')], $tree->rootSource, [...$mutation->requestedRootAssociations(), 'seeded.path']),
                [],
                new DiagnosticsReport([]),
                [],
            );
        });

        $assignment = static::createStub(AbstractContentLayoutAssignableDefinition::class);
        $assignment->method('getContentLayoutEntityType')->willReturn('product');
        $assignment->method('getEntityName')->willReturn('product_content_layout');
        $assignment->method('getContentLayoutEntityIdField')->willReturn('productId');

        $definitions = static::createStub(DefinitionInstanceRegistry::class);
        $definitions->method('getDefinitions')->willReturn(['product_content_layout' => $assignment]);
        $definitions->method('getRepository')->willReturn($this->assignmentRepository);

        return new ContentSystemLayoutProvisioner(
            $presets,
            static::createStub(DraftLayoutDecoder::class),
            $pipeline,
            static::createStub(AbstractContentSystemElementTypeRegistry::class),
            static::createStub(AbstractContentSystemBindingSpecificationRegistry::class),
            new BindingApplicator(static::createStub(DataLoaderConfigSerializerProvider::class), static::createStub(AbstractContentSystemElementTypeRegistry::class)),
            static::createStub(RootSourceRegistry::class),
            $revisions,
            $definitions,
        );
    }
}
