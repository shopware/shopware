<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Revision;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutDraft;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevision;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionStore;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\RevisionGraph;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestUser;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Assert\WriteViolations;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * @internal
 */
#[Package('framework')]
class LayoutRevisionServiceTest extends TestCase
{
    use ClockSensitiveTrait;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private LayoutRevisionService $service;

    private Context $context;

    protected function setUp(): void
    {
        $this->service = static::getContainer()->get(LayoutRevisionService::class);
        $this->context = Context::createDefaultContext();
    }

    #[TestDox('records the admin user who created a draft')]
    public function testRecordsTheAdminUserWhoCreatedADraft(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $this->adoptLiveRevision($layoutId);
        $creator = $this->createUser();

        $draft = $this->service->createDraft($layoutId, $this->asUser($creator));

        static::assertSame($creator, $draft->createdBy);
        static::assertSame($creator, $this->service->listDrafts($layoutId)[0]->createdBy);
    }

    #[TestDox('records on a revision the admin user whose draft first published it, including a restore')]
    public function testRecordsTheAdminUserWhoPublishedARevision(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $initial = $this->adoptLiveRevision($layoutId);
        $publisher = $this->createUser();
        $draft = $this->service->createDraft($layoutId, $this->context);

        $saved = $this->save($layoutId, $draft->id, ['draft'], $draft->head);
        $this->service->publish($layoutId, $draft->id, $saved['draft']->head, $this->asUser($publisher));

        $adopted = $this->graph($layoutId)->revisions[$initial] ?? null;
        static::assertNotNull($adopted);
        static::assertNull($adopted->publishedBy);

        $restorer = $this->createUser();
        $restore = $this->service->createDraft($layoutId, $this->context, fromRevisionId: $initial);
        $this->service->publish($layoutId, $restore->id, $restore->head, $this->asUser($restorer));

        $history = $this->graph($layoutId);
        static::assertSame($publisher, ($history->revisions[$saved['revision']->id] ?? null)?->publishedBy);
        static::assertSame($restorer, ($history->revisions[$initial] ?? null)?->publishedBy);
    }

    #[TestDox('keeps the drafts and revisions of a deleted admin user and forgets who created and published them')]
    public function testDeletingTheUserClearsTheAuthorship(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $user = $this->createUser();
        $draft = $this->service->createDraft($layoutId, $this->asUser($user));
        $saved = $this->save($layoutId, $draft->id, ['draft'], $draft->head, $this->asUser($user));
        $kept = $this->service->createDraft($layoutId, $this->asUser($user));
        $this->service->publish($layoutId, $draft->id, $saved['draft']->head, $this->asUser($user));
        static::assertSame($user, $this->service->listDrafts($layoutId)[0]->createdBy);
        $authored = $this->graph($layoutId)->revisions[$saved['revision']->id] ?? null;
        static::assertNotNull($authored);
        static::assertSame($user, $authored->createdBy);
        static::assertSame($user, $authored->publishedBy);

        static::getContainer()->get(Connection::class)->delete('user', ['id' => Uuid::fromHexToBytes($user)]);

        static::assertNull($this->service->listDrafts($layoutId)[0]->createdBy);
        static::assertSame($kept->id, $this->service->listDrafts($layoutId)[0]->id);
        $published = $this->graph($layoutId)->revisions[$saved['revision']->id] ?? null;
        static::assertNotNull($published);
        static::assertNull($published->createdBy);
        static::assertNull($published->publishedBy);
    }

    #[TestDox('dates the first adoption of the layout column from its last write, not from the layout creation')]
    public function testFirstAdoptionDatesTheColumnFromItsLastWrite(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `content_layout` SET `created_at` = :createdAt, `updated_at` = :updatedAt WHERE `id` = :id',
            ['createdAt' => '2025-01-01 00:00:00.000', 'updatedAt' => '2026-06-01 12:00:00.000', 'id' => Uuid::fromHexToBytes($layoutId)],
        );

        $adopted = $this->adoptLiveRevision($layoutId);
        $revision = $this->graph($layoutId)->revisions[$adopted] ?? null;

