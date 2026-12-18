<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Validation;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Sync\SyncOperation;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Diagnostics\ViolationCode;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutDefinition;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationList;
use Shopware\Core\Framework\ContentSystem\Layout\Scaffolding\VirtualRootWrapper;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Validation\LayoutGate;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Assert\WriteViolations;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('framework')]
class ContentLayoutWriteValidatorTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const UNREGISTERED_COMPONENT = 'Sw:Test:DefinitelyUnregistered';

    private IdsCollection $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = new IdsCollection();
    }

    #[TestDox('persists a layout that is resolvable for its declared root source')]
    public function testAcceptsResolvableLayout(): void
    {
        $context = Context::createDefaultContext();
        $id = $this->ids->get('layout');

        $this->repository()->create([$this->layout('category', TestElementTypeLoader::RESOLVABLE, $id)], $context);

        static::assertSame($id, $this->repository()->searchIds(new Criteria([$id]), $context)->firstId());
    }

    #[TestDox('accepts a none-rooted layout that needs no root context')]
    public function testAcceptsNoneRootedResolvableLayout(): void
    {
        $context = Context::createDefaultContext();
        $id = $this->ids->get('layout');

        $this->repository()->create([$this->layout('none', TestElementTypeLoader::RESOLVABLE, $id)], $context);

        static::assertSame($id, $this->repository()->searchIds(new Criteria([$id]), $context)->firstId());
    }

    #[TestDox('accepts an edit that keeps the layout resolvable for its committed root source')]
    public function testAcceptsResolvableEdit(): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');
        $this->repository()->create([$this->layout('category', TestElementTypeLoader::RESOLVABLE, $layoutId)], $context);

        $this->repository()->update([['id' => $layoutId, 'name' => 'renamed-layout', 'layout' => $this->tree(TestElementTypeLoader::RESOLVABLE)]], $context);

        $layout = $this->repository()->search(new Criteria([$layoutId]), $context)->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);
        static::assertSame('renamed-layout', $layout->getName());
    }

    /**
     * The stored map is read back rather than only the row id, so a write that admitted the layout and then
     * dropped the property would fail here instead of reading as an accepted write.
     */
    #[TestDox('persists a layout whose required translatable property carries the anchor entry')]
    public function testAcceptsARequiredTranslatablePropertyCarryingTheAnchorEntry(): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');

        $payload = $this->layout('category', TestElementTypeLoader::TRANSLATABLE_REQUIRED, $layoutId);
        $payload['layout'] = $this->translatableTree([Defaults::LANGUAGE_SYSTEM => 'Label copy']);

        $this->repository()->create([$payload], $context);

        $persisted = $this->repository()->search(new Criteria([$layoutId]), $context)->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $persisted);

        $stored = $persisted->getLayout()[0] ?? null;
        static::assertInstanceOf(StoredElement::class, $stored);

        $label = $stored->property('label');
        static::assertNotNull($label);

        $raw = $label->jsonSerialize();
        static::assertIsArray($raw);
        // The anchor key alone, not the whole map: MySQL reorders stored JSON object keys, MariaDB does not.
        static::assertSame('Label copy', $raw[Defaults::LANGUAGE_SYSTEM] ?? null);
    }

    #[TestDox('bypasses every check when the write context carries the skip flag')]
    public function testSkipFlagBypassesGate(): void
    {
        $context = Context::createDefaultContext();
        $context->addState(LayoutGate::SKIP_VALIDATION_STATE);
        $id = $this->ids->get('layout');

        $this->repository()->create([$this->layout('category', 'Sw:Test:DefinitelyUnregistered', $id)], $context);

        static::assertSame($id, $this->repository()->searchIds(new Criteria([$id]), $context)->firstId());
    }

    #[TestDox('rejects a layout that is not resolvable for its declared root source on creation')]
    public function testRejectsUnresolvableLayoutOnCreation(): void
    {
        $context = Context::createDefaultContext();

        try {
            $this->repository()->create([$this->layout('category', TestElementTypeLoader::UNRESOLVABLE)], $context);
            static::fail('Expected the resolvability gate to reject the unresolvable layout on creation.');
        } catch (WriteException $exception) {
            static::assertStringContainsString('Required property "target" is not deterministically resolvable', $exception->getMessage());
        }
    }

    #[TestDox('rejects a none-rooted layout that is not resolvable')]
    public function testRejectsNoneRootedUnresolvableLayout(): void
    {
        // `none` is the special-cased root source that exposes no root context. This guards that the write gate still
        // runs resolvability for it (rather than letting an empty root context pass) — a branch the category-rooted
        // reject test does not exercise, since that one resolves a non-empty entity context.
        $context = Context::createDefaultContext();

        try {
            $this->repository()->create([$this->layout('none', TestElementTypeLoader::UNRESOLVABLE)], $context);
            static::fail('Expected the resolvability gate to reject the unresolvable none-rooted layout.');
        } catch (WriteException $exception) {
            static::assertStringContainsString('Required property "target" is not deterministically resolvable', $exception->getMessage());
        }
    }

    #[TestDox('rejects an unregistered root source on creation with a membership violation')]
    public function testRejectsUnknownRootSource(): void
    {
        $context = Context::createDefaultContext();

        WriteViolations::assertRejected(
            [ContentSystemException::UNKNOWN_ROOT_SOURCE],
            fn (): EntityWrittenContainerEvent => $this->repository()->create([$this->layout('definitely-not-a-root-source', TestElementTypeLoader::RESOLVABLE)], $context),
        );
    }

    #[TestDox('rejects a layout with an unregistered component on write')]
    public function testRejectsUnregisteredComponent(): void
    {
        $context = Context::createDefaultContext();

        try {
            $this->repository()->create([$this->layout('category', 'Sw:Test:DefinitelyUnregistered')], $context);
            static::fail('Expected the well-formedness gate to reject the unregistered component.');
        } catch (WriteException $exception) {
            static::assertStringContainsString('Sw:Test:DefinitelyUnregistered', $exception->getMessage());
            static::assertStringContainsString('is not a registered element type', $exception->getMessage());
        }
    }

    #[TestDox('rejects a layout whose element carries the reserved virtual-root id and stores no row')]
    public function testRejectsReservedElementIdOnWrite(): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');

        $payload = $this->layout('category', TestElementTypeLoader::RESOLVABLE, $layoutId);
        $payload['layout'] = [
            ['id' => VirtualRootWrapper::VIRTUAL_ROOT_ID, 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []],
        ];

        WriteViolations::assertRejected(
            [ContentSystemException::INVALID_ELEMENT_ID],
            fn (): EntityWrittenContainerEvent => $this->repository()->create([$payload], $context),
        );

        static::assertNull($this->repository()->searchIds(new Criteria([$layoutId]), $context)->firstId());
    }

    /**
     * The element-local wiring rules, rejected on the write rather than at the first render: the codec throws
     * inside the layout field's normalize, which remaps it onto the write as a constraint violation carrying
     * the codec's own error code, so the caller sees a 400 and no row is stored.
     *
     * @param array<string, mixed> $wiring
     */
    #[DataProvider('elementLocalWiringDefectProvider')]
    #[TestDox('rejects a layout carrying $_dataName and stores no row')]
    public function testRejectsAnElementLocalWiringDefectOnWrite(array $wiring, string $expectedErrorCode): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');

        $payload = $this->layout('category', TestElementTypeLoader::RESOLVABLE, $layoutId);
        $payload['layout'] = [
            [
                'id' => $this->ids->get('element'),
                'component' => TestElementTypeLoader::RESOLVABLE,
                'properties' => [],
                ...$wiring,
            ],
        ];

        WriteViolations::assertRejected(
            [$expectedErrorCode],
            fn (): EntityWrittenContainerEvent => $this->repository()->create([$payload], $context),
        );

        static::assertNull($this->repository()->searchIds(new Criteria([$layoutId]), $context)->firstId());
    }

    #[TestDox('rejects an edit that makes the layout unresolvable for its committed root source')]
    public function testRejectsEditBreakingResolvability(): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');
        $this->repository()->create([$this->layout('category', TestElementTypeLoader::RESOLVABLE, $layoutId)], $context);

        try {
            $this->repository()->update([['id' => $layoutId, 'layout' => $this->tree(TestElementTypeLoader::UNRESOLVABLE)]], $context);
            static::fail('Expected the gate to re-validate the edit against the committed root source.');
        } catch (WriteException $exception) {
            static::assertStringContainsString('Required property "target" is not deterministically resolvable', $exception->getMessage());
        }
    }

    #[TestDox('rejects a layout edited in the batch that creates it when the edit is unresolvable for the inserted root source')]
    public function testRejectsEditBreakingResolvabilityInTheCreatingBatch(): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');

        try {
            $this->repository()->upsert([
                $this->layout('category', TestElementTypeLoader::RESOLVABLE, $layoutId),
                ['id' => $layoutId, 'layout' => $this->tree(TestElementTypeLoader::UNRESOLVABLE)],
            ], $context);
            static::fail('Expected the gate to validate the in-batch edit against the inserted root source.');
        } catch (WriteException $exception) {
            static::assertStringContainsString('Required property "target" is not deterministically resolvable', $exception->getMessage());
        }
    }

    #[TestDox('persists a layout edited in the batch that creates it when its last tree resolves for the inserted root source')]
    public function testAcceptsALayoutWhoseLastTreeInTheCreatingBatchResolves(): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');

        $this->repository()->upsert([
            $this->layout('category', TestElementTypeLoader::UNRESOLVABLE, $layoutId),
            ['id' => $layoutId, 'layout' => $this->tree(TestElementTypeLoader::RESOLVABLE)],
        ], $context);

        $layout = $this->repository()->search(new Criteria([$layoutId]), $context)->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);
        static::assertSame(TestElementTypeLoader::RESOLVABLE, $layout->getLayout()[0]->component);
    }

    /**
     * The anchor rule at the strict write. `unresolved_required` is a binding-scope error, so the resolvability
     * predicate rejects the row before it is stored. The authored map carries an entry under a key that is not
     * the anchor, so a satisfaction rule reading "the key is present and non-null" would let this write through.
     *
     * {@see TestElementTypeLoader::TRANSLATABLE_REQUIRED} is the subject because every shipped translatable
     * property is optional, and its `label` declares no default, so the write-boundary seeder fills nothing.
     */
    #[TestDox('rejects a layout whose required translatable property carries a map with no anchor entry')]
    public function testRejectsARequiredTranslatablePropertyWithoutTheAnchorEntry(): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');

        $payload = $this->layout('category', TestElementTypeLoader::TRANSLATABLE_REQUIRED, $layoutId);
        $payload['layout'] = $this->translatableTree([$this->ids->get('other-language') => 'Label copy']);

        try {
            $this->repository()->create([$payload], $context);
            static::fail('Expected the resolvability gate to reject the missing anchor entry.');
        } catch (WriteException $exception) {
            static::assertStringContainsString('Required property "label" has no value.', $exception->getMessage());
        }

        static::assertNull($this->repository()->searchIds(new Criteria([$layoutId]), $context)->firstId());
    }

    #[TestDox('rejects an update that changes the immutable root source and leaves the stored value unchanged')]
    public function testRejectsRootSourceChange(): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');
        $this->repository()->create([$this->layout('category', TestElementTypeLoader::RESOLVABLE, $layoutId)], $context);

        try {
            $this->repository()->update([['id' => $layoutId, 'rootSource' => 'product']], $context);
            static::fail('Expected the DAL to reject the change of the immutable root source.');
        } catch (WriteException $exception) {
            // Pin the rejection to the root_source field: the EntityWriteGateway immutable-violation message is
            // 'The field "root_source" of "content_layout" is immutable and cannot be updated.'
            static::assertStringContainsString('immutable', $exception->getMessage());
            static::assertStringContainsString('root_source', $exception->getMessage());
        }

        // The gate aborts the batch pre-commit, so the stored value must still be the original.
        $persisted = $this->repository()->search(new Criteria([$layoutId]), $context)->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $persisted);
        static::assertSame('category', $persisted->getRootSource());
    }

    /**
     * One Sync request updates a stored layout, deletes it and creates it again, with one of the two trees failing
     * the gate. Which write the DAL runs last is its own business, so the outcome may be a rejection or an
     * acceptance; either way the layout left in storage is one the gate accepts.
     */
    #[DataProvider('deleteAndReinsertWithOneRejectedTreeProvider')]
    #[TestDox('never stores a layout tree the gate rejects when $_dataName')]
    public function testAWriteNeverStoresATreeTheGateRejects(string $updateComponent, string $reinsertComponent): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');
        $this->repository()->create([$this->layout('none', TestElementTypeLoader::RESOLVABLE, $layoutId)], $context);

        $outcome = 'accepted';

        try {
            $this->syncUpdateDeleteReinsert($layoutId, $updateComponent, $reinsertComponent, $context);
        } catch (WriteException $exception) {
            $outcome = iterator_to_array($exception->getErrors(), false)[0]['code'];
        }

        static::assertContains($outcome, ['accepted', ViolationCode::UnregisteredComponent->value]);

        $stored = $this->repository()->search(new Criteria([$layoutId]), $context)->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $stored);
        static::assertSame([], $this->layoutGate()->wellFormedness($stored->getLayout())->intrinsicErrors());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function deleteAndReinsertWithOneRejectedTreeProvider(): iterable
    {
        yield 'the update carries the rejected tree' => [self::UNREGISTERED_COMPONENT, TestElementTypeLoader::RESOLVABLE];
        yield 'the reinsert carries the rejected tree' => [TestElementTypeLoader::RESOLVABLE, self::UNREGISTERED_COMPONENT];
    }

    #[TestDox('accepts one request that updates, deletes and recreates a stored layout with valid trees')]
    public function testDeleteAndReinsertWithValidTreesIsAccepted(): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');
        $this->repository()->create([$this->layout('none', TestElementTypeLoader::RESOLVABLE, $layoutId)], $context);

        $this->syncUpdateDeleteReinsert($layoutId, TestElementTypeLoader::RESOLVABLE, TestElementTypeLoader::RESOLVABLE, $context);

        $stored = $this->repository()->search(new Criteria([$layoutId]), $context)->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $stored);
        // The DAL's command order decides which of the two valid trees the batch leaves stored.
        static::assertContains(
            array_map(static fn (StoredElement $element): string => $element->id, $stored->getLayout()),
            [[$this->ids->get('update-element')], [$this->ids->get('reinsert-element')]]
        );
    }

    #[TestDox('reports the violation of a saved layout at the operation that saved it, not at a later rename')]
    public function testReportsTheViolationAtTheOperationThatWroteTheLayout(): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');
        $this->repository()->create([$this->layout('none', TestElementTypeLoader::RESOLVABLE, $layoutId)], $context);

        WriteViolations::assertRejectedAt(
            ['/save/0/' . $this->ids->get('element') => ViolationCode::UnregisteredComponent->value],
            fn (): WriteResult => $this->writer()->sync(
                [
                    new SyncOperation('save', ContentLayoutDefinition::ENTITY_NAME, SyncOperation::ACTION_UPSERT, [
                        ['id' => $layoutId, 'layout' => $this->tree(self::UNREGISTERED_COMPONENT)],
                    ]),
                    new SyncOperation('rename', ContentLayoutDefinition::ENTITY_NAME, SyncOperation::ACTION_UPSERT, [
                        ['id' => $layoutId, 'name' => 'renamed'],
                    ]),
                ],
                WriteContext::createFromContext($context)
            ),
        );
    }

    #[TestDox('accepts a rename of a layout whose stored root source is not registered')]
    public function testAcceptsARenameOfALayoutWithAnUnregisteredStoredRootSource(): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');
        $this->repository()->create([$this->layout('none', TestElementTypeLoader::RESOLVABLE, $layoutId)], $context);
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `content_layout` SET `root_source` = \'unregistered-source\' WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($layoutId)]
        );

        $this->repository()->update([['id' => $layoutId, 'name' => 'renamed']], $context);

        $stored = $this->repository()->search(new Criteria([$layoutId]), $context)->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $stored);
        static::assertSame('renamed', $stored->getName());
    }

    #[TestDox('stores root associations that resolve against the product root source: one segment, nested, and through a many-to-many association')]
    public function testAcceptsRootAssociationsThatResolve(): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');

        $this->repository()->create([[...$this->layout('product', TestElementTypeLoader::RESOLVABLE, $layoutId), 'rootAssociations' => ['manufacturer', 'manufacturer.media', 'categories.media']]], $context);

        static::assertSame(['manufacturer', 'manufacturer.media', 'categories.media'], $this->storedRootAssociations($layoutId));
    }

    #[TestDox('rejects created root associations with an unknown segment or a scalar field segment at their list index')]
    public function testRejectsUnresolvableRootAssociationsOnCreation(): void
    {
        $layoutId = $this->ids->get('layout');

        WriteViolations::assertRejectedAt(
            [
                '/0/rootAssociations/1' => ContentSystemException::ROOT_ASSOCIATION_UNRESOLVABLE,
                '/0/rootAssociations/2' => ContentSystemException::ROOT_ASSOCIATION_UNRESOLVABLE,
                '/0/rootAssociations/3' => ContentSystemException::ROOT_ASSOCIATION_UNRESOLVABLE,
            ],
            fn (): EntityWrittenContainerEvent => $this->repository()->create(
                [[...$this->layout('product', TestElementTypeLoader::RESOLVABLE, $layoutId), 'rootAssociations' => ['manufacturer', 'noSuchAssociation', 'name', 'manufacturer.name']]],
                Context::createDefaultContext(),
            ),
        );

        static::assertNull($this->repository()->searchIds(new Criteria([$layoutId]), Context::createDefaultContext())->firstId());
    }

    /**
     * @param array<array-key, mixed>|string $rootAssociations
     */
    #[TestDox('refuses a DAL write of root associations that are $_dataName')]
    #[DataProvider('malformedRootAssociationsProvider')]
    public function testRefusesMalformedRootAssociationsOnADalWrite(array|string $rootAssociations, string $propertyPath): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');
        $this->repository()->create([$this->layout('product', TestElementTypeLoader::RESOLVABLE, $layoutId)], $context);

        WriteViolations::assertRejectedAt(
            [$propertyPath => RootAssociationList::INVALID_ERROR],
            fn (): EntityWrittenContainerEvent => $this->repository()->update([['id' => $layoutId, 'rootAssociations' => $rootAssociations]], $context),
        );
        static::assertSame([], $this->storedRootAssociations($layoutId));
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>|string, string}>
     */
    public static function malformedRootAssociationsProvider(): iterable
    {
        yield 'a string instead of a list' => ['manufacturer', '/0/rootAssociations'];
        yield 'a string-keyed map instead of a list' => [['first' => 'manufacturer'], '/0/rootAssociations'];
        yield 'a list holding a non-string entry' => [['manufacturer', 5], '/0/rootAssociations/1'];
        yield 'a list holding an empty string' => [['manufacturer', ''], '/0/rootAssociations/1'];
        yield 'a list holding a path with an empty segment' => [['manufacturer', 'manufacturer.'], '/0/rootAssociations/1'];
    }

    #[TestDox('judges root associations an update adds against the stored $rootSource root source')]
    #[DataProvider('storedRootSourceProvider')]
    public function testJudgesAddedRootAssociationsAgainstTheStoredRootSource(string $rootSource, ?string $expectedCode): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');
        $this->repository()->create([$this->layout($rootSource, TestElementTypeLoader::RESOLVABLE, $layoutId)], $context);
        $update = fn (): EntityWrittenContainerEvent => $this->repository()->update([['id' => $layoutId, 'rootAssociations' => ['manufacturer']]], $context);

        if ($expectedCode === null) {
            WriteViolations::assertAccepted($update);
            static::assertSame(['manufacturer'], $this->storedRootAssociations($layoutId));

            return;
        }

        WriteViolations::assertRejectedAt(['/0/rootAssociations/0' => $expectedCode], $update);
        static::assertSame([], $this->storedRootAssociations($layoutId));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function storedRootSourceProvider(): iterable
    {
        yield 'product, which has a manufacturer' => ['product', null];
        yield 'category, which has none' => ['category', ContentSystemException::ROOT_ASSOCIATION_UNRESOLVABLE];
    }

    #[TestDox('accepts a DAL update that keeps a stored root association that no longer resolves and rejects one that adds an unresolvable path')]
    public function testKeepsAStoredRootAssociationThatNoLongerResolvesOnADalWrite(): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');
        $this->repository()->create([$this->layout('product', TestElementTypeLoader::RESOLVABLE, $layoutId)], $context);
        $this->storeRootAssociationsBypassingTheGate($layoutId, ['gone', 'manufacturer']);

        WriteViolations::assertAccepted(
            fn (): EntityWrittenContainerEvent => $this->repository()->update([['id' => $layoutId, 'rootAssociations' => ['gone', 'manufacturer', 'media']]], $context),
        );
        static::assertSame(['gone', 'manufacturer', 'media'], $this->storedRootAssociations($layoutId));

        WriteViolations::assertRejectedAt(
            ['/0/rootAssociations/1' => ContentSystemException::ROOT_ASSOCIATION_UNRESOLVABLE],
            fn (): EntityWrittenContainerEvent => $this->repository()->update([['id' => $layoutId, 'rootAssociations' => ['gone', 'bogus']]], $context),
        );
    }

    #[TestDox('accepts a layout write action row that keeps a stored root association that no longer resolves and rejects one that adds an unresolvable path')]
    public function testKeepsAStoredRootAssociationThatNoLongerResolvesOnALayoutWriteActionRow(): void
    {
        $context = Context::createDefaultContext();
        $layoutId = $this->ids->get('layout');
        $this->repository()->create([$this->layout('product', TestElementTypeLoader::RESOLVABLE, $layoutId)], $context);
        $this->storeRootAssociationsBypassingTheGate($layoutId, ['gone']);
        $revisions = $this->revisionService();

        $revisions->write([$this->writeRow($layoutId, $revisions->liveRevisionId($layoutId), ['gone', 'manufacturer'])], $context);
        static::assertSame(['gone', 'manufacturer'], $this->storedRootAssociations($layoutId));

        WriteViolations::assertRejected(
            [ContentSystemException::ROOT_ASSOCIATION_UNRESOLVABLE],
            fn (): array => $revisions->write([$this->writeRow($layoutId, $revisions->liveRevisionId($layoutId), ['gone', 'manufacturer', 'bogus'])], $context),
        );
        static::assertSame(['gone', 'manufacturer'], $this->storedRootAssociations($layoutId));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function elementLocalWiringDefectProvider(): iterable
    {
        yield 'two consumers sharing one base key' => [
            ['acceptsContext' => [
                'product' => ['type' => 'single', 'required' => false],
                'category' => ['type' => 'single', 'required' => false, 'propertyAlias' => 'product'],
            ]],
            ContentSystemException::PROPERTY_ALIAS_COLLISION,
        ];

        yield 'a redistributing consumer keyed by a dotted path' => [
            ['acceptsContext' => [
                'product.manufacturer' => ['type' => 'single', 'required' => false, 'redistribute' => true],
            ]],
            ContentSystemException::REDISTRIBUTE_DOTTED_PATH,
        ];

        yield 'a redistributing consumer whose derived key an authored provider holds' => [
            [
                'providesContext' => ['product' => ['type' => 'single', 'distribution' => 'broadcast']],
                'acceptsContext' => ['product' => ['type' => 'single', 'required' => false, 'redistribute' => true]],
            ],
            ContentSystemException::REDISTRIBUTE_CONFLICT,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function layout(string $rootSource, string $component, ?string $id = null): array
    {
        return [
            'id' => $id ?? $this->ids->get('layout'),
            'name' => 'gate-test',
            'version' => '1.0.0',
            'rootSource' => $rootSource,
            'rootAssociations' => [],
            'layout' => $this->tree($component),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tree(string $component, string $elementKey = 'element'): array
    {
        return [
            ['id' => $this->ids->get($elementKey), 'component' => $component, 'properties' => []],
        ];
    }

    /**
     * Distinct element ids keep the two trees' stored values apart even when both use the same component.
     */
    private function syncUpdateDeleteReinsert(string $layoutId, string $updateComponent, string $reinsertComponent, Context $context): void
    {
        $reinsert = $this->layout('none', $reinsertComponent, $layoutId);
        $reinsert['layout'] = $this->tree($reinsertComponent, 'reinsert-element');

        $this->writer()->sync(
            [
                new SyncOperation('update', ContentLayoutDefinition::ENTITY_NAME, SyncOperation::ACTION_UPSERT, [
                    ['id' => $layoutId, 'layout' => $this->tree($updateComponent, 'update-element')],
                ]),
                new SyncOperation('delete', ContentLayoutDefinition::ENTITY_NAME, SyncOperation::ACTION_DELETE, [
                    ['id' => $layoutId],
                ]),
                new SyncOperation('reinsert', ContentLayoutDefinition::ENTITY_NAME, SyncOperation::ACTION_UPSERT, [$reinsert]),
            ],
            WriteContext::createFromContext($context)
        );
    }

    /**
     * @return list<string>
     */
    private function storedRootAssociations(string $layoutId): array
    {
        $layout = $this->repository()->search(new Criteria([$layoutId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return $layout->getRootAssociations();
    }

    /**
     * Stands in for a stored path that stopped resolving, for example after the plugin that added its association
     * was uninstalled.
     *
     * @param list<string> $rootAssociations
     */
    private function storeRootAssociationsBypassingTheGate(string $layoutId, array $rootAssociations): void
    {
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `content_layout` SET `root_associations` = :rootAssociations WHERE `id` = :id',
            ['rootAssociations' => Json::encode($rootAssociations), 'id' => Uuid::fromHexToBytes($layoutId)]
        );
    }

    /**
     * A row of the layout write action that keeps the stored tree and writes the given root associations.
     *
     * @param list<string> $rootAssociations
     *
     * @return array{id: string, expectedHeadRevisionId: string, layout: StoredTree, fields: array<string, mixed>}
     */
    private function writeRow(string $layoutId, string $expectedHeadRevisionId, array $rootAssociations): array
    {
        $layout = $this->repository()->search(new Criteria([$layoutId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return ['id' => $layoutId, 'expectedHeadRevisionId' => $expectedHeadRevisionId, 'layout' => new StoredTree($layout->getLayout(), null, $rootAssociations), 'fields' => []];
    }

    private function revisionService(): LayoutRevisionService
    {
        $service = $this->getContainer()->get(LayoutRevisionService::class);
        static::assertInstanceOf(LayoutRevisionService::class, $service);

        return $service;
    }

    private function writer(): EntityWriter
    {
        $writer = $this->getContainer()->get(EntityWriter::class);
        static::assertInstanceOf(EntityWriter::class, $writer);

        return $writer;
    }

    private function layoutGate(): LayoutGate
    {
        $gate = $this->getContainer()->get(LayoutGate::class);
        static::assertInstanceOf(LayoutGate::class, $gate);

        return $gate;
    }

    /**
     * @param array<string, string> $labelMap
     *
     * @return list<array<string, mixed>>
     */
    private function translatableTree(array $labelMap): array
    {
        return [
            [
                'id' => $this->ids->get('element'),
                'component' => TestElementTypeLoader::TRANSLATABLE_REQUIRED,
                'properties' => ['label' => $labelMap],
            ],
        ];
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function repository(): EntityRepository
    {
        $repository = $this->getContainer()->get('content_layout.repository');
        static::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
