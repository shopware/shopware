<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Revision;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\ContentSystem\Binding\AttributionReconciler;
use Shopware\Core\Framework\ContentSystem\ContentSection;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Diagnostics\DiagnosticsReport;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredElementCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeConstraints;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\BoxSpacingNormalizer;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\ElementStyleNormalizer;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Registry\AbstractContentSystemStyleOptionRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Validation\StyleOptionConstraintDeriver;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutDefinition;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutAdmission;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutDefaultSeeder;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutRowLock;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutWriteBoundary;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutDraft;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevision;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionStore;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\RevisionGraph;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTreeStyleNormalizer;
use Shopware\Core\Framework\ContentSystem\Validation\LayoutGate;
use Shopware\Core\Framework\ContentSystem\Validation\ViolationConstraintMapper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteTypeIntendException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\Test\Stub\ContentSystem\StoredElementBuilder;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LayoutRevisionService::class)]
class LayoutRevisionServiceTest extends TestCase
{
    private const LAYOUT_ID = 'layout';

    private const DRAFT_ID = 'draft';

    private const HEAD = 'head';

    private const LIVE = 'live';

    /**
     * @param \Closure(LayoutRevisionService): mixed $operation
     * @param list<string> $accesses
     */
    #[DataProvider('graphOperationProvider')]
    #[TestDox('reads the live state, the draft and the revision graph and writes the graph only inside the layout row lock when $_dataName')]
    public function testRunsInsideTheRowLock(\Closure $operation, array $accesses): void
    {
        $events = [];

        $operation($this->service(static::createStub(AttributionReconciler::class), $this->observedRowLock($events), $this->store($events), $this->quietCacheInvalidator(), $this->emptyRepository(), $this->passingSeeder(), $this->emptyStyleOptions()));

        static::assertSame('enter', array_shift($events));
        static::assertSame('publication', array_shift($events));
        static::assertSame('commit', array_pop($events));
        foreach ($accesses as $access) {
            static::assertContains($access, $events);
        }
        static::assertNotContains('enter', $events);
        static::assertNotContains('commit', $events);
    }

    public static function graphOperationProvider(): \Generator
    {
        yield 'creating a draft' => [
            static fn (LayoutRevisionService $service): LayoutDraft => $service->createDraft(self::LAYOUT_ID, Context::createDefaultContext()),
            ['graph', 'saveDraft'],
        ];

        yield 'editing a draft' => [
            static fn (LayoutRevisionService $service): array => $service->appendRevision(
                self::LAYOUT_ID,
                self::DRAFT_ID,
                self::HEAD,
                static fn (): StoredTree => new StoredTree([StoredElementBuilder::create('Sw:Block', 'el')->build()]),
                Context::createDefaultContext(),
            ),
            ['draft', 'tree', 'insertRevision', 'graph'],
        ];

        yield 'publishing a draft' => [
            static fn (LayoutRevisionService $service) => $service->publish(self::LAYOUT_ID, self::DRAFT_ID, self::HEAD, Context::createDefaultContext()),
            ['draft', 'graph', 'tree', 'recordLive'],
        ];

        yield 'discarding a draft' => [
            static fn (LayoutRevisionService $service) => $service->discardDraft(self::LAYOUT_ID, self::DRAFT_ID, self::HEAD),
            ['draft', 'deleteDraft', 'graph'],
        ];
    }

    #[TestDox('invalidates the layout cache on publishing once the row lock transaction has committed')]
    public function testPublishingInvalidatesTheLayoutCacheAfterTheCommit(): void
    {
        $events = [];
        $cacheInvalidator = static::createStub(CacheInvalidator::class);
        $cacheInvalidator->method('invalidate')->willReturnCallback(static function (array $tags) use (&$events): void {
            $events[] = 'invalidate ' . implode(', ', $tags);
        });

        $this->service(static::createStub(AttributionReconciler::class), $this->observedRowLock($events), $this->store($events), $cacheInvalidator, $this->emptyRepository(), $this->passingSeeder(), $this->emptyStyleOptions())
            ->publish(self::LAYOUT_ID, self::DRAFT_ID, self::HEAD, Context::createDefaultContext());

        static::assertSame('commit', $events[\count($events) - 2]);
        static::assertSame('invalidate ' . ContentSection::MAIN->buildLayoutTag(self::LAYOUT_ID), $events[\count($events) - 1]);
    }