        static::assertNotNull($revision);
        static::assertSame('2026-06-01 12:00:00', $revision->createdAt->format('Y-m-d H:i:s'));
        static::assertNull($revision->publishedAt);
        static::assertSame('2026-06-01 12:00:00', $revision->lastLiveAt?->format('Y-m-d H:i:s'));
    }

    #[TestDox('adopts the layout column on the first write as the single live revision, however often it is written')]
    public function testFirstWriteAdoptsTheLayoutColumn(): void
    {
        $layoutId = $this->createLayout(['live-a']);

        $first = $this->adoptLiveRevision($layoutId);
        $second = $this->adoptLiveRevision($layoutId);

        $history = $this->graph($layoutId);
        static::assertSame($first, $second);
        static::assertSame($first, $history->live);
        static::assertCount(1, $history->revisions);
        $adopted = $history->revisions[$first] ?? null;
        static::assertNotNull($adopted);
        static::assertNotNull($adopted->lastLiveAt);
        static::assertNull($adopted->publishedAt);
    }

    #[TestDox('writes the head of a published draft to the layout column, moves the live pointer onto it and removes the draft')]
    public function testPublishingADraft(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $saved = $this->save($layoutId, $draft->id, ['draft-a', 'draft-b'], $draft->head);

        $this->service->publish($layoutId, $draft->id, $saved['draft']->head, $this->context);

        $history = $this->graph($layoutId);
        static::assertSame(['draft-a', 'draft-b'], $this->liveIds($layoutId));
        static::assertSame($saved['revision']->id, $history->live);
        static::assertCount(2, $history->revisions);
        static::assertSame([], $this->service->listDrafts($layoutId));
    }

    #[TestDox('rejects publishing a head the caller has not seen without writing and keeps the draft')]
    public function testPublishingAStaleHeadConflicts(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $this->save($layoutId, $draft->id, ['draft'], $draft->head);

        $this->assertFailsWith(
            ContentSystemException::LAYOUT_VERSION_CONFLICT,
            fn () => $this->service->publish($layoutId, $draft->id, $draft->head, $this->context),
        );
        static::assertSame(['live-a'], $this->liveIds($layoutId));
        static::assertCount(1, $this->service->listDrafts($layoutId));
    }

    /**
     * @param \Closure(self, string): void $moveLive
     * @param list<string> $expectedLive
     */
    #[DataProvider('liveMovedAfterOpeningProvider')]
    #[TestDox('rejects publishing a draft without writing once live moved after it was opened: $_dataName')]
    public function testPublishingAStaleDraftConflicts(\Closure $moveLive, array $expectedLive): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $saved = $this->save($layoutId, $draft->id, ['draft'], $draft->head);

        $moveLive($this, $layoutId);

        $this->assertFailsWith(
            ContentSystemException::LAYOUT_PUBLISH_CONFLICT,
            fn () => $this->service->publish($layoutId, $draft->id, $saved['draft']->head, $this->context),
        );
        static::assertSame($expectedLive, $this->liveIds($layoutId));
        static::assertCount(1, $this->service->listDrafts($layoutId));
    }

    /**
     * @return iterable<string, array{\Closure(self, string): void, list<string>}>
     */
    public static function liveMovedAfterOpeningProvider(): iterable
    {
        yield 'another draft went live' => [
            static function (self $test, string $layoutId): void {
                $other = $test->service->createDraft($layoutId, $test->context);
                $saved = $test->save($layoutId, $other->id, ['other'], $other->head);
                $test->service->publish($layoutId, $other->id, $saved['draft']->head, $test->context);
            },
            ['other'],
        ];
        yield 'a live write' => [
            static function (self $test, string $layoutId): void {
                $test->service->write([$test->writeRow($layoutId, $test->service->liveRevisionId($layoutId), ['live-b'])], $test->context);
            },
            ['live-b'],
        ];
    }

    #[TestDox('adopts a layout write that bypasses publishing as the live revision, dated at its adoption, so a draft opened before it cannot revert it')]
    public function testDirectLayoutWriteIsAdopted(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $initial = $this->adoptLiveRevision($layoutId);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $saved = $this->save($layoutId, $draft->id, ['draft'], $draft->head);

        $this->repository()->update([['id' => $layoutId, 'layout' => $this->tree(['direct'])]], $this->context);
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `content_layout` SET `updated_at` = :updatedAt WHERE `id` = :id',
            ['updatedAt' => '2025-01-01 00:00:00.000', 'id' => Uuid::fromHexToBytes($layoutId)],
        );
        static::mockTime(new \DateTimeImmutable('2026-06-01 12:00:00', new \DateTimeZone('UTC')));

        $adopted = $this->service->createDraft($layoutId, $this->context)->base;
        $revision = $this->graph($layoutId)->revisions[$adopted] ?? null;
        static::assertNotNull($revision);
        static::assertNotSame($initial, $adopted);
        static::assertSame($initial, $revision->parent);
        static::assertSame('2026-06-01 12:00:00', $revision->createdAt->format('Y-m-d H:i:s'));
        static::assertSame('2026-06-01 12:00:00', $revision->lastLiveAt?->format('Y-m-d H:i:s'));

        $this->assertFailsWith(
            ContentSystemException::LAYOUT_PUBLISH_CONFLICT,
            fn () => $this->service->publish($layoutId, $draft->id, $saved['draft']->head, $this->context),
        );
        static::assertSame(['direct'], $this->liveIds($layoutId));
        static::assertSame($adopted, $this->graph($layoutId)->live);
    }

    #[TestDox('adopts a write outside the revision graph that changes only the root associations, under a revision id that differs from the one of the unchanged row')]
    public function testARootAssociationsOnlyWriteIsAdopted(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $initial = $this->adoptLiveRevision($layoutId);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $saved = $this->save($layoutId, $draft->id, ['draft'], $draft->head);

        $this->repository()->update([['id' => $layoutId, 'rootAssociations' => ['media']]], $this->context);

        $derived = $this->service->liveRevisionId($layoutId);
        static::assertNotSame($initial, $derived, 'The revision id derived from the row covers the root associations, not only the tree.');
        $adopted = $this->service->createDraft($layoutId, $this->context)->base;
        static::assertSame($derived, $adopted);
        static::assertSame($initial, ($this->graph($layoutId)->revisions[$adopted] ?? null)?->parent);
        static::assertEquals(
            ['layout' => $this->liveLayout($layoutId), 'rootAssociations' => ['media']],
            static::getContainer()->get(LayoutRevisionStore::class)->tree($layoutId, $adopted),
        );

        $this->assertFailsWith(
            ContentSystemException::LAYOUT_PUBLISH_CONFLICT,
            fn () => $this->service->publish($layoutId, $draft->id, $saved['draft']->head, $this->context),
        );
        static::assertSame(['media'], $this->liveRootAssociations($layoutId));
    }

    #[TestDox('derives a draft revision from the head\'s root associations, stores the result on the appended revision only, and writes it to the layout on publish')]
    public function testADraftCarriesItsRootAssociationsToTheLayoutOnlyOnPublish(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $first = $this->save($layoutId, $draft->id, ['draft'], $draft->head, rootAssociations: ['media']);
        $seen = null;

        $second = $this->service->appendRevision(
            $layoutId,
            $draft->id,
            $first['draft']->head,
            function (array $head, array $rootAssociations) use (&$seen): StoredTree {
                $seen = $rootAssociations;

                return new StoredTree($head, null, [...$rootAssociations, 'tags']);
            },
            $this->context,
        );

        static::assertSame(['media'], $seen);
        static::assertSame(['media', 'tags'], $second['rootAssociations']);
        static::assertSame(['media', 'tags'], $this->service->getDraft($layoutId, $draft->id)['rootAssociations']);
        static::assertSame([], $this->liveRootAssociations($layoutId), 'A draft edit leaves the layout row unchanged.');

        $this->service->publish($layoutId, $draft->id, $second['draft']->head, $this->context);

        static::assertSame(['media', 'tags'], $this->liveRootAssociations($layoutId));
        static::assertSame($second['revision']->id, $this->graph($layoutId)->live);
    }

    #[TestDox('leaves the root associations of the layout unchanged when a draft that changed them is discarded')]
    public function testDiscardingADraftKeepsTheRootAssociationsOfTheLayout(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $saved = $this->save($layoutId, $draft->id, ['draft'], $draft->head, rootAssociations: ['media']);
        static::assertSame(['media'], $this->service->getDraft($layoutId, $draft->id)['rootAssociations']);

        $this->service->discardDraft($layoutId, $draft->id, $saved['draft']->head);

        static::assertSame([], $this->liveRootAssociations($layoutId));
    }

    #[TestDox('opens a draft with the root associations of the revision it is opened from, so a rollback restores that revision\'s list')]
    public function testARollbackRestoresTheRootAssociations(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $initial = $this->adoptLiveRevision($layoutId);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $saved = $this->save($layoutId, $draft->id, ['newer'], $draft->head, rootAssociations: ['media']);
        $this->service->publish($layoutId, $draft->id, $saved['draft']->head, $this->context);

        $fromLive = $this->service->createDraft($layoutId, $this->context);
        static::assertSame(['media'], $this->service->getDraft($layoutId, $fromLive->id)['rootAssociations']);

        $restore = $this->service->createDraft($layoutId, $this->context, fromRevisionId: $initial);
        static::assertSame([], $this->service->getDraft($layoutId, $restore->id)['rootAssociations']);
        $this->service->publish($layoutId, $restore->id, $restore->head, $this->context);

        static::assertSame([], $this->liveRootAssociations($layoutId));
        static::assertSame($initial, $this->graph($layoutId)->live);
    }

    #[TestDox('records the written tree as the live revision when a write replaces the live revision it names, and compacts the replaced one away since it was never published')]
    public function testWriteRecordsTheWrittenTreeAsTheNewLiveRevision(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $live = $this->service->liveRevisionId($layoutId);
        $writer = $this->createUser();

        $written = $this->service->write([$this->writeRow($layoutId, $live, ['written'])], $this->asUser($writer));

        static::assertSame(['written'], $this->liveIds($layoutId));
        $history = $this->graph($layoutId);
        static::assertSame([$layoutId => $history->live], $written);
        $revision = $history->revisions[$history->live] ?? null;
        static::assertNotNull($revision);
        static::assertNull($history->revisions[$live] ?? null);
        static::assertNull($revision->parent);
        static::assertSame($writer, $revision->createdBy);
        static::assertNull($revision->publishedAt);
        static::assertSame($history->live, $this->service->liveRevisionId($layoutId));
    }

    #[TestDox('reads the live revision of several layouts at once as each would read alone, and leaves out an id no layout has')]
    public function testLiveRevisionIdsMatchTheSingleRead(): void
    {
        $neverAdopted = $this->createLayout(['live-a']);
        $adopted = $this->createLayout(['live-b']);
        $this->adoptLiveRevision($adopted);
        $writtenPastTheGate = $this->createLayout(['live-c']);
        $this->adoptLiveRevision($writtenPastTheGate);
        $this->writeColumnPastTheWriteGate($writtenPastTheGate, $this->storedTree(['direct']));

        $liveRevisionIds = $this->service->liveRevisionIds([$neverAdopted, $adopted, $writtenPastTheGate, Uuid::randomHex()]);

        $expected = [
            $neverAdopted => $this->service->liveRevisionId($neverAdopted),
            $adopted => $this->service->liveRevisionId($adopted),
            $writtenPastTheGate => $this->service->liveRevisionId($writtenPastTheGate),
        ];
        ksort($expected);
        ksort($liveRevisionIds);
        static::assertSame($expected, $liveRevisionIds);
        static::assertNotSame($this->graph($writtenPastTheGate)->live, $liveRevisionIds[$writtenPastTheGate]);
    }

    #[TestDox('rejects a write naming a live revision that is no longer live and writes nothing')]
    public function testWriteWithAStaleLiveRevisionConflicts(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $stale = $this->service->liveRevisionId($layoutId);
        $first = $this->service->write([$this->writeRow($layoutId, $stale, ['first'])], $this->context)[$layoutId];
        $rowsBefore = $this->revisionRows($layoutId);

        $this->assertFailsWith(
            ContentSystemException::LAYOUT_VERSION_CONFLICT,
            fn (): array => $this->service->write([$this->writeRow($layoutId, $stale, ['second'])], $this->context),
        );
        static::assertSame(['first'], $this->liveIds($layoutId));
        static::assertSame($first, $this->service->liveRevisionId($layoutId));
        static::assertSame($rowsBefore, $this->revisionRows($layoutId));
    }

    #[TestDox('creates the layout and records its first revision on a write without a live revision')]
    public function testWriteWithoutALiveRevisionCreatesTheLayout(): void
    {
        $layoutId = Uuid::randomHex();

        $written = $this->service->write([$this->writeRow($layoutId, null, ['created'], ['name' => 'created', 'version' => '1.0.0', 'rootSource' => 'category'])], $this->context);

        static::assertSame(['created'], $this->liveIds($layoutId));
        static::assertSame([$layoutId => $this->graph($layoutId)->live], $written);
        static::assertNull(($this->graph($layoutId)->revisions[$written[$layoutId]] ?? null)?->parent);
    }

    #[TestDox('rejects a write without a live revision for an existing layout as a version conflict')]
    public function testWriteWithoutALiveRevisionForAnExistingLayoutConflicts(): void
    {
        $layoutId = $this->createLayout(['live-a']);

        $this->assertFailsWith(
            ContentSystemException::LAYOUT_VERSION_CONFLICT,
            fn (): array => $this->service->write([$this->writeRow($layoutId, null, ['again'])], $this->context),
        );
    }

    #[TestDox('commits a write of several layouts all or nothing')]
    public function testWriteOfSeveralLayoutsIsAtomic(): void
    {
        $first = $this->createLayout(['first']);
        $second = $this->createLayout(['second']);
        $stale = $this->service->liveRevisionId($second);
        $this->service->write([$this->writeRow($second, $stale, ['moved'])], $this->context);

        $this->assertFailsWith(
            ContentSystemException::LAYOUT_VERSION_CONFLICT,
            fn (): array => $this->service->write([
                $this->writeRow($first, $this->service->liveRevisionId($first), ['first-written']),
                $this->writeRow($second, $stale, ['second-written']),
            ], $this->context),
        );
        static::assertSame(['first'], $this->liveIds($first));
    }

    #[TestDox('names the column a system-scope write changed by the revision id the next write adopts it under')]
    public function testLiveRevisionIdNamesTheColumnBeforeItIsAdopted(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $this->adoptLiveRevision($layoutId);
        $this->writeColumnPastTheWriteGate($layoutId, $this->storedTree(['direct']));

        $expected = $this->service->liveRevisionId($layoutId);

        static::assertSame([], array_filter($this->service->publishedRevisions($layoutId), static fn (array $published): bool => $published['live']));
        static::assertSame($expected, $this->service->createDraft($layoutId, $this->context)->base);
        static::assertSame([$expected], array_values(array_map(
            static fn (array $published): string => $published['revision']->id,
            array_filter($this->service->publishedRevisions($layoutId), static fn (array $published): bool => $published['live']),
        )));
    }

    #[TestDox('publishes a head the write gate changes as the column holds it, so the next write adopts nothing')]
    public function testPublishingAHeadTheWriteGateChangesPublishesTheColumn(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $this->writeColumnPastTheWriteGate($layoutId, [new StoredElement('unseeded', TestElementTypeLoader::DEFAULTED_PRIMITIVE)]);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $publisher = $this->createUser();
        $headLastLive = ($this->graph($layoutId)->revisions[$draft->head] ?? null)?->lastLiveAt;

        $this->service->publish($layoutId, $draft->id, $draft->head, $this->asUser($publisher));

        $history = $this->graph($layoutId);
        $live = $history->revisions[$history->live] ?? null;
        static::assertNotNull($live);
        static::assertNotSame($draft->head, $live->id);
        static::assertSame($draft->head, $live->parent);
        static::assertSame($publisher, $live->publishedBy);
        static::assertEquals($headLastLive, ($history->revisions[$draft->head] ?? null)?->lastLiveAt);
        static::assertEquals(['layout' => $this->liveLayout($layoutId), 'rootAssociations' => []], static::getContainer()->get(LayoutRevisionStore::class)->tree($layoutId, $live->id));
        static::assertSame($live->id, $this->service->createDraft($layoutId, $this->context)->base);
    }

    #[TestDox('rolls the layout back by publishing a draft opened from an older revision, and moves the live pointer with it')]
    public function testDraftOpenedFromHistoryCanBePublished(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $initial = $this->adoptLiveRevision($layoutId);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $saved = $this->save($layoutId, $draft->id, ['newer'], $draft->head);
        $this->service->publish($layoutId, $draft->id, $saved['draft']->head, $this->context);

        $restore = $this->service->createDraft($layoutId, $this->context, fromRevisionId: $initial);
        $this->service->publish($layoutId, $restore->id, $restore->head, $this->context);

        $history = $this->graph($layoutId);
        static::assertSame(['live-a'], $this->liveIds($layoutId));
        static::assertSame($initial, $history->live);
        static::assertCount(2, $history->revisions);
    }

    #[TestDox('rejects publishing a draft opened before a rollback without writing, although the draft descends from the restored revision')]
    public function testPublishingADraftOpenedBeforeARollbackConflicts(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $initial = $this->adoptLiveRevision($layoutId);
        $edit = $this->service->createDraft($layoutId, $this->context);
        $editSaved = $this->save($layoutId, $edit->id, ['newer'], $edit->head);
        $this->service->publish($layoutId, $edit->id, $editSaved['draft']->head, $this->context);

        $stale = $this->service->createDraft($layoutId, $this->context);
        $staleSaved = $this->save($layoutId, $stale->id, ['newer', 'stale'], $stale->head);

        $restore = $this->service->createDraft($layoutId, $this->context, fromRevisionId: $initial);
        $this->service->publish($layoutId, $restore->id, $restore->head, $this->context);

        $this->assertFailsWith(
            ContentSystemException::LAYOUT_PUBLISH_CONFLICT,
            fn () => $this->service->publish($layoutId, $stale->id, $staleSaved['draft']->head, $this->context),
        );
        static::assertSame(['live-a'], $this->liveIds($layoutId));
        static::assertSame($initial, $this->graph($layoutId)->live);
        static::assertCount(1, $this->service->listDrafts($layoutId));
    }

    #[TestDox('rejects publishing a draft branched from an unpublished head once a rollback removed that head from live')]
    public function testADraftBranchedBeforeARollbackCannotRepublishWhatTheRollbackRemoved(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $initial = $this->adoptLiveRevision($layoutId);
        $edit = $this->service->createDraft($layoutId, $this->context);
        $editHead = $this->save($layoutId, $edit->id, ['removed'], $edit->head)['draft']->head;
        $branched = $this->service->createDraft($layoutId, $this->context, fromRevisionId: $editHead);

        $this->service->publish($layoutId, $edit->id, $editHead, $this->context);
        $rollback = $this->service->createDraft($layoutId, $this->context, fromRevisionId: $initial);
        $this->service->publish($layoutId, $rollback->id, $rollback->head, $this->context);

        static::assertSame($initial, $branched->liveAtOpen);
        $this->assertFailsWith(
            ContentSystemException::LAYOUT_PUBLISH_CONFLICT,
            fn () => $this->service->publish($layoutId, $branched->id, $branched->head, $this->context),
        );
        static::assertSame(['live-a'], $this->liveIds($layoutId));
        static::assertSame($initial, $this->graph($layoutId)->live);
    }

    #[TestDox('publishes a draft branched from another draft after that one, since live only moved forward into the branch')]
    public function testDraftBranchedFromAnotherDraftCanBePublishedAfterIt(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $first = $this->service->createDraft($layoutId, $this->context);
        $firstSaved = $this->save($layoutId, $first->id, ['first'], $first->head);

        $branched = $this->service->createDraft($layoutId, $this->context, fromRevisionId: $firstSaved['draft']->head);
        $branchedSaved = $this->save($layoutId, $branched->id, ['first', 'second'], $branched->head);

        $this->service->publish($layoutId, $first->id, $firstSaved['draft']->head, $this->context);
        $this->service->publish($layoutId, $branched->id, $branchedSaved['draft']->head, $this->context);

        static::assertSame(['first', 'second'], $this->liveIds($layoutId));
        static::assertSame($branchedSaved['revision']->id, $this->graph($layoutId)->live);
    }

    #[TestDox('rejects publishing a draft branched from another draft\'s head after that draft when the write gate changed the head on publishing it, since live then moved onto a revision the branch does not contain')]
    public function testDraftBranchedFromAHeadTheWriteGateChangesConflicts(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $first = $this->service->createDraft($layoutId, $this->context);
        $firstHead = $this->save($layoutId, $first->id, ['first'], $first->head)['draft']->head;
        $this->writeRevisionPastTheWriteGate($firstHead, [new StoredElement('unseeded', TestElementTypeLoader::DEFAULTED_PRIMITIVE)]);

        $branched = $this->service->createDraft($layoutId, $this->context, fromRevisionId: $firstHead);
        $branchedHead = $this->save($layoutId, $branched->id, ['first', 'second'], $branched->head)['draft']->head;

        $this->service->publish($layoutId, $first->id, $firstHead, $this->context);
        static::assertSame($firstHead, ($this->graph($layoutId)->revisions[$this->graph($layoutId)->live] ?? null)?->parent);

        $this->assertFailsWith(
            ContentSystemException::LAYOUT_PUBLISH_CONFLICT,
            fn () => $this->service->publish($layoutId, $branched->id, $branchedHead, $this->context),
        );
        static::assertSame(['unseeded'], $this->liveIds($layoutId));
        static::assertSame($branchedHead, $this->service->getDraft($layoutId, $branched->id)['draft']->head);
    }

    #[TestDox('deletes the head of a discarded draft and keeps the published revisions')]
    public function testDiscardingADraftDeletesItsRevisions(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $initial = $this->adoptLiveRevision($layoutId);
        $published = $this->service->createDraft($layoutId, $this->context);
        $publishedSaved = $this->save($layoutId, $published->id, ['published'], $published->head);
        $this->service->publish($layoutId, $published->id, $publishedSaved['draft']->head, $this->context);

        $draft = $this->service->createDraft($layoutId, $this->context);
        $first = $this->save($layoutId, $draft->id, ['one'], $draft->head);
        $second = $this->save($layoutId, $draft->id, ['two'], $first['draft']->head);

        static::assertCount(3, $this->graph($layoutId)->revisions);

        $this->service->discardDraft($layoutId, $draft->id, $second['draft']->head);

        $history = $this->graph($layoutId);
        static::assertCount(2, $history->revisions);
        static::assertNull($history->revisions[$second['revision']->id] ?? null);
        static::assertNotNull($history->revisions[$initial] ?? null);
        static::assertSame($publishedSaved['revision']->id, $history->live);
    }

    #[TestDox('keeps only the head of a draft, attached to the revision it started from')]
    public function testADraftKeepsOnlyItsHead(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $head = $draft->head;
        foreach (['one', 'two', 'three'] as $elementId) {
            $head = $this->save($layoutId, $draft->id, [$elementId], $head)['draft']->head;
        }

        $history = $this->graph($layoutId);
        static::assertCount(2, $history->revisions);
        static::assertSame($draft->base, ($history->revisions[$head] ?? null)?->parent);
    }

    #[TestDox('keeps the 20 most recently live revisions on publishing, so an older one can no longer be restored')]
    public function testPublishingKeepsTheLatestPublishedRevisions(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $initial = $this->adoptLiveRevision($layoutId);
        for ($i = 1; $i <= 20; ++$i) {
            $this->publishEdit($layoutId, ['edit-' . $i]);
        }

        $history = $this->graph($layoutId);
        static::assertCount(20, $history->revisions);
        static::assertNull($history->revisions[$initial] ?? null);
        $this->assertFailsWith(
            ContentSystemException::CONTENT_LAYOUT_REVISION_NOT_FOUND,
            fn (): LayoutDraft => $this->service->createDraft($layoutId, $this->context, fromRevisionId: $initial),
        );
    }

    #[TestDox('keeps the 20 most recently live publications on a live write, so a write that bypasses publishing pushes none of them out')]
    public function testALiveWriteKeepsTheLatestPublishedRevisions(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $this->publishEdit($layoutId, ['edit-1']);
        $oldestPublication = $this->graph($layoutId)->live;
        for ($i = 2; $i <= 20; ++$i) {
            $this->publishEdit($layoutId, ['edit-' . $i]);
        }

        $this->service->write([$this->writeRow($layoutId, $this->graph($layoutId)->live, ['written'])], $this->context);

        $history = $this->graph($layoutId);
        static::assertCount(21, $history->revisions);
        static::assertNotNull($history->revisions[$oldestPublication] ?? null);
    }

    #[TestDox('counts a revision restored by a rollback as recently live, so the publish after the rollback can be undone too')]
    public function testARollbackRenewsTheRestoredRevision(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $initial = $this->adoptLiveRevision($layoutId);
        for ($i = 1; $i <= 19; ++$i) {
            $this->publishEdit($layoutId, ['edit-' . $i]);
        }
        $rollback = $this->service->createDraft($layoutId, $this->context, fromRevisionId: $initial);
        $this->service->publish($layoutId, $rollback->id, $rollback->head, $this->context);

        $this->publishEdit($layoutId, ['after-rollback']);

        $restore = $this->service->createDraft($layoutId, $this->context, fromRevisionId: $initial);
        $this->service->publish($layoutId, $restore->id, $restore->head, $this->context);
        static::assertSame(['live-a'], $this->liveIds($layoutId));
    }

    #[TestDox('keeps the draft, the live pointer and the layout column when the write gate refuses the published draft')]
    public function testPublishingARefusedDraftKeepsTheDraft(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $initial = $this->adoptLiveRevision($layoutId);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $saved = $this->service->appendRevision(
            $layoutId,
            $draft->id,
            $draft->head,
            static fn (): StoredTree => new StoredTree([new StoredElement('unresolvable', TestElementTypeLoader::UNRESOLVABLE)], null, []),
            $this->context,
        );

        try {
            $this->service->publish($layoutId, $draft->id, $saved['draft']->head, $this->context);
            static::fail('Expected the write gate to refuse the unresolvable tree.');
        } catch (WriteException $exception) {
            static::assertStringContainsString('Required property "target" is not deterministically resolvable', $exception->getMessage());
        }

        static::assertSame($saved['draft']->head, $this->service->getDraft($layoutId, $draft->id)['draft']->head);
        static::assertSame($initial, $this->graph($layoutId)->live);
        static::assertSame(['live-a'], $this->liveIds($layoutId));
    }

    #[TestDox('lists the published revisions as rollback targets, most recently live first, without adopting a direct write')]
    public function testPublishedRevisionsListTheRollbackTargets(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $initial = $this->adoptLiveRevision($layoutId);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $saved = $this->save($layoutId, $draft->id, ['newer'], $draft->head);
        $this->service->publish($layoutId, $draft->id, $saved['draft']->head, $this->context);
        $rollback = $this->service->createDraft($layoutId, $this->context, fromRevisionId: $initial);
        $this->service->publish($layoutId, $rollback->id, $rollback->head, $this->context);
        $this->repository()->update([['id' => $layoutId, 'layout' => $this->tree(['direct'])]], $this->context);

        $published = $this->service->publishedRevisions($layoutId);

        static::assertSame([$initial, $saved['revision']->id], array_map(static fn (array $entry): string => $entry['revision']->id, $published));
        static::assertSame([false, false], array_column($published, 'live'), 'The column holds a write no revision records yet.');
        static::assertGreaterThan($published[1]['revision']->liveSequence, $published[0]['revision']->liveSequence);
    }

    #[TestDox('answers a layout not found for the published revisions of a layout that does not exist')]
    public function testPublishedRevisionsOfAnUnknownLayoutIsNotFound(): void
    {
        $this->assertFailsWith(ContentSystemException::CONTENT_LAYOUT_NOT_FOUND, fn (): array => $this->service->publishedRevisions(Uuid::randomHex()));
    }

    #[TestDox('lists no revision that was never live, such as the head of an open draft')]
    public function testPublishedRevisionsOmitAnUnpublishedDraftHead(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $initial = $this->adoptLiveRevision($layoutId);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $this->save($layoutId, $draft->id, ['unpublished'], $draft->head);

        $listed = array_map(static fn (array $entry): string => $entry['revision']->id, $this->service->publishedRevisions($layoutId));

        static::assertSame([$initial], $listed);
    }

    #[TestDox('lists revisions live within the same millisecond in the order they went live')]
    public function testPublishedRevisionsOrderAMillisecondTieByTheLiveSequence(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $initial = $this->adoptLiveRevision($layoutId);
        $this->publishEdit($layoutId, ['second']);
        $second = $this->graph($layoutId)->live;
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `content_layout_revision` SET `last_live_at` = :at WHERE `content_layout_id` = :id',
            ['at' => '2026-06-01 12:00:00.000', 'id' => Uuid::fromHexToBytes($layoutId)],
        );

        $listed = array_map(static fn (array $entry): string => $entry['revision']->id, $this->service->publishedRevisions($layoutId));

        static::assertSame([$second, $initial], $listed);
    }

    #[TestDox('keeps the revision live when a draft was opened beyond the published window, so publishing the draft still conflicts')]
    public function testAnOpenDraftKeepsItsLiveAtOpenRevision(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $initial = $this->adoptLiveRevision($layoutId);
        $this->publishEdit($layoutId, ['opened-at']);
        $openedAt = $this->graph($layoutId)->live;
        $stale = $this->service->createDraft($layoutId, $this->context, fromRevisionId: $initial);
        $staleSaved = $this->save($layoutId, $stale->id, ['stale'], $stale->head);
        for ($i = 1; $i <= 20; ++$i) {
            $this->publishEdit($layoutId, ['edit-' . $i]);
        }

        static::assertSame($openedAt, $stale->liveAtOpen);
        static::assertNotSame($stale->base, $stale->liveAtOpen);
        static::assertNotNull($this->graph($layoutId)->revisions[$openedAt] ?? null);
        $this->assertFailsWith(
            ContentSystemException::LAYOUT_PUBLISH_CONFLICT,
            fn () => $this->service->publish($layoutId, $stale->id, $staleSaved['draft']->head, $this->context),
        );
    }

    #[TestDox('answers a revision not found for opening a draft from a head another draft has moved past, since compaction deleted it')]
    public function testBranchingFromASupersededHeadIsNotFound(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $first = $this->save($layoutId, $draft->id, ['one'], $draft->head);
        $this->save($layoutId, $draft->id, ['two'], $first['draft']->head);

        $this->assertFailsWith(
            ContentSystemException::CONTENT_LAYOUT_REVISION_NOT_FOUND,
            fn (): LayoutDraft => $this->service->createDraft($layoutId, $this->context, fromRevisionId: $first['draft']->head),
        );
    }

    #[TestDox('lists and reads drafts without writing, so a layout write past publishing is adopted only by the next write')]
    public function testReadingDraftsDoesNotReconcile(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $this->repository()->update([['id' => $layoutId, 'layout' => $this->tree(['direct'])]], $this->context);
        $rowsBefore = $this->revisionRows($layoutId);

        static::assertSame([$draft->id], array_map(static fn (LayoutDraft $listed): string => $listed->id, $this->service->listDrafts($layoutId)));
        $read = $this->service->getDraft($layoutId, $draft->id);

        static::assertSame($draft->head, $read['draft']->head);
        static::assertSame(['live-a'], array_map(static fn (StoredElement $element): string => $element->id, $read['layout']));
        static::assertSame($rowsBefore, $this->revisionRows($layoutId));

        $this->service->createDraft($layoutId, $this->context);
        static::assertSame($rowsBefore + 1, $this->revisionRows($layoutId));
    }

    #[TestDox('answers a layout not found, not an empty answer, for listing or reading the drafts of a layout that does not exist')]
    public function testReadingDraftsOfAnUnknownLayoutIsNotFound(): void
    {
        $layoutId = Uuid::randomHex();

        $this->assertFailsWith(ContentSystemException::CONTENT_LAYOUT_NOT_FOUND, fn (): array => $this->service->listDrafts($layoutId));
        $this->assertFailsWith(ContentSystemException::CONTENT_LAYOUT_NOT_FOUND, fn (): array => $this->service->getDraft($layoutId, Uuid::randomHex()));
    }

    #[TestDox('answers a draft not found for reading a draft the layout does not have')]
    public function testReadingAnUnknownDraftIsNotFound(): void
    {
        $layoutId = $this->createLayout(['live-a']);

        $this->assertFailsWith(ContentSystemException::CONTENT_LAYOUT_DRAFT_NOT_FOUND, fn (): array => $this->service->getDraft($layoutId, Uuid::randomHex()));
    }

    #[TestDox('finds no draft of another layout through this layout, whether read, edited, published or discarded')]
    public function testAnotherLayoutsDraftIsNotFound(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $otherLayoutId = $this->createLayout(['live-b']);
        $otherDraft = $this->service->createDraft($otherLayoutId, $this->context);
        $otherHead = $this->save($otherLayoutId, $otherDraft->id, ['edited-b'], $otherDraft->head)['draft']->head;

        $this->assertFailsWith(ContentSystemException::CONTENT_LAYOUT_DRAFT_NOT_FOUND, fn (): array => $this->service->getDraft($layoutId, $otherDraft->id));
        $this->assertFailsWith(ContentSystemException::CONTENT_LAYOUT_DRAFT_NOT_FOUND, fn (): array => $this->save($layoutId, $otherDraft->id, ['taken-over'], $otherHead));
        $this->assertFailsWith(ContentSystemException::CONTENT_LAYOUT_DRAFT_NOT_FOUND, fn () => $this->service->publish($layoutId, $otherDraft->id, $otherHead, $this->context));
        $this->assertFailsWith(ContentSystemException::CONTENT_LAYOUT_DRAFT_NOT_FOUND, fn () => $this->service->discardDraft($layoutId, $otherDraft->id, $otherHead));

        static::assertSame(['live-a'], $this->liveIds($layoutId));
        static::assertSame($otherHead, $this->service->getDraft($otherLayoutId, $otherDraft->id)['draft']->head);
        static::assertSame(['live-b'], $this->liveIds($otherLayoutId));
    }

    #[TestDox('refuses to open a draft from a revision of another layout')]
    public function testDraftFromAnotherLayoutsRevisionIsNotFound(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $otherLayoutId = $this->createLayout(['live-b']);
        $otherDraft = $this->service->createDraft($otherLayoutId, $this->context);
        $otherRevision = $this->save($otherLayoutId, $otherDraft->id, ['edited-b'], $otherDraft->head)['revision']->id;

        $this->assertFailsWith(
            ContentSystemException::CONTENT_LAYOUT_REVISION_NOT_FOUND,
            fn (): LayoutDraft => $this->service->createDraft($layoutId, $this->context, fromRevisionId: $otherRevision),
        );

        static::assertSame([], $this->service->listDrafts($layoutId));
    }

    #[TestDox('answers a draft not found for discarding a draft the layout does not have, or no longer has after publishing it')]
    public function testDiscardingAnUnknownOrPublishedDraftIsNotFound(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $this->service->publish($layoutId, $draft->id, $draft->head, $this->context);

        $this->assertFailsWith(ContentSystemException::CONTENT_LAYOUT_DRAFT_NOT_FOUND, fn () => $this->service->discardDraft($layoutId, Uuid::randomHex(), $draft->head));
        $this->assertFailsWith(ContentSystemException::CONTENT_LAYOUT_DRAFT_NOT_FOUND, fn () => $this->service->discardDraft($layoutId, $draft->id, $draft->head));
    }

    #[TestDox('derives an appended revision from the draft head and moves the head onto it')]
    public function testAppendRevisionDerivesFromTheHead(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $saved = $this->save($layoutId, $draft->id, ['draft-a'], $draft->head);
        $seen = null;

        $appended = $this->service->appendRevision(
            $layoutId,
            $draft->id,
            $saved['draft']->head,
            function (array $head) use (&$seen): StoredTree {
                $seen = array_map(static fn (StoredElement $element): string => $element->id, $head);

                return new StoredTree($this->storedTree(['draft-a', 'draft-b']), null, []);
            },
            $this->context,
        );

        static::assertSame(['draft-a'], $seen);
        static::assertSame($saved['draft']->head, $appended['revision']->parent);
        static::assertSame($appended['revision']->id, $appended['draft']->head);
        static::assertSame(['draft-a', 'draft-b'], array_map(static fn (StoredElement $element): string => $element->id, $appended['layout']));
        static::assertSame(['live-a'], $this->liveIds($layoutId));
    }

    #[TestDox('rejects a stale head before deriving the new tree')]
    public function testAppendRevisionWithStaleHeadNeverDerives(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $draft = $this->service->createDraft($layoutId, $this->context);
        $this->save($layoutId, $draft->id, ['draft-a'], $draft->head);

        $this->assertFailsWith(
            ContentSystemException::LAYOUT_VERSION_CONFLICT,
            fn (): array => $this->service->appendRevision(
                $layoutId,
                $draft->id,
                $draft->head,
                static fn (): StoredTree => static::fail('A stale head must not reach the derivation.'),
                $this->context,
            ),
        );
    }

    #[TestDox('rejects a derived tree that is not well-formed and leaves the head where it was')]
    public function testAppendRevisionRejectsANonWellFormedDerivedTree(): void
    {
        $layoutId = $this->createLayout(['live-a']);
        $draft = $this->service->createDraft($layoutId, $this->context);

        WriteViolations::assertRejectedAt(
            ['/0/layout' => ContentSystemException::INVALID_LAYOUT_STRUCTURE],
            fn (): array => $this->service->appendRevision(
                $layoutId,
                $draft->id,
                $draft->head,
                fn (): StoredTree => new StoredTree($this->storedTree(['twin', 'twin']), null, []),
                $this->context,
            ),
        );

        static::assertSame($draft->head, $this->service->getDraft($layoutId, $draft->id)['draft']->head);
    }

    /**
     * @param list<string> $elementIds
     * @param list<string> $rootAssociations
     *
     * @return array{revision: LayoutRevision, draft: LayoutDraft, layout: list<StoredElement>, rootAssociations: list<string>}
     */
    private function save(string $layoutId, string $draftId, array $elementIds, string $expectedHeadRevisionId, ?Context $context = null, array $rootAssociations = []): array
    {
        return $this->service->appendRevision(
            $layoutId,
            $draftId,
            $expectedHeadRevisionId,
            fn (): StoredTree => new StoredTree($this->storedTree($elementIds), null, $rootAssociations),
            $context ?? $this->context,
        );
    }

    /**
     * @param list<string> $elementIds
     * @param array<string, mixed> $fields
     *
     * @return array{id: string, expectedHeadRevisionId: string|null, layout: StoredTree, fields: array<string, mixed>}
     */
    private function writeRow(string $layoutId, ?string $expectedHeadRevisionId, array $elementIds, array $fields = []): array
    {
        return ['id' => $layoutId, 'expectedHeadRevisionId' => $expectedHeadRevisionId, 'layout' => new StoredTree($this->storedTree($elementIds), null, []), 'fields' => $fields];
    }

    /**
     * Opens and discards a draft: the first write to a layout adopts its column as the live revision.
     */
    private function adoptLiveRevision(string $layoutId): string
    {
        $draft = $this->service->createDraft($layoutId, $this->context);
        $this->service->discardDraft($layoutId, $draft->id, $draft->head);

        return $draft->base;
    }

    /**
     * Writes the column the way a migration or the Sync API with raw SQL could, without the write gate seeding
     * type defaults into it.
     *
     * @param list<StoredElement> $tree
     */
    private function writeColumnPastTheWriteGate(string $layoutId, array $tree): void
    {
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `content_layout` SET `layout` = :layout WHERE `id` = :id',
            [
                'layout' => static::getContainer()->get(StoredTreeCodec::class)->encodeToJson($tree),
                'id' => Uuid::fromHexToBytes($layoutId),
            ],
        );
    }

    /**
     * Stands in for a revision written before its element types gained a default: the write gate seeds that
     * default when the revision is published.
     *
     * @param list<StoredElement> $tree
     */
    private function writeRevisionPastTheWriteGate(string $revisionId, array $tree): void
    {
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `content_layout_revision` SET `layout` = :layout WHERE `id` = :id',
            [
                'layout' => static::getContainer()->get(StoredTreeCodec::class)->encodeToJson($tree),
                'id' => Uuid::fromHexToBytes($revisionId),
            ],
        );
    }

    private function graph(string $layoutId): RevisionGraph
    {
        $store = static::getContainer()->get(LayoutRevisionStore::class);
        $live = $store->publication($layoutId)['revisionId'] ?? null;
        static::assertNotNull($live);

        return $store->graph($layoutId, $live);
    }

    /**
     * @param list<string> $elementIds
     */
    private function publishEdit(string $layoutId, array $elementIds): void
    {
        $draft = $this->service->createDraft($layoutId, $this->context);
        $saved = $this->save($layoutId, $draft->id, $elementIds, $draft->head);
        $this->service->publish($layoutId, $draft->id, $saved['draft']->head, $this->context);
    }

    private function createUser(): string
    {
        return TestUser::createNewTestUser(static::getContainer()->get(Connection::class))->getUserId();
    }

    private function asUser(string $userId): Context
    {
        $source = new AdminApiSource($userId);
        $source->setIsAdmin(true);

        return Context::createDefaultContext($source);
    }

    private function revisionRows(string $layoutId): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM `content_layout_revision` WHERE `content_layout_id` = :id',
            ['id' => Uuid::fromHexToBytes($layoutId)],
        );
    }

    /**
     * @param \Closure(): mixed $operation
     */
    private function assertFailsWith(string $errorCode, \Closure $operation): void
    {
        try {
            $operation();
        } catch (ContentSystemException $exception) {
            static::assertSame($errorCode, $exception->getErrorCode());

            return;
        }

        static::fail('Expected a ' . $errorCode . ' failure.');
    }

    /**
     * @param list<string> $elementIds
     */
    private function createLayout(array $elementIds): string
    {
        $id = Uuid::randomHex();

        $this->repository()->create([[
            'id' => $id,
            'name' => 'revision-' . $id,
            'version' => '1.0.0',
            'rootSource' => 'category',
            'rootAssociations' => [],
            'layout' => $this->tree($elementIds),
        ]], $this->context);

        return $id;
    }

    /**
     * @param list<string> $elementIds
     *
     * @return list<array{id: string, component: string, properties: array<string, mixed>}>
     */
    private function tree(array $elementIds): array
    {
        return array_map(
            static fn (string $id): array => ['id' => $id, 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []],
            $elementIds,
        );
    }

    /**
     * @param list<string> $elementIds
     *
     * @return list<StoredElement>
     */
    private function storedTree(array $elementIds): array
    {
        return array_map(
            static fn (string $id): StoredElement => new StoredElement($id, TestElementTypeLoader::RESOLVABLE),
            $elementIds,
        );
    }

    /**
     * @return list<string>
     */
    private function liveIds(string $layoutId): array
    {
        return array_map(static fn (StoredElement $element): string => $element->id, $this->liveLayout($layoutId));
    }

    /**
     * @return list<string>
     */
    private function liveRootAssociations(string $layoutId): array
    {
        $layout = $this->repository()->search(new Criteria([$layoutId]), $this->context)->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return $layout->getRootAssociations();
    }

    /**
     * @return list<StoredElement>
     */
    private function liveLayout(string $layoutId): array
    {
        $layout = $this->repository()->search(new Criteria([$layoutId]), $this->context)->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return $layout->getLayout();
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function repository(): EntityRepository
    {
        return static::getContainer()->get('content_layout.repository');
    }
}
