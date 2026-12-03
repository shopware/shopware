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
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\Test\Stub\ContentSystem\StoredElementBuilder;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\MockClock;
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

    #[TestDox('an internal fault of the write boundary on a draft edit propagates instead of being reported as an invalid layout')]
    public function testAppendRevisionPropagatesAnInternalBoundaryFault(): void
    {
        $fault = ContentSystemException::bindingSpecificationCanonicalizationFailed('Sw:Block', 'unexpanded sugar');

        $this->expectExceptionObject($fault);

        $this->appendThroughBoundaryFailing($fault);
    }

    #[TestDox('a draft edit repeating an element id is rejected as an invalid layout structure before the write boundary rebuilds it')]
    public function testAppendRevisionRejectsADuplicateElementIdBeforeTheBoundaryPasses(): void
    {
        $reconciler = static::createStub(AttributionReconciler::class);
        $reconciler->method('reconcile')->willThrowException(ContentSystemException::invalidFieldValueType('layout', 'StoredElement', 'string'));
        $events = [];

        try {
            $this->service($reconciler, $this->observedRowLock($events), $this->store($events))->appendRevision(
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

    #[TestDox('a client defect the write boundary finds on a draft edit is rejected as an invalid layout write')]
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

    /**
     * @param \Closure(LayoutRevisionService): mixed $operation
     */
    #[DataProvider('graphOperations')]
    #[TestDox('$_dataName reads the live state and writes the revision graph only inside the layout row lock')]
    public function testRunsInsideTheRowLock(\Closure $operation, string $write): void
    {
        $events = [];

        $operation($this->service(static::createStub(AttributionReconciler::class), $this->observedRowLock($events), $this->store($events)));

        static::assertSame('enter', array_shift($events));
        static::assertSame('publication', array_shift($events));
        static::assertSame('commit', array_pop($events));
        static::assertContains($write, $events);
        static::assertNotContains('enter', $events);
        static::assertNotContains('commit', $events);
    }

    #[TestDox('publishing invalidates the layout cache once the row lock transaction has committed')]
    public function testPublishingInvalidatesTheLayoutCacheAfterTheCommit(): void
    {
        $events = [];
        $cacheInvalidator = static::createStub(CacheInvalidator::class);
        $cacheInvalidator->method('invalidate')->willReturnCallback(static function (array $tags) use (&$events): void {
            $events[] = 'invalidate ' . implode(', ', $tags);
        });

        $this->service(static::createStub(AttributionReconciler::class), $this->observedRowLock($events), $this->store($events), $cacheInvalidator)
            ->publish(self::LAYOUT_ID, self::DRAFT_ID, self::HEAD, Context::createDefaultContext());

        static::assertSame('commit', $events[\count($events) - 2]);
        static::assertSame('invalidate ' . ContentSection::MAIN->buildLayoutTag(self::LAYOUT_ID), $events[\count($events) - 1]);
    }

    #[TestDox('publishing moves the live pointer before the DAL write, so a deadlock on the live index is still retried')]
    public function testPublishingMovesTheLivePointerBeforeTheDalWrite(): void
    {
        $events = [];

        $this->service(static::createStub(AttributionReconciler::class), $this->observedRowLock($events), $this->store($events), null, $this->observedRepository($events))
            ->publish(self::LAYOUT_ID, self::DRAFT_ID, self::HEAD, Context::createDefaultContext());

        $update = array_search('update', $events, true);
        static::assertIsInt($update);
        static::assertContains('moveLivePointer', \array_slice($events, 0, $update));
    }

    #[TestDox('a publish whose head the write boundary changes moves the live pointer once, before the DAL write, onto the predicted revision')]
    public function testDivergentPublishMovesOntoThePredictedRevision(): void
    {
        $moves = [];
        $recorded = [];
        $inserted = [];
        $reconciler = static::createStub(AttributionReconciler::class);
        $reconciler->method('reconcile')->willReturn([StoredElementBuilder::create('Sw:Block', 'seeded')->build()]);
        $events = [];

        $this->service($reconciler, $this->observedRowLock($events), $this->publishingStore(null, $moves, $recorded, $inserted))
            ->publish(self::LAYOUT_ID, self::DRAFT_ID, self::HEAD, Context::createDefaultContext());

        static::assertCount(1, $inserted);
        $predicted = $inserted[0]['revision'];
        static::assertSame(self::HEAD, $predicted->parent);
        static::assertSame(['seeded'], array_map(static fn (StoredElement $element): string => $element->id, $inserted[0]['tree']));
        static::assertSame([[$predicted->id, self::LIVE]], $moves);
        static::assertSame([$predicted->id], $recorded);
    }

    #[TestDox('an internal fault of the write boundary while predicting the published revision propagates and moves no live pointer')]
    public function testPublishPropagatesAnInternalBoundaryFault(): void
    {
        $moves = [];
        $recorded = [];
        $inserted = [];
        $fault = ContentSystemException::bindingSpecificationCanonicalizationFailed('Sw:Block', 'unexpanded sugar');
        $reconciler = static::createStub(AttributionReconciler::class);
        $reconciler->method('reconcile')->willThrowException($fault);
        $events = [];

        try {
            $this->service($reconciler, $this->observedRowLock($events), $this->publishingStore(null, $moves, $recorded, $inserted))
                ->publish(self::LAYOUT_ID, self::DRAFT_ID, self::HEAD, Context::createDefaultContext());
            static::fail('Expected the internal fault to propagate.');
        } catch (ContentSystemException $exception) {
            static::assertSame($fault, $exception);
        }

        static::assertSame([], $moves);
        static::assertSame([], $inserted);
    }

    #[TestDox('a column that still differs from the predicted revision after the write is adopted, and only it is recorded as published')]
    public function testMispredictedPublishAdoptsTheColumn(): void
    {
        $moves = [];
        $recorded = [];
        $inserted = [];
        $events = [];

        $this->service(static::createStub(AttributionReconciler::class), $this->observedRowLock($events), $this->publishingStore('checksum', $moves, $recorded, $inserted))
            ->publish(self::LAYOUT_ID, self::DRAFT_ID, self::HEAD, Context::createDefaultContext());

        $adopted = Uuid::fromStringToHex('content-layout-revision:' . self::LAYOUT_ID . ':checksum');
        static::assertSame([], $inserted);
        static::assertSame([[self::HEAD, self::LIVE], [$adopted, self::HEAD]], $moves);
        static::assertSame([$adopted], $recorded);
    }

    public static function graphOperations(): \Generator
    {
        yield 'creating a draft' => [
            static fn (LayoutRevisionService $service): LayoutDraft => $service->createDraft(self::LAYOUT_ID, Context::createDefaultContext()),
            'saveDraft',
        ];

        yield 'editing a draft' => [
            static fn (LayoutRevisionService $service): array => $service->appendRevision(
                self::LAYOUT_ID,
                self::DRAFT_ID,
                self::HEAD,
                static fn (): StoredTree => new StoredTree([StoredElementBuilder::create('Sw:Block', 'el')->build()]),
                Context::createDefaultContext(),
            ),
            'insertRevision',
        ];

        yield 'publishing a draft' => [
            static fn (LayoutRevisionService $service) => $service->publish(self::LAYOUT_ID, self::DRAFT_ID, self::HEAD, Context::createDefaultContext()),
            'recordLive',
        ];

        yield 'discarding a draft' => [
            static fn (LayoutRevisionService $service) => $service->discardDraft(self::LAYOUT_ID, self::DRAFT_ID, self::HEAD),
            'deleteDraft',
        ];
    }

    private function appendThroughBoundaryFailing(ContentSystemException $failure): void
    {
        $reconciler = static::createStub(AttributionReconciler::class);
        $reconciler->method('reconcile')->willThrowException($failure);

        $rowLock = static::createStub(LayoutRowLock::class);
        $rowLock->method('run')->willReturnCallback(static fn (string $layoutId, \Closure $operation): mixed => $operation());
        $events = [];

        $this->service($reconciler, $rowLock, $this->store($events))->appendRevision(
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
     * A draft whose empty head is not live yet, with the column after the DAL write diverging by `$checksum`.
     *
     * @param list<array{0: string, 1: ?string}> $moves
     * @param list<string> $recorded
     * @param list<array{revision: LayoutRevision, tree: list<StoredElement>}> $inserted
     */
    private function publishingStore(?string $checksum, array &$moves, array &$recorded, array &$inserted): LayoutRevisionStore
    {
        $now = new \DateTimeImmutable();

        $store = static::createStub(LayoutRevisionStore::class);
        $store->method('publication')->willReturn(['revisionId' => self::LIVE, 'current' => true, 'writtenAt' => $now, 'checksum' => '']);
        $store->method('draft')->willReturn(new LayoutDraft(self::DRAFT_ID, 'Draft', self::LIVE, self::HEAD, self::LIVE, 0, $now, null, $now));
        $store->method('tree')->willReturn([]);
        $store->method('divergentLayoutChecksum')->willReturn($checksum);
        $store->method('graph')->willReturn(new RevisionGraph([self::LIVE => new LayoutRevision(self::LIVE, null, $now, null)], [], self::LIVE));
        $store->method('insertRevision')->willReturnCallback(static function (string $layoutId, LayoutRevision $revision, array $tree) use (&$inserted): void {
            $inserted[] = ['revision' => $revision, 'tree' => $tree];
        });
        $store->method('moveLivePointer')->willReturnCallback(static function (string $layoutId, string $revisionId, ?string $previous) use (&$moves): void {
            $moves[] = [$revisionId, $previous];
        });
        $store->method('recordLive')->willReturnCallback(static function (string $layoutId, string $revisionId) use (&$recorded): void {
            $recorded[] = $revisionId;
        });

        return $store;
    }

    /**
     * Records the read of the live state and every write to the revision graph.
     *
     * @param list<string> $events
     */
    private function store(array &$events): LayoutRevisionStore
    {
        $now = new \DateTimeImmutable();
        $record = static function (string $event) use (&$events): void {
            $events[] = $event;
        };

        $store = static::createStub(LayoutRevisionStore::class);
        $store->method('publication')->willReturnCallback(static function () use ($record, $now): array {
            $record('publication');

            return ['revisionId' => self::LIVE, 'current' => true, 'writtenAt' => $now, 'checksum' => ''];
        });
        $store->method('draft')->willReturn(new LayoutDraft(self::DRAFT_ID, 'Draft', self::LIVE, self::HEAD, self::LIVE, 0, $now, null, $now));
        $store->method('tree')->willReturn([]);
        $store->method('graph')->willReturn(new RevisionGraph([
            self::LIVE => new LayoutRevision(self::LIVE, null, $now, null),
            self::HEAD => new LayoutRevision(self::HEAD, self::LIVE, $now, null),
        ], [], self::LIVE));

        foreach (['saveDraft', 'insertRevision', 'deleteDraft', 'adoptLayoutColumn', 'moveLivePointer', 'recordLive', 'reparent', 'deleteRevisions'] as $write) {
            $store->method($write)->willReturnCallback(static fn () => $record($write));
        }

        return $store;
    }

    /**
     * @param EntityRepository<ContentLayoutCollection>|null $repository
     */
    private function service(AttributionReconciler $reconciler, LayoutRowLock $rowLock, LayoutRevisionStore $store, ?CacheInvalidator $cacheInvalidator = null, ?EntityRepository $repository = null): LayoutRevisionService
    {
        $seeder = static::createStub(LayoutDefaultSeeder::class);
        $seeder->method('seed')->willReturnArgument(0);

        $styleOptions = static::createStub(AbstractContentSystemStyleOptionRegistry::class);
        $styleOptions->method('all')->willReturn([]);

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
            $repository ?? StaticEntityRepository::of(ContentLayoutCollection::class, [], new ContentLayoutDefinition()),
            new MockClock(),
            $cacheInvalidator ?? static::createStub(CacheInvalidator::class),
        );
    }
}