    #[TestDox('invalidates the layout cache of each written layout once the row-lock transaction has returned')]
    public function testWriteInvalidatesTheLayoutCacheAfterTheRowLockTransactionReturns(): void
    {
        $events = [];
        $rows = array_map(
            static fn (string $id): array => ['id' => $id, 'expectedHeadRevisionId' => self::LIVE, 'layout' => new StoredTree([]), 'fields' => []],
            ['first', 'second'],
        );

        $this->service(static::createStub(AttributionReconciler::class), $this->observedRowLock($events), $this->store($events), $this->observingCacheInvalidator($events), $this->emptyRepository(), $this->passingSeeder(), $this->emptyStyleOptions())
            ->write($rows, Context::createDefaultContext());

        static::assertSame('commit', $events[\count($events) - 2]);
        static::assertSame(
            'invalidate ' . ContentSection::MAIN->buildLayoutTag('first') . ', ' . ContentSection::MAIN->buildLayoutTag('second'),
            $events[\count($events) - 1],
        );
    }

    #[TestDox('invalidates the layout cache once the row-lock transaction has returned on an edit')]
    public function testEditInvalidatesTheLayoutCacheAfterTheRowLockTransactionReturns(): void
    {
        $events = [];

        $this->service(static::createStub(AttributionReconciler::class), $this->observedRowLock($events), $this->store($events), $this->observingCacheInvalidator($events), $this->emptyRepository(), $this->passingSeeder(), $this->emptyStyleOptions())
            ->edit(
                self::LAYOUT_ID,
                self::LIVE,
                static fn (): StoredTree => new StoredTree([]),
                false,
                Context::createDefaultContext(),
            );

        static::assertSame('commit', $events[\count($events) - 2]);
        static::assertSame('invalidate ' . ContentSection::MAIN->buildLayoutTag(self::LAYOUT_ID), $events[\count($events) - 1]);
    }

    #[TestDox('moves the live pointer before the DAL write on publishing, so a deadlock on the live index is still retried')]
    public function testPublishingMovesTheLivePointerBeforeTheDalWrite(): void
    {
        $events = [];

        $this->service(static::createStub(AttributionReconciler::class), $this->observedRowLock($events), $this->store($events), $this->quietCacheInvalidator(), $this->observedRepository($events), $this->passingSeeder(), $this->emptyStyleOptions())
            ->publish(self::LAYOUT_ID, self::DRAFT_ID, self::HEAD, Context::createDefaultContext());

        $update = array_search('update', $events, true);
        static::assertIsInt($update);
        static::assertContains('moveLivePointer', \array_slice($events, 0, $update));
    }

    #[TestDox('moves the live pointer once, before the DAL write, onto the predicted revision when the write boundary changes the published head')]
    public function testDivergentPublishMovesOntoThePredictedRevision(): void
    {
        $inserted = [];
        $reconciler = static::createStub(AttributionReconciler::class);
        $reconciler->method('reconcile')->willReturn([StoredElementBuilder::create('Sw:Block', 'seeded')->build()]);
        $events = [];

        $this->service($reconciler, $this->observedRowLock($events), $this->publishingStore(null, $events, $inserted), $this->quietCacheInvalidator(), $this->observedRepository($events), $this->passingSeeder(), $this->emptyStyleOptions())
            ->publish(self::LAYOUT_ID, self::DRAFT_ID, self::HEAD, Context::createDefaultContext());

        static::assertCount(1, $inserted);
        $predicted = $inserted[0]['revision'];
        static::assertSame(self::HEAD, $predicted->parent);
        static::assertSame(['seeded'], array_map(static fn (StoredElement $element): string => $element->id, $inserted[0]['tree']));
        static::assertSame([
            'enter',
            'insertRevision ' . $predicted->id,
            'moveLivePointer ' . $predicted->id . ' from ' . self::LIVE,
            'update',
            'recordLive ' . $predicted->id,
            'commit',
        ], $events);
    }

