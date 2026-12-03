<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Mutation;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\ContentSystem\ContentSection;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Diagnostics\DiagnosticsReport;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutAnalysis;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutDiagnostics;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\Distribution\DistributionStrategy;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutRowLock;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutDraft;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevision;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\DefaultMappingSeeder;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingTokenParser;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingConsumers;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingTypeCompatibility;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\ContentSystem\Mutation\LayoutMutation;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationPipeline;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationResult;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\RemoveElement;
use Shopware\Core\Framework\ContentSystem\Mutation\PersistedLayoutMutator;
use Shopware\Core\Framework\ContentSystem\Resolution\ProvidedContext;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\ContentSystem\StoredElementBuilder;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(PersistedLayoutMutator::class)]
class PersistedLayoutMutatorTest extends TestCase
{
    private const VERSION = '2026-06-22T10:00:00.000+00:00';

    private IdsCollection $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = new IdsCollection();
    }

    #[TestDox('persists an orphaning mutation without the detached subtree and reports it for re-attachment')]
    public function testPersistsOrphaningMutationAndReportsOrphans(): void
    {
        $id = $this->ids->get('layout');
        $context = Context::createDefaultContext();
        $repository = $this->staticRepository($this->entity($id, null), $id, $context);

        $orphaning = $this->orphaningMutation('block-a');

        $mutator = new PersistedLayoutMutator($this->rowLock(), $repository, $this->registry(), $this->diagnostics(), $this->defaultMappingSeeder(), static::createStub(MutationPipeline::class), static::createStub(LayoutRevisionService::class), static::createStub(CacheInvalidator::class));

        $result = $mutator->mutate($id, null, $orphaning, $context);

        static::assertCount(1, $result->orphaned);
        static::assertSame('block-a', $result->orphaned[0]->id);
        // The detached element is gone from the committed payload, so a mutator that keeps the pre-mutation tree
        // (or skips the write) fails here rather than passing on the double's orphaned() report alone.
        $persisted = $repository->updates[0][0]['layout'];
        static::assertIsArray($persisted);
        static::assertSame(['block-b'], array_column($persisted, 'id'));
    }

    #[TestDox('a transaction retried after a deadlock reports the mutation of the last attempt only')]
    public function testARetriedTransactionReportsTheLastAttemptOnly(): void
    {
        $id = $this->ids->get('layout');
        $context = Context::createDefaultContext();
        $mutation = new RemoveElement('block-a');
        $once = $this->mutator($this->rowLock(), $id)->mutate($id, self::VERSION, $mutation, $context);

        $retryingRowLock = static::createStub(LayoutRowLock::class);
        $retryingRowLock->method('run')->willReturnCallback(static function (string $layoutId, \Closure $operation): mixed {
            $operation();

            return $operation();
        });
        $retried = $this->mutator($retryingRowLock, $id)->mutate($id, self::VERSION, $mutation, $context);

        static::assertSame($once->affectedElementIds, $retried->affectedElementIds);
        static::assertEquals($once->orphaned, $retried->orphaned);
    }

    #[TestDox('persists the mutated tree to the repository and returns the re-resolved layout')]
    public function testPersistsMutatedTreeAndReturnsReResolvedLayout(): void
    {
        $id = $this->ids->get('layout');
        $context = Context::createDefaultContext();
        $repository = $this->staticRepository($this->entity($id, self::VERSION), $id, $context);

        $mutator = new PersistedLayoutMutator($this->rowLock(), $repository, $this->registry(), $this->diagnostics(), $this->defaultMappingSeeder(), static::createStub(MutationPipeline::class), static::createStub(LayoutRevisionService::class), static::createStub(CacheInvalidator::class));

        $result = $mutator->mutate($id, self::VERSION, new RemoveElement('block-a'), $context);

        static::assertSame($id, $repository->updates[0][0]['id']);
        static::assertCount(1, $repository->updates[0][0]['layout']);
        static::assertSame(['block-b'], array_map(static fn (StoredElement $e): string => $e->id, $result->layout->roots));
    }

    public function testMutationReceivesTheRootSourceFromTheLockedLayout(): void
    {
        $id = $this->ids->get('layout');
        $context = Context::createDefaultContext();
        $repository = $this->staticRepository($this->entity($id, null, 'category'), $id, $context);
        $mutation = $this->createMock(LayoutMutation::class);
        $mutation->expects($this->once())->method('apply')->willReturnCallback(static function (StoredTree $tree): StoredTree {
            static::assertSame('category', $tree->rootSource);

            return $tree->remove('block-a');
        });
        $mutator = new PersistedLayoutMutator($this->rowLock(), $repository, $this->registry(), $this->diagnostics(), $this->defaultMappingSeeder(), static::createStub(MutationPipeline::class), static::createStub(LayoutRevisionService::class), static::createStub(CacheInvalidator::class));

        $result = $mutator->mutate($id, null, $mutation, $context);

        static::assertSame('category', $result->layout->rootSource);
    }

    #[DataProvider('diagnosesAgainstRootSourceProvider')]
    #[TestDox('diagnoses the mutated tree against the context resolved from the layouts root source ($_dataName)')]
    public function testDiagnosesAgainstResolvedRootSource(string $rootSource, bool $rooted): void
    {
        $id = $this->ids->get('layout');
        $context = Context::createDefaultContext();
        $repository = $this->staticRepository($this->entity($id, null, $rootSource), $id, $context);

        $rootContext = $rooted ? [$this->providedContext()] : [];

        $registry = $this->createMock(RootSourceRegistry::class);
        $registry->expects($this->once())->method('resolveGated')->with($rootSource, static::identicalTo($context))->willReturn($rootContext);

        $report = new DiagnosticsReport([]);
        $diagnostics = $this->createMock(LayoutDiagnostics::class);
        $diagnostics->expects($this->once())
            ->method('analyze')
            // The mutated stored roots go in unconverted: block-a is the removed element, so a tree still carrying
            // it (or carrying anything but stored elements) fails here rather than passing on an anything() match.
            ->with(
                static::callback(static function (array $tree): bool {
                    static::assertSame(['block-b'], array_map(static fn (StoredElement $element): string => $element->id, $tree));

                    return true;
                }),
                static::identicalTo($rootContext),
                $rootSource,
            )
            ->willReturn(new LayoutAnalysis($report, []));

        $mutator = new PersistedLayoutMutator($this->rowLock(), $repository, $registry, $diagnostics, $this->defaultMappingSeeder(), static::createStub(MutationPipeline::class), static::createStub(LayoutRevisionService::class), static::createStub(CacheInvalidator::class));

        $result = $mutator->mutate($id, null, new RemoveElement('block-a'), $context);

        static::assertSame($report, $result->diagnostics);
    }

    #[TestDox('accepts a token that matches updatedAt to the millisecond, ignoring sub-millisecond noise')]
    public function testAcceptsTokenMatchingToTheMillisecond(): void
    {
        $id = $this->ids->get('layout');
        $context = Context::createDefaultContext();
        $repository = $this->staticRepository($this->entity($id, '2026-06-22T10:00:00.123456+00:00'), $id, $context);

        $mutator = new PersistedLayoutMutator($this->rowLock(), $repository, $this->registry(), $this->diagnostics(), $this->defaultMappingSeeder(), static::createStub(MutationPipeline::class), static::createStub(LayoutRevisionService::class), static::createStub(CacheInvalidator::class));

        $result = $mutator->mutate($id, '2026-06-22T10:00:00.123000+00:00', new RemoveElement('block-a'), $context);

        static::assertSame(['block-b'], array_map(static fn (StoredElement $e): string => $e->id, $result->layout->roots));
    }

    #[DataProvider('callerScopeProvider')]
    #[TestDox('runs the repository write on the caller\'s scope when the mutation declares no write privilege ($_dataName)')]
    public function testWritesOnTheCallersScopeWithoutAWritePrivilege(string $callerScope): void
    {
        $id = $this->ids->get('layout');
        $scopes = [];
        $mutator = $this->scopeRecordingMutator($id, ['block-b'], $scopes);

        // RemoveElement keeps the inherited AbstractLayoutMutation::writePrivilege(), so this pins its null default.
        // The caller holds no privilege, so a mutator that checked one on this path would throw instead of writing.
        $this->adminApiContext()->scope(
            $callerScope,
            static fn (Context $callerContext): MutationResult => $mutator->mutate($id, null, new RemoveElement('block-a'), $callerContext),
        );

        static::assertSame(['search' => $callerScope, 'update' => $callerScope, 'resolve' => $callerScope], $scopes);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function callerScopeProvider(): iterable
    {
        yield 'a caller in user scope' => [Context::USER_SCOPE];

        // A second caller scope, so a default naming any one fixed scope moves the write off one of the two callers.
        yield 'a caller in crud scope' => [Context::CRUD_API_SCOPE];
    }

    #[DataProvider('writePrivilegeProvider')]
    #[TestDox('runs only the repository write in system scope for a caller holding the declared $_dataName and restores the caller\'s scope afterwards')]
    public function testScopesOnlyTheWriteToSystemScopeWhenTheCallerHoldsTheWritePrivilege(string $writePrivilege): void
    {
        $id = $this->ids->get('layout');
        $context = $this->adminApiContext([$writePrivilege]);
        $scopes = [];
        // The mutation removes block-a, so the committed roots differ from the stored ones: a commit that wrote the
        // pre-mutation roots would fail the payload assertion in the update() callback.
        $mutator = $this->scopeRecordingMutator($id, ['block-b'], $scopes);

        $removal = new RemoveElement('block-a');
        $mutation = static::createStub(LayoutMutation::class);
        // apply() receives no context, so the scope it runs in is read off the caller's context, which
        // Context::scope() would switch in place.
        $mutation->method('apply')->willReturnCallback(static function (StoredTree $tree) use ($removal, $context, &$scopes): StoredTree {
            $scopes['apply'] = $context->getScope();

            return $removal->apply($tree);
        });
        $mutation->method('writePrivilege')->willReturn($writePrivilege);

        $mutator->mutate($id, null, $mutation, $context);

        static::assertSame(
            ['search' => Context::USER_SCOPE, 'apply' => Context::USER_SCOPE, 'update' => Context::SYSTEM_SCOPE, 'resolve' => Context::USER_SCOPE],
            $scopes,
        );
        static::assertSame(Context::USER_SCOPE, $context->getScope());
    }

    #[TestDox('throws a missing-privilege 403 naming the declared write privilege before any read when the caller lacks it')]
    public function testRejectsACallerLackingTheWritePrivilegeBeforeAnyRead(): void
    {
        $id = $this->ids->get('layout');
        // The caller holds the entity's update privilege but not the declared one, so a mutator checking any
        // privilege other than the declared one lets the write through.
        $context = $this->adminApiContext(['content_layout:update']);

        // Neither the lock nor the load may happen, so the 403 also wins over a 404 for a layout that does not exist.
        $rowLock = $this->createMock(LayoutRowLock::class);
        $rowLock->expects($this->never())->method('run');
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('search');
        $repository->expects($this->never())->method('update');

        $mutation = $this->createMock(LayoutMutation::class);
        $mutation->expects($this->never())->method('apply');
        $mutation->method('writePrivilege')->willReturn('content_layout:translate');

        $mutator = new PersistedLayoutMutator($rowLock, $repository, $this->registry(), $this->diagnostics(), $this->defaultMappingSeeder(), static::createStub(MutationPipeline::class), static::createStub(LayoutRevisionService::class), static::createStub(CacheInvalidator::class));

        $this->expectExceptionObject(ContentSystemException::missingPrivileges(['content_layout:translate']));

        $mutator->mutate($id, null, $mutation, $context);
    }

    #[TestDox('loads, checks, writes and diagnoses inside the layout row lock that publishing also takes, and invalidates the layout cache once committed')]
    public function testRunsTheWholeMutationInsideTheRowLock(): void
    {
        $id = $this->ids->get('layout');
        $context = Context::createDefaultContext();
        $events = [];
        $collection = new ContentLayoutCollection([$this->entity($id, null)]);

        $repository = StaticEntityRepository::of(ContentLayoutCollection::class, [
            static function () use ($collection, &$events): ContentLayoutCollection {
                $events[] = 'search';

                return $collection;
            },
        ]);

        $diagnostics = static::createStub(LayoutDiagnostics::class);
        $diagnostics->method('analyze')->willReturnCallback(static function () use (&$events): LayoutAnalysis {
            $events[] = 'diagnose';

            return new LayoutAnalysis(new DiagnosticsReport([]), []);
        });

        $observe = static function (string $event) use (&$events): void {
            $events[] = $event;
        };
        $cacheInvalidator = static::createStub(CacheInvalidator::class);
        $cacheInvalidator->method('invalidate')->willReturnCallback(static function (array $tags) use (&$events): void {
            $events[] = 'invalidate ' . implode(', ', $tags);
        });
        $mutator = new PersistedLayoutMutator($this->rowLock($observe), $repository, $this->registry(), $diagnostics, $this->defaultMappingSeeder(), static::createStub(MutationPipeline::class), static::createStub(LayoutRevisionService::class), $cacheInvalidator);

        $mutator->mutate($id, null, new RemoveElement('block-a'), $context);

        static::assertSame(['enter', 'search', 'diagnose', 'commit', 'invalidate ' . ContentSection::MAIN->buildLayoutTag($id)], $events);
        static::assertCount(1, $repository->updates);
    }

    #[TestDox('a failing diagnosis leaves the row lock transaction by rolling it back, so the write does not land')]
    public function testFailingDiagnosisRollsTheWriteBack(): void
    {
        $id = $this->ids->get('layout');
        $context = Context::createDefaultContext();
        $repository = $this->staticRepository($this->entity($id, null), $id, $context);
        $failure = new \RuntimeException('diagnosis failed');
        $diagnostics = static::createStub(LayoutDiagnostics::class);
        $diagnostics->method('analyze')->willThrowException($failure);
        $events = [];
        $observe = static function (string $event) use (&$events): void {
            $events[] = $event;
        };
        $mutator = new PersistedLayoutMutator($this->rowLock($observe), $repository, $this->registry(), $diagnostics, $this->defaultMappingSeeder(), static::createStub(MutationPipeline::class), static::createStub(LayoutRevisionService::class), static::createStub(CacheInvalidator::class));

        try {
            $mutator->mutate($id, null, new RemoveElement('block-a'), $context);
            static::fail('Expected the diagnosis failure to propagate.');
        } catch (\RuntimeException $exception) {
            static::assertSame($failure, $exception);
        }

        static::assertSame(['enter', 'rollback'], $events);
    }

    #[TestDox('a draft mutation runs the draft pipeline on the head tree with the layouts root source and appends its result')]
    public function testDraftMutationRunsThePipelineOnTheHead(): void
    {
        $id = $this->ids->get('layout');
        $context = Context::createDefaultContext();
        $repository = $this->staticRepository($this->entity($id, null, 'category'), $id, $context);
        $head = [new StoredElement('block-a', 'text'), new StoredElement('block-b', 'text')];
        $mutation = new RemoveElement('block-a');
        $rootContext = [$this->providedContext()];

        $registry = $this->createMock(RootSourceRegistry::class);
        $registry->expects($this->once())->method('resolveGated')->with('category', static::identicalTo($context))->willReturn($rootContext);

        $pipelineResult = MutationResult::fromAnalyzedMutation(
            new StoredTree([$head[1]], 'category'),
            new LayoutAnalysis(new DiagnosticsReport([]), []),
            $mutation,
        );
        $pipeline = $this->createMock(MutationPipeline::class);
        $pipeline->expects($this->once())->method('run')
            ->with(static::identicalTo($mutation), static::equalTo(new StoredTree($head, 'category')), $rootContext)
            ->willReturn($pipelineResult);

        $now = new \DateTimeImmutable();
        $revision = new LayoutRevision('revision-2', 'revision-1', $now, null);
        $draft = new LayoutDraft('draft', 'Draft', 'revision-0', 'revision-2', 'revision-0', 0, $now, null, $now);
        $revisions = $this->createMock(LayoutRevisionService::class);
        $revisions->expects($this->once())->method('appendRevision')
            ->with($id, 'draft', 'revision-1', static::anything(), static::identicalTo($context))
            ->willReturnCallback(static function (string $layoutId, string $draftId, string $expectedHeadRevisionId, \Closure $derive) use ($head, $revision, $draft): array {
                $derived = $derive($head);
                static::assertInstanceOf(StoredTree::class, $derived);
                static::assertSame(['block-b'], array_map(static fn (StoredElement $e): string => $e->id, $derived->roots));

                return ['revision' => $revision, 'draft' => $draft, 'layout' => $derived->roots];
            });

        $mutator = new PersistedLayoutMutator($this->rowLock(), $repository, $registry, $this->diagnostics(), $this->defaultMappingSeeder(), $pipeline, $revisions, static::createStub(CacheInvalidator::class));

        $result = $mutator->mutateDraft($id, 'draft', 'revision-1', $mutation, $context);

        static::assertSame($pipelineResult, $result->mutation);
        static::assertSame($revision, $result->revision);
        static::assertSame($draft, $result->draft);
        static::assertSame([], $repository->updates);
    }

    #[TestDox('propagates a WriteException from the committing write without swallowing it')]
    public function testPropagatesWriteGateRejection(): void
    {
        $id = $this->ids->get('layout');
        $repository = $this->repository($this->entity($id, null));

        $writeException = (new WriteException())->add(new \RuntimeException('binding broke resolvability'));
        $repository->method('update')->willThrowException($writeException);

        $mutator = new PersistedLayoutMutator($this->rowLock(), $repository, $this->registry(), $this->diagnostics(), $this->defaultMappingSeeder(), static::createStub(MutationPipeline::class), static::createStub(LayoutRevisionService::class), static::createStub(CacheInvalidator::class));

        $this->expectExceptionObject($writeException);

        $mutator->mutate($id, null, new RemoveElement('block-a'), Context::createDefaultContext());
    }

    #[TestDox('throws layoutNotFound and never writes when the layout does not exist')]
    public function testThrowsWhenLayoutDoesNotExist(): void
    {
        $id = $this->ids->get('layout');

        $this->assertMutateThrowsWithoutWriting($id, null, null, ContentSystemException::contentLayoutNotFound($id));
    }

    /**
     * @param ?string $committedUpdatedAt the row's stored updatedAt
     * @param string $token the optimistic-concurrency token the caller passes
     */
    #[DataProvider('rejectsVersionConflictProvider')]
    #[TestDox('throws layoutVersionConflict and never writes when the token does not match updatedAt ($_dataName)')]
    public function testRejectsVersionConflictWithoutWriting(?string $committedUpdatedAt, string $token): void
    {
        $id = $this->ids->get('layout');

        $this->assertMutateThrowsWithoutWriting(
            $id,
            $this->entity($id, $committedUpdatedAt),
            $token,
            ContentSystemException::layoutVersionConflict($id),
        );
    }

    #[TestDox('rejects an unparseable expected version token with a 400 without writing')]
    public function testRejectsUnparseableVersionTokenWithoutWriting(): void
    {
        $id = $this->ids->get('layout');

        $this->assertMutateThrowsWithoutWriting(
            $id,
            $this->entity($id, self::VERSION),
            'not-a-date',
            ContentSystemException::invalidVersionToken('not-a-date'),
        );
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function diagnosesAgainstRootSourceProvider(): iterable
    {
        yield 'an entity root source threads its resolved root-ambient context' => ['product', true];
        yield 'a none-rooted layout threads an empty context, never a null context' => ['none', false];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writePrivilegeProvider(): iterable
    {
        yield 'translate privilege' => ['content_layout:translate'];

        // A second privilege, held alone, so a mutator that checks a fixed privilege instead of the declared one fails.
        yield 'update privilege' => ['content_layout:update'];
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function rejectsVersionConflictProvider(): iterable
    {
        yield 'a stale token older than the committed updatedAt' => [self::VERSION, '2020-01-01T00:00:00.000+00:00'];
        yield 'a token differing from updatedAt at the millisecond' => ['2026-06-22T10:00:00.123000+00:00', '2026-06-22T10:00:00.456000+00:00'];
        yield 'a non-null token for a never-updated layout' => [null, '2026-01-01T00:00:00.000+00:00'];
    }

    /**
     * Asserts mutate() throws the expected exception and commits no write, reading the absence of a write off the
     * StaticEntityRepository's recorded updates rather than a mock interaction.
     */
    private function assertMutateThrowsWithoutWriting(
        string $layoutId,
        ?ContentLayoutEntity $entity,
        ?string $token,
        ContentSystemException $expected,
    ): void {
        $context = Context::createDefaultContext();
        $repository = $this->staticRepository($entity, $layoutId, $context);
        $mutator = new PersistedLayoutMutator($this->rowLock(), $repository, $this->registry(), $this->diagnostics(), $this->defaultMappingSeeder(), static::createStub(MutationPipeline::class), static::createStub(LayoutRevisionService::class), static::createStub(CacheInvalidator::class));

        try {
            $mutator->mutate($layoutId, $token, new RemoveElement('block-a'), $context);
            static::fail('Expected a ' . $expected->getErrorCode() . ' exception, but none was thrown.');
        } catch (ContentSystemException $exception) {
            static::assertSame($expected->getErrorCode(), $exception->getErrorCode());
            static::assertSame($expected->getMessage(), $exception->getMessage());
        }

        static::assertSame([], $repository->updates);
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>&Stub
     */
    private function repository(?ContentLayoutEntity $entity): EntityRepository
    {
        $context = Context::createDefaultContext();
        $collection = new ContentLayoutCollection($entity === null ? [] : [$entity]);
        $searchResult = new EntitySearchResult('content_layout', $collection->count(), $collection, null, new Criteria(), $context);

        $repository = static::createStub(EntityRepository::class);
        $repository->method('search')->willReturn($searchResult);

        return $repository;
    }

    /**
     * The search is served through the callable form so the load is pinned: the queued-value form ignores the
     * Criteria and the Context entirely, and would answer a lookup by any id, in any context, with this row.
     *
     * @return StaticEntityRepository<ContentLayoutCollection>
     */
    private function staticRepository(?ContentLayoutEntity $entity, string $expectedLayoutId, Context $expectedContext): StaticEntityRepository
    {
        $collection = new ContentLayoutCollection($entity === null ? [] : [$entity]);

        $repository = StaticEntityRepository::of(ContentLayoutCollection::class, [
            static function (Criteria $criteria, Context $context) use ($collection, $expectedLayoutId, $expectedContext): ContentLayoutCollection {
                static::assertSame([$expectedLayoutId], array_values($criteria->getIds()));
                static::assertSame($expectedContext, $context);

                return $collection;
            },
        ]);

        return $repository;
    }

    /**
     * A mutator whose repository and root-source registry record, under 'search', 'update' and 'resolve', the scope
     * the context carries while each call runs. Context::scope() switches the scope in place and restores it on
     * return, so only a capture inside the call observes the scope that call ran in. The update callback also pins
     * the committed payload to one write of the layout id with the expected root ids, and fails a second update().
     *
     * @param list<string> $expectedRootIds the ids of the roots the single update() must carry
     * @param array<string, string> $scopes
     */
    private function scopeRecordingMutator(string $layoutId, array $expectedRootIds, array &$scopes): PersistedLayoutMutator
    {
        $collection = new ContentLayoutCollection([$this->entity($layoutId, null)]);

        $repository = static::createStub(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use ($collection, &$scopes): EntitySearchResult {
                $scopes['search'] = $context->getScope();

                return new EntitySearchResult('content_layout', $collection->count(), $collection, null, $criteria, $context);
            }
        );
        $repository->method('update')->willReturnCallback(
            static function (array $data, Context $context) use (&$scopes, $layoutId, $expectedRootIds): EntityWrittenContainerEvent {
                static::assertArrayNotHasKey('update', $scopes, 'The layout must be written by exactly one update() call.');
                static::assertCount(1, $data);
                static::assertSame($layoutId, $data[0]['id']);
                static::assertSame($expectedRootIds, array_column($data[0]['layout'], 'id'));

                $scopes['update'] = $context->getScope();

                return new EntityWrittenContainerEvent($context, new NestedEventCollection(), []);
            }
        );

        $registry = static::createStub(RootSourceRegistry::class);
        $registry->method('resolveGated')->willReturnCallback(
            static function (?string $rootSource, Context $context) use (&$scopes): array {
                $scopes['resolve'] = $context->getScope();

                return [];
            }
        );

        return new PersistedLayoutMutator($this->rowLock(), $repository, $registry, $this->diagnostics(), $this->defaultMappingSeeder(), static::createStub(MutationPipeline::class), static::createStub(LayoutRevisionService::class), static::createStub(CacheInvalidator::class));
    }

    /**
     * An Admin API caller's context starts in user scope. A SystemSource context starts in system scope already,
     * so a write switched to system scope would be indistinguishable from one left on the caller's scope, and it
     * holds every privilege, so a missing one could not be modelled.
     *
     * @param list<string> $permissions
     */
    private function adminApiContext(array $permissions = []): Context
    {
        $source = new AdminApiSource($this->ids->get('user'));
        $source->setPermissions($permissions);

        return Context::createDefaultContext($source);
    }

    private function entity(string $id, ?string $updatedAt, string $rootSource = 'product'): ContentLayoutEntity
    {
        $entity = new ContentLayoutEntity();
        $entity->setId($id);
        $entity->setUniqueIdentifier($id);
        $entity->setRootSource($rootSource);
        $entity->setLayout([
            StoredElementBuilder::create('Sw:Card', 'block-a')->build(),
            StoredElementBuilder::create('Sw:Card', 'block-b')->build(),
        ]);

        if ($updatedAt !== null) {
            $entity->setUpdatedAt(new \DateTimeImmutable($updatedAt));
        }

        return $entity;
    }

    private function mutator(LayoutRowLock $rowLock, string $id): PersistedLayoutMutator
    {
        $entity = $this->entity($id, self::VERSION);
        $search = static fn (): ContentLayoutCollection => new ContentLayoutCollection([$entity]);
        $repository = StaticEntityRepository::of(ContentLayoutCollection::class, [$search, $search]);

        return new PersistedLayoutMutator($rowLock, $repository, $this->registry(), $this->diagnostics(), $this->defaultMappingSeeder(), static::createStub(MutationPipeline::class), static::createStub(LayoutRevisionService::class), static::createStub(CacheInvalidator::class));
    }

    private function rowLock(?\Closure $observe = null): LayoutRowLock
    {
        $rowLock = static::createStub(LayoutRowLock::class);
        $rowLock->method('run')->willReturnCallback(static function (string $layoutId, \Closure $operation) use ($observe): mixed {
            $observe?->__invoke('enter');

            try {
                $result = $operation();
            } catch (\Throwable $exception) {
                $observe?->__invoke('rollback');

                throw $exception;
            }

            $observe?->__invoke('commit');

            return $result;
        });

        return $rowLock;
    }

    private function registry(): RootSourceRegistry
    {
        $registry = static::createStub(RootSourceRegistry::class);
        $registry->method('resolveGated')->willReturn([]);

        return $registry;
    }

    private function diagnostics(): LayoutDiagnostics
    {
        $diagnostics = static::createStub(LayoutDiagnostics::class);
        $diagnostics->method('analyze')->willReturn(new LayoutAnalysis(new DiagnosticsReport([]), []));

        return $diagnostics;
    }

    private function defaultMappingSeeder(): DefaultMappingSeeder
    {
        $types = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $candidateRegistry = static::createStub(AbstractContentSystemMappingCandidateRegistry::class);

        return new DefaultMappingSeeder(
            $types,
            new StoredMappingInspector(
                $types,
                $candidateRegistry,
                new MappingTypeCompatibility(),
                new MappingConsumers(),
                new InlineMappingTokenParser(),
            ),
        );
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

    private function orphaningMutation(string $orphanId): LayoutMutation
    {
        return new class($orphanId) implements LayoutMutation {
            /**
             * @var list<StoredElement>
             */
            private array $detached = [];

            public function __construct(private readonly string $orphanId)
            {
            }

            public function apply(StoredTree $tree): StoredTree
            {
                $node = $tree->find($this->orphanId);

                Assert::assertInstanceOf(
                    StoredElement::class,
                    $node,
                    \sprintf('The orphaning double expects "%s" in the tree.', $this->orphanId)
                );

                $this->detached = [$node];

                return $tree->remove($this->orphanId);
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
                return $this->detached;
            }

            public function droppedWiring(): array
            {
                return [];
            }

            public function droppedProperties(): array
            {
                return [];
            }

            public function writePrivilege(): ?string
            {
                return null;
            }
        };
    }
}
