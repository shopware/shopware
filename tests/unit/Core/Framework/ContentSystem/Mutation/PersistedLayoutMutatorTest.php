<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Mutation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Diagnostics\DiagnosticsReport;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutAnalysis;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutDiagnostics;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\Distribution\DistributionStrategy;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutDraft;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevision;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Mutation\LayoutMutation;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationPipeline;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationResult;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\RemoveElement;
use Shopware\Core\Framework\ContentSystem\Mutation\PersistedLayoutMutator;
use Shopware\Core\Framework\ContentSystem\Resolution\ProvidedContext;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(PersistedLayoutMutator::class)]
class PersistedLayoutMutatorTest extends TestCase
{
    private const LAYOUT_ID = 'layout';

    private const LIVE = 'live-revision';

    /**
     * @return iterable<string, array{bool}>
     */
    public static function targetProvider(): iterable
    {
        yield 'a live mutation' => [false];
        yield 'a draft mutation' => [true];
    }

    #[DataProvider('targetProvider')]
    #[TestDox('runs the draft pipeline, consumer mirroring included, on the target tree of $_dataName with the layout\'s root source and context')]
    public function testRunsThePipelineOnTheTargetTree(bool $draft): void
    {
        $context = Context::createDefaultContext();
        $mutation = new RemoveElement('block-a');
        $rootContext = [$this->providedContext()];
        $tree = [new StoredElement('block-a', 'text'), new StoredElement('block-b', 'text')];

        $registry = $this->createMock(RootSourceRegistry::class);
        $registry->expects($this->once())->method('resolveGated')->with('category', static::identicalTo($context))->willReturn($rootContext);

        $pipeline = $this->createMock(MutationPipeline::class);
        $pipeline->expects($this->once())->method('run')
            ->with(static::identicalTo($mutation), static::equalTo(new StoredTree($tree, 'category')), $rootContext)
            ->willReturn($this->pipelineResult([$tree[1]], $mutation));

        $this->mutate($draft, $this->mutator($this->revisions($tree), $registry, $pipeline), $mutation, $context);
    }

    #[DataProvider('targetProvider')]
    #[TestDox('answers the tree the write boundary stored for $_dataName, diagnosed against the layout\'s root context')]
    public function testAnswersTheStoredTree(bool $draft): void
    {
        $mutation = new RemoveElement('block-a');
        $stored = [new StoredElement('block-b', 'text-as-stored')];
        $rootContext = [$this->providedContext()];

        $registry = static::createStub(RootSourceRegistry::class);
        $registry->method('resolveGated')->willReturn($rootContext);
        $pipeline = static::createStub(MutationPipeline::class);
        $pipeline->method('run')->willReturn($this->pipelineResult([new StoredElement('block-b', 'text')], $mutation));
        $analysis = new LayoutAnalysis(new DiagnosticsReport([]), []);
        $diagnostics = $this->createMock(LayoutDiagnostics::class);
        $diagnostics->expects($this->once())->method('analyze')->with($stored, $rootContext, 'category')->willReturn($analysis);

        $result = $this->mutate($draft, $this->mutator($this->revisions([new StoredElement('block-a', 'text')], $stored), $registry, $pipeline, $diagnostics), $mutation, Context::createDefaultContext());

        static::assertEquals(new StoredTree($stored, 'category'), $result->layout);
        static::assertSame(['block-b'], $result->affectedElementIds);
    }

    #[TestDox('passes the live revision the caller saw to the live edit and answers the revision it made live')]
    public function testALiveMutationAnswersTheNewLiveRevision(): void
    {
        $revisions = $this->revisions([new StoredElement('block-a', 'text')]);

        $result = $this->mutator($revisions)->mutate(self::LAYOUT_ID, self::LIVE, new RemoveElement('block-a'), Context::createDefaultContext());

        static::assertSame('written-revision', $result->liveRevisionId);
    }