    #[TestDox('adopts a column that still differs from the predicted revision after the write, and records only it as published')]
    public function testMispredictedPublishAdoptsTheColumn(): void
    {
        $inserted = [];
        $events = [];

        $this->service(static::createStub(AttributionReconciler::class), $this->observedRowLock($events), $this->publishingStore('checksum', $events, $inserted), $this->quietCacheInvalidator(), $this->observedRepository($events), $this->passingSeeder(), $this->emptyStyleOptions())
            ->publish(self::LAYOUT_ID, self::DRAFT_ID, self::HEAD, Context::createDefaultContext());

        $adopted = Uuid::fromStringToHex('content-layout-revision:' . self::LAYOUT_ID . ':checksum');
        static::assertSame([], $inserted);
        static::assertSame([
            'enter',
            'moveLivePointer ' . self::HEAD . ' from ' . self::LIVE,
            'update',
            'adoptLayoutColumn ' . $adopted . ' onto ' . self::HEAD,
            'moveLivePointer ' . $adopted . ' from ' . self::HEAD,
            'recordLive ' . $adopted,
            'commit',
        ], $events);
    }

    #[TestDox('propagates an internal write-boundary fault on a draft edit instead of reporting an invalid layout')]
    public function testAppendRevisionPropagatesAnInternalBoundaryFault(): void
    {
        $fault = ContentSystemException::bindingSpecificationCanonicalizationFailed('Sw:Block', 'unexpanded sugar');

        $this->expectExceptionObject($fault);

        $this->appendThroughBoundaryFailing($fault);
    }

    #[TestDox('propagates an internal write-boundary fault while predicting the published revision and moves no live pointer')]
    public function testPublishPropagatesAnInternalBoundaryFault(): void
    {
        $inserted = [];
        $fault = ContentSystemException::bindingSpecificationCanonicalizationFailed('Sw:Block', 'unexpanded sugar');
        $reconciler = static::createStub(AttributionReconciler::class);
        $reconciler->method('reconcile')->willThrowException($fault);
        $events = [];

        try {
            $this->service($reconciler, $this->observedRowLock($events), $this->publishingStore(null, $events, $inserted), $this->quietCacheInvalidator(), $this->observedRepository($events), $this->passingSeeder(), $this->emptyStyleOptions())
                ->publish(self::LAYOUT_ID, self::DRAFT_ID, self::HEAD, Context::createDefaultContext());
            static::fail('Expected the internal fault to propagate.');
        } catch (ContentSystemException $exception) {
            static::assertSame($fault, $exception);
        }

        static::assertSame(['enter'], $events);
    }

    #[TestDox('rejects a draft edit that repeats an element id as an invalid layout structure before any write-boundary pass runs')]
    public function testAppendRevisionRejectsADuplicateElementIdBeforeTheBoundaryPasses(): void
    {
        $reconciler = static::createStub(AttributionReconciler::class);
        $reconciler->method('reconcile')->willThrowException(ContentSystemException::invalidFieldValueType('layout', 'StoredElement', 'string'));
        $seeder = $this->createMock(LayoutDefaultSeeder::class);
        $seeder->expects($this->never())->method('seed');
        $styleOptions = $this->createMock(AbstractContentSystemStyleOptionRegistry::class);
        $styleOptions->expects($this->never())->method('all');
        $events = [];

        try {
            $this->service($reconciler, $this->observedRowLock($events), $this->store($events), $this->quietCacheInvalidator(), $this->emptyRepository(), $seeder, $styleOptions)->appendRevision(
                self::LAYOUT_ID,
                self::DRAFT_ID,
                self::HEAD,
                static fn (): StoredTree => new StoredTree([
                    StoredElementBuilder::create('Sw:Block', 'twin')->build(),
                    StoredElementBuilder::create('Sw:Block', 'twin')->build(),
                ]),
                Context::createDefaultContext(),
            );
            static::fail('Expected the repeated element id to be rejected.');
        } catch (WriteConstraintViolationException $exception) {
            static::assertSame(ContentSystemException::INVALID_LAYOUT_STRUCTURE, $exception->getViolations()->get(0)->getCode());
        }
    }

    #[TestDox('rejects a client defect the write boundary finds on a draft edit as an invalid layout write')]
    public function testAppendRevisionRejectsABoundaryClientDefect(): void
    {
        $defect = ContentSystemException::invalidFieldValueType('layout', 'StoredElement', 'string');

        try {
            $this->appendThroughBoundaryFailing($defect);
            static::fail('Expected the client defect to be rejected as a layout write.');
        } catch (WriteConstraintViolationException $exception) {
            static::assertSame(ContentSystemException::INVALID_FIELD_VALUE_TYPE, $exception->getViolations()->get(0)->getCode());
        }
    }

