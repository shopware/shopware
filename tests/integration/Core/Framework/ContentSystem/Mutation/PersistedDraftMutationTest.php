<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Mutation;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutDraft;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\RemoveElement;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\TranslateElement;
use Shopware\Core\Framework\ContentSystem\Mutation\PersistedLayoutMutator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;

/**
 * @internal
 */
#[Package('framework')]
class PersistedDraftMutationTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private PersistedLayoutMutator $mutator;

    private LayoutRevisionService $revisions;

    private Context $context;

    protected function setUp(): void
    {
        $this->mutator = static::getContainer()->get(PersistedLayoutMutator::class);
        $this->revisions = static::getContainer()->get(LayoutRevisionService::class);
        $this->context = Context::createDefaultContext();
    }

    #[TestDox('appends one revision on the draft head and leaves the live layout alone')]
    public function testMutationAppendsOneRevisionOnTheDraft(): void
    {
        $layoutId = $this->createLayout(['a', 'b']);
        $draft = $this->revisions->createDraft($layoutId, $this->context);
        $revisionsBefore = \count($this->revisionIds($layoutId));

        $result = $this->mutator->mutateDraft($layoutId, $draft->id, $draft->head, new RemoveElement('a'), $this->context);

        static::assertSame($draft->head, $this->parentOf($result->draft->head));
        static::assertSame(['b'], $this->ids($result->mutation->layout->roots));
        static::assertSame(['b'], $this->ids($this->revisions->getDraft($layoutId, $draft->id)['layout']));
        static::assertCount($revisionsBefore + 1, $this->revisionIds($layoutId));
        static::assertSame(['a', 'b'], $this->liveIds($layoutId));
    }

    #[TestDox('chains consecutive mutations through the head each one returns and compacts the intermediate revision away')]
    public function testConsecutiveMutationsChainOnTheReturnedHead(): void
    {
        $layoutId = $this->createLayout(['a', 'b', 'c']);
        $draft = $this->revisions->createDraft($layoutId, $this->context);

        $first = $this->mutator->mutateDraft($layoutId, $draft->id, $draft->head, new RemoveElement('a'), $this->context);
        $second = $this->mutator->mutateDraft($layoutId, $draft->id, $first->draft->head, new RemoveElement('b'), $this->context);

        static::assertSame($draft->base, $this->parentOf($second->draft->head), 'compaction re-parents the second head past the first');
        static::assertNotContains($first->draft->head, $this->revisionIds($layoutId));
        static::assertSame(['c'], $this->ids($second->mutation->layout->roots));
    }

    #[TestDox('rejects a stale head as a version conflict and leaves the draft head and its revisions unchanged')]
    public function testStaleHeadConflicts(): void
    {
        $layoutId = $this->createLayout(['a', 'b']);
        $draft = $this->revisions->createDraft($layoutId, $this->context);
        $this->mutator->mutateDraft($layoutId, $draft->id, $draft->head, new RemoveElement('a'), $this->context);

        $this->assertFailsWithoutAppending(
            $layoutId,
            $draft->id,
            ContentSystemException::LAYOUT_VERSION_CONFLICT,
            fn () => $this->mutator->mutateDraft($layoutId, $draft->id, $draft->head, new RemoveElement('b'), $this->context),
        );
    }

    #[TestDox('leaves the draft head and its revisions unchanged when the operation rejects the edit')]
    public function testRejectedOperationAppendsNothing(): void
    {
        $layoutId = $this->createLayout(['a']);
        $draft = $this->revisions->createDraft($layoutId, $this->context);

        $this->assertFailsWithoutAppending(
            $layoutId,
            $draft->id,
            ContentSystemException::MUTATION_TARGET_NOT_FOUND,
            fn () => $this->mutator->mutateDraft($layoutId, $draft->id, $draft->head, new RemoveElement('unknown'), $this->context),
        );
    }

    #[TestDox('rejects a draft mutation of a layout whose root source was withdrawn and leaves the draft head and its revisions unchanged')]
    public function testWithdrawnRootSourceAppendsNothing(): void
    {
        $layoutId = $this->createLayout(['a', 'b']);
        $draft = $this->revisions->createDraft($layoutId, $this->context);
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `content_layout` SET `root_source` = :rootSource WHERE `id` = :id',
            ['rootSource' => 'withdrawn-root-source', 'id' => Uuid::fromHexToBytes($layoutId)],
        );

        $this->assertFailsWithoutAppending(
            $layoutId,
            $draft->id,
            ContentSystemException::UNKNOWN_ROOT_SOURCE,
            fn () => $this->mutator->mutateDraft($layoutId, $draft->id, $draft->head, new RemoveElement('a'), $this->context),
        );
    }

    #[TestDox('rejects an unknown draft as not found')]
    public function testUnknownDraftIsNotFound(): void
    {
        $layoutId = $this->createLayout(['a']);
        $draftId = Uuid::randomHex();

        $this->expectExceptionObject(ContentSystemException::contentLayoutDraftNotFound($layoutId, $draftId));

        $this->mutator->mutateDraft($layoutId, $draftId, Uuid::randomHex(), new RemoveElement('a'), $this->context);
    }

    #[TestDox('rejects a caller lacking the declared write privilege with a 403 before the draft is read, so an unknown draft is not reported')]
    public function testDeclaredWritePrivilegeIsRequired(): void
    {
        $layoutId = $this->createLayout(['a']);
        $mutation = new TranslateElement(static::getContainer()->get(ContentSystemElementTypeRegistry::class), 'a', ['label' => ['en-GB' => 'Label']]);
        $source = new AdminApiSource(null);
        $source->setPermissions(['content_layout:read', 'content_layout:update']);

        $revisionsBefore = $this->revisionIds($layoutId);

        try {
            $this->mutator->mutateDraft($layoutId, Uuid::randomHex(), Uuid::randomHex(), $mutation, Context::createDefaultContext($source));
            static::fail('Expected the missing translate privilege to be rejected.');
        } catch (MissingPrivilegeException $exception) {
            static::assertSame(ContentSystemException::missingPrivileges(['content_layout:translate'])->getMessage(), $exception->getMessage());
        }

        static::assertSame($revisionsBefore, $this->revisionIds($layoutId));
    }

    /**
     * @param \Closure(): mixed $operation
     */
    private function assertFailsWithoutAppending(string $layoutId, string $draftId, string $errorCode, \Closure $operation): void
    {
        $headBefore = $this->draft($layoutId, $draftId)->head;
        $revisionsBefore = $this->revisionIds($layoutId);

        try {
            $operation();
            static::fail('Expected a ' . $errorCode . ' failure.');
        } catch (ContentSystemException $exception) {
            static::assertSame($errorCode, $exception->getErrorCode());
        }

        static::assertSame($headBefore, $this->draft($layoutId, $draftId)->head);
        static::assertSame($revisionsBefore, $this->revisionIds($layoutId));
    }

    private function parentOf(string $revisionId): ?string
    {
        $parent = static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT LOWER(HEX(`parent_id`)) FROM `content_layout_revision` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($revisionId)],
        );

        return \is_string($parent) ? $parent : null;
    }

    /**
     * @return list<string>
     */
    private function revisionIds(string $layoutId): array
    {
        return static::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT LOWER(HEX(`id`)) FROM `content_layout_revision` WHERE `content_layout_id` = :id ORDER BY `id`',
            ['id' => Uuid::fromHexToBytes($layoutId)],
        );
    }

    private function draft(string $layoutId, string $draftId): LayoutDraft
    {
        return $this->revisions->getDraft($layoutId, $draftId)['draft'];
    }

    /**
     * @param list<string> $elementIds
     */
    private function createLayout(array $elementIds): string
    {
        $id = Uuid::randomHex();

        $this->repository()->create([[
            'id' => $id,
            'name' => 'draft-mutation-' . $id,
            'version' => '1.0.0',
            'rootSource' => 'category',
            'layout' => array_map(
                static fn (string $elementId): array => ['id' => $elementId, 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []],
                $elementIds,
            ),
        ]], $this->context);

        return $id;
    }

    /**
     * @param list<StoredElement> $elements
     *
     * @return list<string>
     */
    private function ids(array $elements): array
    {
        return array_map(static fn (StoredElement $element): string => $element->id, $elements);
    }

    /**
     * @return list<string>
     */
    private function liveIds(string $layoutId): array
    {
        $layout = $this->repository()->search(new Criteria([$layoutId]), $this->context)->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return $this->ids($layout->getLayout());
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function repository(): EntityRepository
    {
        return static::getContainer()->get('content_layout.repository');
    }
}