    #[TestDox('reports only the mutation of the last attempt when the lock retries the derivation')]
    public function testARetriedDerivationReportsTheLastAttemptOnly(): void
    {
        $revisions = static::createStub(LayoutRevisionService::class);
        $revisions->method('edit')->willReturnCallback(
            static function (string $layoutId, string $expected, \Closure $derive): array {
                $derive([new StoredElement('first', 'text')]);
                $derived = self::derive($derive, [new StoredElement('second', 'text')]);

                return ['revisionId' => 'written-revision', 'layout' => $derived->roots];
            }
        );
        $pipeline = static::createStub(MutationPipeline::class);
        $pipeline->method('run')->willReturnCallback(static fn (LayoutMutation $mutation, StoredTree $tree): MutationResult => MutationResult::fromParts(
            new StoredTree($tree->roots, 'category'),
            [],
            new DiagnosticsReport([]),
            array_map(static fn (StoredElement $element): string => $element->id, $tree->roots),
            $tree->roots,
        ));

        $result = $this->mutator($revisions, null, $pipeline)->mutate(self::LAYOUT_ID, self::LIVE, new RemoveElement('gone'), Context::createDefaultContext());

        static::assertSame(['second'], $result->mutation->affectedElementIds);
        static::assertSame(['second'], array_map(static fn (StoredElement $element): string => $element->id, $result->mutation->orphaned));
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function writePrivilegeProvider(): iterable
    {
        yield 'the caller\'s scope for an operation declaring no write privilege' => [null, false];
        yield 'system scope for an operation declaring a write privilege its caller holds' => ['content_layout:translate', true];
    }

    #[DataProvider('writePrivilegeProvider')]
    #[TestDox('writes the live tree in $_dataName')]
    public function testScopesTheLiveWriteByTheDeclaredWritePrivilege(?string $writePrivilege, bool $systemScope): void
    {
        $mutation = $writePrivilege === null ? new RemoveElement('block-a') : $this->privilegedMutation();
        $revisions = $this->createMock(LayoutRevisionService::class);
        $revisions->expects($this->once())->method('edit')
            ->with(self::LAYOUT_ID, self::LIVE, static::anything(), $systemScope, static::anything())
            ->willReturnCallback(
                static fn (string $layoutId, string $expected, \Closure $derive): array => ['revisionId' => 'written-revision', 'layout' => self::derive($derive, [])->roots],
            );
        $pipeline = static::createStub(MutationPipeline::class);
        $pipeline->method('run')->willReturn($this->pipelineResult([], $mutation));

        $this->mutator($revisions, null, $pipeline)->mutate(self::LAYOUT_ID, self::LIVE, $mutation, $this->adminApiContext(['content_layout:translate']));
    }

    #[DataProvider('targetProvider')]
    #[TestDox('rejects $_dataName by a caller lacking the declared write privilege with a 403 before anything is read or written')]
    public function testRejectsACallerLackingTheWritePrivilegeFirst(bool $draft): void
    {
        $revisions = $this->createMock(LayoutRevisionService::class);
        $revisions->expects($this->never())->method($draft ? 'appendRevision' : 'edit');

        try {
            $this->mutate($draft, $this->mutator($revisions), $this->privilegedMutation(), $this->adminApiContext());
            static::fail('Expected the missing write privilege to be rejected.');
        } catch (\Throwable $exception) {
            static::assertEquals(ContentSystemException::missingPrivileges(['content_layout:translate']), $exception);
        }
    }

    #[DataProvider('targetProvider')]
    #[TestDox('rejects $_dataName of a layout that does not exist as not found')]
    public function testALayoutThatDoesNotExistIsNotFound(bool $draft): void
    {
        $this->expectExceptionObject(ContentSystemException::contentLayoutNotFound(self::LAYOUT_ID));

        $this->mutate($draft, $this->mutator($this->revisions([]), null, null, null, null), new RemoveElement('block-a'), Context::createDefaultContext());
    }

    #[TestDox('loads the layout by the id it mutates')]
    public function testLoadsTheLayoutByTheIdItMutates(): void
    {
        $entity = new ContentLayoutEntity();
        $entity->setId(self::LAYOUT_ID);
        $entity->setUniqueIdentifier(self::LAYOUT_ID);
        $entity->setRootSource('category');
        $repository = StaticEntityRepository::of(ContentLayoutCollection::class, [new ContentLayoutCollection([$entity])]);

        $registry = static::createStub(RootSourceRegistry::class);
        $registry->method('resolveGated')->willReturn([]);
        $pipeline = static::createStub(MutationPipeline::class);
        $pipeline->method('run')->willReturnCallback(fn (LayoutMutation $mutation, StoredTree $tree): MutationResult => $this->pipelineResult($mutation->apply($tree)->roots, $mutation));
        $diagnostics = static::createStub(LayoutDiagnostics::class);
        $diagnostics->method('analyze')->willReturn(new LayoutAnalysis(new DiagnosticsReport([]), []));

        $mutator = new PersistedLayoutMutator($repository, $registry, $diagnostics, $pipeline, $this->revisions([new StoredElement('block-a', 'text')]));
        $mutator->mutate(self::LAYOUT_ID, self::LIVE, new RemoveElement('block-a'), Context::createDefaultContext());

        static::assertSame(
            [[self::LAYOUT_ID]],
            array_map(static fn (Criteria $criteria): array => $criteria->getIds(), $repository->searchedCriteria),
        );
    }

    #[TestDox('answers the moved draft for a draft mutation')]
    public function testADraftMutationAnswersTheMovedDraft(): void
    {
        $revisions = $this->revisions([new StoredElement('block-a', 'text')]);

        $result = $this->mutator($revisions)->mutateDraft(self::LAYOUT_ID, 'draft', 'head', new RemoveElement('block-a'), Context::createDefaultContext());

        static::assertSame('appended-revision', $result->draft->head);
    }

    private function mutate(bool $draft, PersistedLayoutMutator $mutator, LayoutMutation $mutation, Context $context): MutationResult
    {
        return $draft
            ? $mutator->mutateDraft(self::LAYOUT_ID, 'draft', 'head', $mutation, $context)->mutation
            : $mutator->mutate(self::LAYOUT_ID, self::LIVE, $mutation, $context)->mutation;
    }

    /**
     * A revision service that hands `$tree` to the derivation of either target and stores `$stored`, or the derived
     * tree when it is null.
     *
     * @param list<StoredElement> $tree
     * @param list<StoredElement>|null $stored
     */
    private function revisions(array $tree, ?array $stored = null): LayoutRevisionService
    {
        $now = new \DateTimeImmutable();
        $revisions = static::createStub(LayoutRevisionService::class);
        $revisions->method('edit')->willReturnCallback(
            static function (string $layoutId, string $expected, \Closure $derive) use ($tree, $stored): array {
                static::assertSame(self::LIVE, $expected);
                $derived = self::derive($derive, $tree)->roots;

                return ['revisionId' => 'written-revision', 'layout' => $stored ?? $derived];
            }
        );
        $revisions->method('appendRevision')->willReturnCallback(
            static function (string $layoutId, string $draftId, string $expected, \Closure $derive) use ($tree, $stored, $now): array {
                $derived = self::derive($derive, $tree)->roots;

                return [
                    'revision' => new LayoutRevision('appended-revision', $expected, $now, null),
                    'draft' => new LayoutDraft($draftId, 'Draft', 'base', 'appended-revision', 'base', 0, $now, null, $now),
                    'layout' => $stored ?? $derived,
                ];
            }
        );

        return $revisions;
    }

    /**
     * @param list<StoredElement> $tree
     */
    private static function derive(\Closure $derive, array $tree): StoredTree
    {
        $derived = $derive($tree);
        static::assertInstanceOf(StoredTree::class, $derived);

        return $derived;
    }

    private function mutator(
        LayoutRevisionService $revisions,
        ?RootSourceRegistry $registry = null,
        ?MutationPipeline $pipeline = null,
        ?LayoutDiagnostics $diagnostics = null,
        ?ContentLayoutEntity $entity = new ContentLayoutEntity(),
    ): PersistedLayoutMutator {
        if ($entity !== null) {
            $entity->setId(self::LAYOUT_ID);
            $entity->setUniqueIdentifier(self::LAYOUT_ID);
            $entity->setRootSource('category');
        }

        if ($registry === null) {
            $registry = static::createStub(RootSourceRegistry::class);
            $registry->method('resolveGated')->willReturn([]);
        }

        if ($pipeline === null) {
            $pipeline = static::createStub(MutationPipeline::class);
            $pipeline->method('run')->willReturnCallback(fn (LayoutMutation $mutation, StoredTree $tree): MutationResult => $this->pipelineResult($mutation->apply($tree)->roots, $mutation));
        }

        if ($diagnostics === null) {
            $diagnostics = static::createStub(LayoutDiagnostics::class);
            $diagnostics->method('analyze')->willReturn(new LayoutAnalysis(new DiagnosticsReport([]), []));
        }

        $search = static fn (): ContentLayoutCollection => new ContentLayoutCollection($entity === null ? [] : [$entity]);

        return new PersistedLayoutMutator(
            StaticEntityRepository::of(ContentLayoutCollection::class, [$search, $search, $search]),
            $registry,
            $diagnostics,
            $pipeline,
            $revisions,
        );
    }

    /**
     * @param list<StoredElement> $tree
     */
    private function pipelineResult(array $tree, LayoutMutation $mutation): MutationResult
    {
        return MutationResult::fromParts(
            new StoredTree($tree, 'category'),
            [],
            new DiagnosticsReport([]),
            array_map(static fn (StoredElement $element): string => $element->id, $tree),
            $mutation->orphaned(),
        );
    }

    /**
     * @param list<string> $permissions
     */
    private function adminApiContext(array $permissions = []): Context
    {
        $source = new AdminApiSource('0123456789abcdef0123456789abcdef');
        $source->setPermissions($permissions);

        return Context::createDefaultContext($source);
    }

    private function providedContext(): ProvidedContext
    {
        return new ProvidedContext(
            contextKey: 'product',
            fqcn: \stdClass::class,
            contextType: ContextType::Single,
            providerElementId: null,
            distribution: DistributionStrategy::Broadcast,
        );
    }

    private function privilegedMutation(): LayoutMutation
    {
        return new class implements LayoutMutation {
            public function apply(StoredTree $tree): StoredTree
            {
                return $tree;
            }

            public function affected(): array
            {
                return [];
            }

            public function created(): array
            {
                return [];
            }

            public function freshlyScaffolded(): array
            {
                return [];
            }

            public function orphaned(): array
            {
                return [];
            }

            public function droppedWiring(): array
            {
                return [];
            }

            public function droppedProperties(): array
            {
                return [];
            }

            public function writePrivilege(): string
            {
                return 'content_layout:translate';
            }
        };
    }
}