    #[DataProvider('rowRejectionProvider')]
    #[TestDox('points a DAL rejection of a later row of a write at that row: $_dataName')]
    public function testWritePointsADalRejectionAtItsRow(WriteConstraintViolationException $rejection, string $rejectedId, string $expectedPointer): void
    {
        $original = iterator_to_array($rejection->getErrors(), false);
        $events = [];
        $rowLock = static::createStub(LayoutRowLock::class);
        $rowLock->method('runAll')->willReturnCallback(static fn (array $layoutIds, \Closure $operation): mixed => $operation(array_fill_keys($layoutIds, true)));
        $repository = static::createStub(EntityRepository::class);
        $repository->method('update')->willReturnCallback(static function (array $rows) use ($rejection, $rejectedId): EntityWrittenContainerEvent {
            if ($rows[0]['id'] === $rejectedId) {
                throw (new WriteException())->add($rejection);
            }

            return EntityWrittenContainerEvent::createWithWrittenEvents([], Context::createDefaultContext(), []);
        });
        $rows = array_map(
            static fn (string $id): array => ['id' => $id, 'expectedHeadRevisionId' => self::LIVE, 'layout' => new StoredTree([]), 'fields' => []],
            ['first', 'second', 'third'],
        );

        try {
            $this->service(static::createStub(AttributionReconciler::class), $rowLock, $this->store($events), $this->quietCacheInvalidator(), $repository, $this->passingSeeder(), $this->emptyStyleOptions())
                ->write($rows, Context::createDefaultContext());
            static::fail('Expected the DAL rejection to propagate.');
        } catch (WriteException $exception) {
            $pointed = $exception->getExceptions();
        }

        static::assertCount(1, $pointed);
        static::assertInstanceOf(WriteConstraintViolationException::class, $pointed[0]);
        static::assertSame(
            array_map(static fn (array $error): array => [...$error, 'source' => ['pointer' => $expectedPointer]], $original),
            iterator_to_array($pointed[0]->getErrors(), false),
        );
    }

    /**
     * @return iterable<string, array{WriteConstraintViolationException, string, string}>
     */
    public static function rowRejectionProvider(): iterable
    {
        $violations = static fn (): ConstraintViolationList => new ConstraintViolationList([new ConstraintViolation('missing', 'missing {{ field }}', ['{{ field }}' => 'name'], null, '/name', null, null, 'name-missing')]);
        $immutable = new ConstraintViolationList([new ConstraintViolation('immutable', 'immutable {{ field }}', ['field' => 'root_source'], 'category', 'root_source', 'product', null, 'root-source-immutable')]);

        yield 'a violation of the row' => [new WriteConstraintViolationException($violations(), '/0'), 'second', '/1/name'];
        yield 'a violation inside the row' => [new WriteConstraintViolationException($violations(), '/0/categoryContentLayouts/0'), 'second', '/1/categoryContentLayouts/0/name'];
        yield 'a violation of the third row' => [new WriteConstraintViolationException($violations(), '/0'), 'third', '/2/name'];
        yield 'an immutable field violation without a write path or a leading slash' => [new WriteConstraintViolationException($immutable), 'second', '/1/root_source'];
    }

    #[TestDox('passes a rejection of a row that carries no pointer through the write unchanged')]
    public function testWritePassesANonConstraintRejectionThroughUnchanged(): void
    {
        $events = [];
        $rejection = new WriteTypeIntendException(new ContentLayoutDefinition(), 'logged', 'written');
        $rowLock = static::createStub(LayoutRowLock::class);
        $rowLock->method('runAll')->willReturnCallback(static fn (array $layoutIds, \Closure $operation): mixed => $operation(array_fill_keys($layoutIds, true)));
        $repository = static::createStub(EntityRepository::class);
        $repository->method('update')->willThrowException((new WriteException())->add($rejection));
        $rows = [
            ['id' => 'first', 'expectedHeadRevisionId' => self::LIVE, 'layout' => new StoredTree([]), 'fields' => []],
        ];

        try {
            $this->service(static::createStub(AttributionReconciler::class), $rowLock, $this->store($events), $this->quietCacheInvalidator(), $repository, $this->passingSeeder(), $this->emptyStyleOptions())
                ->write($rows, Context::createDefaultContext());
            static::fail('Expected the DAL rejection to propagate.');
        } catch (WriteException $exception) {
            $pointed = $exception->getExceptions();
        }

        static::assertSame([$rejection], $pointed);
    }

    private function appendThroughBoundaryFailing(ContentSystemException $failure): void
    {
        $reconciler = static::createStub(AttributionReconciler::class);
        $reconciler->method('reconcile')->willThrowException($failure);

        $rowLock = static::createStub(LayoutRowLock::class);
        $rowLock->method('run')->willReturnCallback(static fn (string $layoutId, \Closure $operation): mixed => $operation());
        $events = [];

        $this->service($reconciler, $rowLock, $this->store($events), $this->quietCacheInvalidator(), $this->emptyRepository(), $this->passingSeeder(), $this->emptyStyleOptions())->appendRevision(
            self::LAYOUT_ID,
            self::DRAFT_ID,
            self::HEAD,
            static fn (): StoredTree => new StoredTree([StoredElementBuilder::create('Sw:Block', 'el')->build()]),
            Context::createDefaultContext(),
        );
    }

    /**
     * @param list<string> $events
     */
    private function observedRowLock(array &$events): LayoutRowLock
    {
        $rowLock = static::createStub(LayoutRowLock::class);
        $rowLock->method('run')->willReturnCallback(static function (string $layoutId, \Closure $operation) use (&$events): mixed {
            $events[] = 'enter';
            $result = $operation();
            $events[] = 'commit';

            return $result;
        });
        $rowLock->method('runAll')->willReturnCallback(static function (array $layoutIds, \Closure $operation) use (&$events): mixed {
            $events[] = 'enter';
            $result = $operation(array_fill_keys($layoutIds, true));
            $events[] = 'commit';

            return $result;
        });

        return $rowLock;
    }

    /**
     * @param list<string> $events
     *
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function observedRepository(array &$events): EntityRepository
    {
        $repository = static::createStub(EntityRepository::class);
        $repository->method('update')->willReturnCallback(static function () use (&$events): EntityWrittenContainerEvent {
            $events[] = 'update';

            return EntityWrittenContainerEvent::createWithWrittenEvents([], Context::createDefaultContext(), []);
        });

        return $repository;
    }

    /**
     * A draft whose empty head is not live yet, with the column after the DAL write diverging by `$checksum`. Records
     * every write to the revision graph that publishing makes, except compaction's.
     *
     * @param list<string> $events
     * @param list<array{revision: LayoutRevision, tree: list<StoredElement>}> $inserted
     */
    private function publishingStore(?string $checksum, array &$events, array &$inserted): LayoutRevisionStore
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00');

        $store = static::createStub(LayoutRevisionStore::class);
        $store->method('publication')->willReturn(['revisionId' => self::LIVE, 'current' => true, 'writtenAt' => $now, 'checksum' => '']);
        $store->method('draft')->willReturn(new LayoutDraft(self::DRAFT_ID, 'Draft', self::LIVE, self::HEAD, self::LIVE, 0, $now, null, $now));
        $store->method('tree')->willReturn([]);
        $store->method('divergentLayoutChecksum')->willReturn($checksum);
        $store->method('graph')->willReturn(new RevisionGraph([self::LIVE => new LayoutRevision(self::LIVE, null, $now, null)], [], self::LIVE));
        $store->method('insertRevision')->willReturnCallback(static function (string $layoutId, LayoutRevision $revision, array $tree) use (&$events, &$inserted): void {
            $events[] = 'insertRevision ' . $revision->id;
            $inserted[] = ['revision' => $revision, 'tree' => $tree];
        });
        $store->method('adoptLayoutColumn')->willReturnCallback(static function (string $layoutId, string $revisionId, ?string $parentId) use (&$events): void {
            $events[] = 'adoptLayoutColumn ' . $revisionId . ' onto ' . $parentId;
        });
        $store->method('moveLivePointer')->willReturnCallback(static function (string $layoutId, string $revisionId, ?string $previous) use (&$events): void {
            $events[] = 'moveLivePointer ' . $revisionId . ' from ' . $previous;
        });
        $store->method('recordLive')->willReturnCallback(static function (string $layoutId, string $revisionId) use (&$events): void {
            $events[] = 'recordLive ' . $revisionId;
        });

        return $store;
    }

    /**
     * Records the reads of the live state, the draft, its tree and the graph, and every write to the revision graph.
     *
     * @param list<string> $events
     */
    private function store(array &$events): LayoutRevisionStore
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00');
        $record = static function (string $event) use (&$events): void {
            $events[] = $event;
        };

        $store = static::createStub(LayoutRevisionStore::class);
        $store->method('publication')->willReturnCallback(static function () use ($record, $now): array {
            $record('publication');

            return ['revisionId' => self::LIVE, 'current' => true, 'writtenAt' => $now, 'checksum' => ''];
        });
        $store->method('draft')->willReturnCallback(static function () use ($record, $now): LayoutDraft {
            $record('draft');

            return new LayoutDraft(self::DRAFT_ID, 'Draft', self::LIVE, self::HEAD, self::LIVE, 0, $now, null, $now);
        });
        $store->method('tree')->willReturnCallback(static function () use ($record): array {
            $record('tree');

            return [];
        });
        $store->method('graph')->willReturnCallback(static function () use ($record, $now): RevisionGraph {
            $record('graph');

            return new RevisionGraph([
                self::LIVE => new LayoutRevision(self::LIVE, null, $now, null),
                self::HEAD => new LayoutRevision(self::HEAD, self::LIVE, $now, null),
            ], [], self::LIVE);
        });

        foreach (['saveDraft', 'insertRevision', 'deleteDraft', 'adoptLayoutColumn', 'moveLivePointer', 'recordLive', 'reparent', 'deleteRevisions'] as $write) {
            $store->method($write)->willReturnCallback(static fn () => $record($write));
        }

        return $store;
    }

    private function passingSeeder(): LayoutDefaultSeeder
    {
        $seeder = static::createStub(LayoutDefaultSeeder::class);
        $seeder->method('seed')->willReturnArgument(0);

        return $seeder;
    }

    private function emptyStyleOptions(): AbstractContentSystemStyleOptionRegistry
    {
        $styleOptions = static::createStub(AbstractContentSystemStyleOptionRegistry::class);
        $styleOptions->method('all')->willReturn([]);

        return $styleOptions;
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function emptyRepository(): EntityRepository
    {
        return StaticEntityRepository::of(ContentLayoutCollection::class, [], new ContentLayoutDefinition());
    }

    private function quietCacheInvalidator(): CacheInvalidator
    {
        return static::createStub(CacheInvalidator::class);
    }

    /**
     * @param list<string> $events
     */
    private function observingCacheInvalidator(array &$events): CacheInvalidator
    {
        $cacheInvalidator = static::createStub(CacheInvalidator::class);
        $cacheInvalidator->method('invalidate')->willReturnCallback(static function (array $tags) use (&$events): void {
            $events[] = 'invalidate ' . implode(', ', $tags);
        });

        return $cacheInvalidator;
    }

    /**
     * @param EntityRepository<ContentLayoutCollection> $repository
     */
    private function service(
        AttributionReconciler $reconciler,
        LayoutRowLock $rowLock,
        LayoutRevisionStore $store,
        CacheInvalidator $cacheInvalidator,
        EntityRepository $repository,
        LayoutDefaultSeeder $seeder,
        AbstractContentSystemStyleOptionRegistry $styleOptions,
    ): LayoutRevisionService {
        $configProvider = static::createStub(DataLoaderConfigSerializerProvider::class);

        $gate = static::createStub(LayoutGate::class);
        $gate->method('wellFormedness')->willReturn(new DiagnosticsReport([]));

        return new LayoutRevisionService(
            $rowLock,
            $store,
            new LayoutAdmission(
                $codec = new StoredTreeCodec(new StoredElementCodec($configProvider)),
                new LayoutWriteBoundary(
                    $seeder,
                    new StoredTreeStyleNormalizer(new ElementStyleNormalizer($styleOptions, new BoxSpacingNormalizer())),
                    $reconciler,
                    new ViolationConstraintMapper(),
                ),
                new StoredTreeConstraints($styleOptions, new StyleOptionConstraintDeriver()),
                static::createStub(ValidatorInterface::class),
                $gate,
                new ViolationConstraintMapper(),
            ),
            $codec,
            $repository,
            new MockClock(),
            $cacheInvalidator,
        );
    }
}
