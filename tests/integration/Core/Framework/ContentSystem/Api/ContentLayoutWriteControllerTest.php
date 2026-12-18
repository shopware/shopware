<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionStore;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * @internal
 */
#[Package('framework')]
class ContentLayoutWriteControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    private const BASE_URL = '/api/_action/content-system/layout/';

    #[TestDox('answers the new live revision of a write that names the one it replaces, and accepts it on the next write')]
    public function testWriteRoundTrip(): void
    {
        $layoutId = $this->createLayout();
        $live = $this->liveRevision($layoutId);

        $first = $this->json('POST', 'write', ['rows' => [$this->row($layoutId, $live, ['first'])]])['liveRevisionIds'][$layoutId];
        static::assertSame(['first'], $this->liveIds($layoutId));
        static::assertSame($first, $this->liveRevision($layoutId));

        $this->json('POST', 'write', ['rows' => [$this->row($layoutId, $first, ['second'])]]);
        static::assertSame(['second'], $this->liveIds($layoutId));
    }

    #[TestDox('reads the live revisions of several layouts in one request and leaves out an id no layout has')]
    public function testLiveRevisionsOfSeveralLayouts(): void
    {
        $layoutId = $this->createLayout();
        $otherId = $this->createLayout();
        $written = $this->json('POST', 'write', ['rows' => [$this->row($otherId, $this->liveRevision($otherId), ['first'])]])['liveRevisionIds'];

        $liveRevisionIds = $this->json('POST', 'live-revisions', ['ids' => [$layoutId, $otherId, Uuid::randomHex()]])['liveRevisionIds'];

        static::assertEqualsCanonicalizing([$layoutId, $otherId], array_keys($liveRevisionIds));
        static::assertSame($written[$otherId], $liveRevisionIds[$otherId]);
        static::assertSame($this->liveRevision($layoutId), $liveRevisionIds[$layoutId]);
    }

    #[TestDox('answers an empty map when no requested layout exists')]
    public function testLiveRevisionsOfMissingLayouts(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'live-revisions', ['ids' => [Uuid::randomHex()]]);

        static::assertSame('{"liveRevisionIds":[]}', $this->getBrowser()->getResponse()->getContent());
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidLiveRevisionsBodyProvider')]
    #[TestDox('rejects a live revisions request with $_dataName as a bad request')]
    public function testInvalidLiveRevisionsBodyIsABadRequest(array $body): void
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'live-revisions', $body);

        $this->errors(Response::HTTP_BAD_REQUEST);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidLiveRevisionsBodyProvider(): iterable
    {
        yield 'an unknown field' => [['ids' => [str_repeat('a', 32)], 'layoutId' => str_repeat('a', 32)]];
    }

    #[TestDox('rejects a write naming a stale live revision as a conflict and writes nothing')]
    public function testWriteWithAStaleLiveRevisionConflicts(): void
    {
        $layoutId = $this->createLayout();
        $stale = $this->liveRevision($layoutId);
        $this->json('POST', 'write', ['rows' => [$this->row($layoutId, $stale, ['first'])]]);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => [$this->row($layoutId, $stale, ['second'])]]);

        static::assertSame([ContentSystemException::LAYOUT_VERSION_CONFLICT], $this->errorCodes(Response::HTTP_CONFLICT));
        static::assertSame(['first'], $this->liveIds($layoutId));
    }

    #[TestDox('creates the layout from its fields when a write names no live revision')]
    public function testWriteCreatesALayout(): void
    {
        $layoutId = Uuid::randomHex();

        $written = $this->json('POST', 'write', ['rows' => [[
            ...$this->row($layoutId, null, ['created']),
            'fields' => ['name' => 'created', 'version' => '1.0.0', 'rootSource' => 'category'],
        ]]])['liveRevisionIds'];

        static::assertSame(['created'], $this->liveIds($layoutId));
        static::assertSame($written[$layoutId], $this->liveRevision($layoutId));
    }

    #[TestDox('replaces the root associations of the layout with the row\'s list and stores it on the new live revision')]
    public function testWriteReplacesTheRootAssociations(): void
    {
        $layoutId = $this->createLayout();

        $first = $this->json('POST', 'write', ['rows' => [$this->row($layoutId, $this->liveRevision($layoutId), ['first'], ['media', 'tags'])]])['liveRevisionIds'][$layoutId];
        static::assertSame(['media', 'tags'], $this->reload($layoutId)->getRootAssociations());
        static::assertSame(['media', 'tags'], $this->revisionRootAssociations($layoutId, $first));

        $second = $this->json('POST', 'write', ['rows' => [$this->row($layoutId, $first, ['first'], ['tags'])]])['liveRevisionIds'][$layoutId];
        static::assertSame(['tags'], $this->reload($layoutId)->getRootAssociations(), 'The row\'s list replaces the stored one; nothing is merged.');
        static::assertSame(['tags'], $this->revisionRootAssociations($layoutId, $second));
    }

    #[TestDox('stores the list of a creating row as the new layout\'s root associations')]
    public function testWriteCreatesALayoutWithItsRootAssociations(): void
    {
        $layoutId = Uuid::randomHex();

        $written = $this->json('POST', 'write', ['rows' => [[
            ...$this->row($layoutId, null, ['created'], ['media']),
            'fields' => ['name' => 'created', 'version' => '1.0.0', 'rootSource' => 'category'],
        ]]])['liveRevisionIds'];

        static::assertSame(['media'], $this->reload($layoutId)->getRootAssociations());
        static::assertSame(['media'], $this->revisionRootAssociations($layoutId, $written[$layoutId]));
    }

    #[TestDox('rejects a row without root associations as a bad request and writes nothing')]
    public function testWriteRowWithoutRootAssociationsIsABadRequest(): void
    {
        $layoutId = $this->createLayout();
        $live = $this->liveRevision($layoutId);
        $row = $this->row($layoutId, $live, ['first']);
        unset($row['rootAssociations']);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => [$row]]);

        $this->errors(Response::HTTP_BAD_REQUEST);
        static::assertSame(['live'], $this->liveIds($layoutId));
        static::assertSame($live, $this->liveRevision($layoutId));
    }

    #[TestDox('rejects a tree the codec rejects as a write rejection pointing at the row\'s layout')]
    public function testUndecodableTreeIsAWriteRejection(): void
    {
        $layoutId = $this->createLayout();
        $live = $this->liveRevision($layoutId);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => [[
            'id' => $layoutId,
            'expectedHeadRevisionId' => $live,
            'layout' => ['not-an-element'],
            'rootAssociations' => [],
        ]]]);

        $error = $this->errors(Response::HTTP_BAD_REQUEST)[0];
        static::assertSame(ContentSystemException::INVALID_FIELD_VALUE_TYPE, $error['code']);
        static::assertSame('/0/layout', $error['source']['pointer']);
    }

    #[TestDox('points a tree the codec rejects in a later row at that row, and writes no row of the batch')]
    public function testUndecodableTreeInALaterRowPointsAtThatRow(): void
    {
        $layoutId = $this->createLayout();
        $otherId = $this->createLayout();

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => [
            $this->row($layoutId, $this->liveRevision($layoutId), ['first']),
            [...$this->row($otherId, $this->liveRevision($otherId), []), 'layout' => ['not-an-element']],
        ]]);

        $error = $this->errors(Response::HTTP_BAD_REQUEST)[0];
        static::assertSame(ContentSystemException::INVALID_FIELD_VALUE_TYPE, $error['code']);
        static::assertSame('/1/layout', $error['source']['pointer']);
        static::assertSame(['live'], $this->liveIds($layoutId));
    }

    /**
     * @param \Closure(self): array<string, mixed> $rejectedRow
     */
    #[DataProvider('laterRowTheDalRejectsProvider')]
    #[TestDox('points a DAL rejection of $_dataName in a later row at that row, and writes no row of the batch')]
    public function testDalRejectionInALaterRowPointsAtThatRow(\Closure $rejectedRow, int $rowIndex, string $pointer): void
    {
        $earlier = [];
        for ($index = 0; $index < $rowIndex; ++$index) {
            $id = $this->createLayout();
            $earlier[$id] = $this->liveRevision($id);
        }

        $rejected = $rejectedRow($this);
        $rows = [];
        foreach ($earlier as $id => $live) {
            $rows[] = $this->row($id, $live, ['first']);
        }
        $rows[] = $rejected;

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => $rows]);

        static::assertSame([$pointer], array_column(array_column($this->errors(Response::HTTP_BAD_REQUEST), 'source'), 'pointer'));
        foreach ($earlier as $id => $live) {
            static::assertSame(['live'], $this->liveIds($id));
            static::assertSame($live, $this->liveRevision($id));
        }
        static::assertIsString($rejected['id']);
        static::assertNull($this->find($rejected['id']));
    }

    /**
     * @return iterable<string, array{\Closure(self): array<string, mixed>, int, string}>
     */
    public static function laterRowTheDalRejectsProvider(): iterable
    {
        yield 'a property of the wrong type' => [
            static fn (self $test): array => [
                ...$test->row(Uuid::randomHex(), null, []),
                'layout' => [['id' => 'a', 'component' => TestElementTypeLoader::DEFAULTED_PRIMITIVE, 'properties' => ['headline' => ['nested' => true]]]],
                'fields' => ['name' => 'created', 'version' => '1.0.0', 'rootSource' => 'category'],
            ],
            1,
            '/1/layout/0/properties/headline',
        ];

        yield 'a created layout without its name in the third row' => [
            static fn (self $test): array => [
                ...$test->row(Uuid::randomHex(), null, ['created']),
                'fields' => ['version' => '1.0.0', 'rootSource' => 'category'],
            ],
            2,
            '/2/name',
        ];
    }

    #[TestDox('points the rejection of a later row changing an immutable field of its layout at that row, and writes no row of the batch')]
    public function testImmutableFieldChangeInALaterRowPointsAtThatRow(): void
    {
        $layoutId = $this->createLayout();
        $otherId = $this->createLayout();
        $live = $this->liveRevision($layoutId);
        $otherLive = $this->liveRevision($otherId);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => [
            $this->row($layoutId, $live, ['first']),
            [...$this->row($otherId, $otherLive, ['first']), 'fields' => ['rootSource' => 'product']],
        ]]);

        static::assertSame(['/1/rootSource'], array_column(array_column($this->errors(Response::HTTP_BAD_REQUEST), 'source'), 'pointer'));
        static::assertSame(['live'], $this->liveIds($layoutId));
        static::assertSame($live, $this->liveRevision($layoutId));
        static::assertSame(['live'], $this->liveIds($otherId));
        static::assertSame('category', $this->reload($otherId)->getRootSource());
        static::assertSame($otherLive, $this->liveRevision($otherId));
    }

    /**
     * @param \Closure(): array<string, mixed> $row
     */
    #[DataProvider('createRowMissingARequiredFieldProvider')]
    #[TestDox('rejects $_dataName as blank at its field, and creates no layout')]
    public function testCreateRowMissingARequiredFieldIsABadRequest(\Closure $row, string $pointer): void
    {
        $payload = $row();

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => [$payload]]);

        $error = $this->errors(Response::HTTP_BAD_REQUEST)[0];
        static::assertSame(NotBlank::IS_BLANK_ERROR, $error['code']);
        static::assertSame($pointer, $error['source']['pointer']);
        static::assertIsString($payload['id']);
        static::assertNull($this->find($payload['id']));
    }

    /**
     * @return iterable<string, array{\Closure(): array<string, mixed>, string}>
     */
    public static function createRowMissingARequiredFieldProvider(): iterable
    {
        $fields = ['name' => 'created', 'version' => '1.0.0', 'rootSource' => 'category'];
        $layout = [['id' => 'created', 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []]];
        $row = static fn (array $fields, array $layout): array => [
            'id' => Uuid::randomHex(),
            'expectedHeadRevisionId' => null,
            'layout' => $layout,
            'rootAssociations' => [],
            'fields' => $fields,
        ];

        yield 'a created layout without its name' => [static fn (): array => $row(array_diff_key($fields, ['name' => true]), $layout), '/0/name'];
        yield 'a created layout without its version' => [static fn (): array => $row(array_diff_key($fields, ['version' => true]), $layout), '/0/version'];
        yield 'a created layout without its root source' => [static fn (): array => $row(array_diff_key($fields, ['rootSource' => true]), $layout), '/0/rootSource'];
        yield 'a created layout whose tree is empty' => [static fn (): array => $row($fields, []), '/0/layout'];
    }

    #[TestDox('answers a layout not found for a row naming a live revision of a layout that does not exist, and creates nothing')]
    public function testWriteToAnUnknownLayoutIsNotFound(): void
    {
        $layoutId = Uuid::randomHex();

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => [[
            ...$this->row($layoutId, Uuid::randomHex(), ['first']),
            'fields' => ['name' => 'unknown', 'version' => '1.0.0', 'rootSource' => 'category'],
        ]]]);

        static::assertSame([ContentSystemException::CONTENT_LAYOUT_NOT_FOUND], $this->errorCodes(Response::HTTP_NOT_FOUND));
        static::assertNull($this->find($layoutId));
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('invalidRowProvider')]
    #[TestDox('rejects $_dataName as a bad request')]
    public function testInvalidRowIsABadRequest(array $row): void
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => [$row]]);

        $this->errors(Response::HTTP_BAD_REQUEST);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidRowProvider(): iterable
    {
        $valid = ['id' => str_repeat('a', 32), 'expectedHeadRevisionId' => str_repeat('b', 32), 'layout' => [], 'rootAssociations' => []];

        yield 'an upper-case layout id' => [[...$valid, 'id' => str_repeat('A', 32)]];
        yield 'an upper-case live revision id' => [[...$valid, 'expectedHeadRevisionId' => str_repeat('B', 32)]];
        yield 'fields with a non-string name' => [[...$valid, 'fields' => ['name' => ['x']]]];
    }

    #[TestDox('rejects fields reaching another layout through an association as a bad request and writes neither layout')]
    public function testFieldsCannotWriteAnotherLayoutThroughAnAssociation(): void
    {
        $layoutId = $this->createLayout();
        $otherId = $this->createLayout();
        $live = $this->liveRevision($layoutId);
        $otherLive = $this->liveRevision($otherId);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => [[
            ...$this->row($layoutId, $live, ['first']),
            'fields' => ['categoryContentLayouts' => [[
                'id' => Uuid::randomHex(),
                'categoryId' => Uuid::randomHex(),
                'contentLayout' => ['id' => $otherId, 'layout' => [['id' => 'hijacked', 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []]]],
            ]]],
        ]]]);

        $this->errors(Response::HTTP_BAD_REQUEST);
        static::assertSame(['live'], $this->liveIds($layoutId));
        static::assertSame(['live'], $this->liveIds($otherId));
        static::assertSame($otherLive, $this->liveRevision($otherId));
    }

    /**
     * @param \Closure(string): array{string, string, array<mixed>} $request
     */
    #[DataProvider('entityApiWriteProvider')]
    #[TestDox('refuses a layout tree written through $_dataName and writes nothing')]
    public function testTheEntityApiCannotWriteALayoutTree(\Closure $request): void
    {
        $layoutId = $this->createLayout();
        $live = $this->liveRevision($layoutId);

        $this->getBrowser()->jsonRequest(...$request($layoutId));

        static::assertStringContainsString('This field is write-protected.', (string) json_encode($this->errors(Response::HTTP_BAD_REQUEST)));
        static::assertSame(['live'], $this->liveIds($layoutId));
        static::assertSame($live, $this->liveRevision($layoutId));
    }

    /**
     * @return iterable<string, array{\Closure(string): array{string, string, array<mixed>}}>
     */
    public static function entityApiWriteProvider(): iterable
    {
        $layout = [['id' => 'entity-api', 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []]];

        yield 'the CRUD route' => [static fn (string $id): array => ['PATCH', '/api/content-layout/' . $id, ['layout' => $layout]]];
        yield 'the Sync API' => [static fn (string $id): array => ['POST', '/api/_action/sync', [[
            'action' => 'upsert',
            'entity' => 'content_layout',
            'payload' => [['id' => $id, 'layout' => $layout]],
        ]]]];
    }

    #[TestDox('writes the other fields of a layout through the entity API')]
    public function testTheEntityApiWritesTheOtherFields(): void
    {
        $layoutId = $this->createLayout();

        $this->getBrowser()->jsonRequest('PATCH', '/api/content-layout/' . $layoutId, ['name' => 'renamed']);

        static::assertSame(Response::HTTP_NO_CONTENT, $this->getBrowser()->getResponse()->getStatusCode(), (string) $this->getBrowser()->getResponse()->getContent());
        static::assertSame('renamed', $this->reload($layoutId)->getName());
    }

    #[TestDox('keeps the tree of the layout it cloned')]
    public function testACloneKeepsItsTree(): void
    {
        $layoutId = $this->createLayout();

        $this->getBrowser()->jsonRequest('POST', '/api/_action/clone/content-layout/' . $layoutId, ['overwrites' => ['name' => 'clone']]);
        $cloneId = $this->decoded(Response::HTTP_OK)['id'];

        static::assertSame(['live'], $this->liveIds($cloneId));
    }

    #[TestDox('accepts the first write to a clone naming the live revision the clone reports, and leaves the original untouched')]
    public function testACloneAcceptsItsFirstWrite(): void
    {
        $layoutId = $this->createLayout();
        $this->getBrowser()->jsonRequest('POST', '/api/_action/clone/content-layout/' . $layoutId, ['overwrites' => ['name' => 'clone']]);
        $cloneId = $this->decoded(Response::HTTP_OK)['id'];
        $live = $this->liveRevision($cloneId);

        $this->json('POST', 'write', ['rows' => [$this->row($cloneId, $live, ['edited'])]]);

        static::assertSame(['edited'], $this->liveIds($cloneId));
        static::assertSame(['live'], $this->liveIds($layoutId));
    }

    #[TestDox('requires the update privilege for writing, and writes nothing with the read privilege alone')]
    public function testWriteRequiresTheUpdatePrivilege(): void
    {
        $layoutId = $this->createLayout();
        $live = $this->liveRevision($layoutId);

        $this->actAs(['content_layout:read']);
        static::assertSame($live, $this->liveRevision($layoutId));
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => [$this->row($layoutId, $live, ['first'])]]);

        $this->assertMissingPrivilege('content_layout:update');
        static::assertSame(['live'], $this->liveIds($layoutId));
    }

    #[TestDox('requires the read privilege for reading the live revision')]
    public function testLiveRevisionRequiresTheReadPrivilege(): void
    {
        $layoutId = $this->createLayout();

        $this->actAs([]);
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'live-revisions', ['ids' => [$layoutId]]);

        $this->assertMissingPrivilege('content_layout:read');
    }

    #[TestDox('requires the create privilege for a row that creates a layout, and creates nothing without it')]
    public function testCreatingALayoutRequiresTheCreatePrivilege(): void
    {
        $layoutId = Uuid::randomHex();

        $this->actAs(['content_layout:update']);
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => [[
            ...$this->row($layoutId, null, ['created']),
            'fields' => ['name' => 'created', 'version' => '1.0.0', 'rootSource' => 'category'],
        ]]]);

        $this->assertMissingPrivilege('content_layout:create');
        static::assertNull($this->find($layoutId));
    }

    /**
     * @return list<string>
     */
    private function revisionRootAssociations(string $layoutId, string $revisionId): array
    {
        $tree = static::getContainer()->get(LayoutRevisionStore::class)->tree($layoutId, $revisionId);
        static::assertNotNull($tree);

        return $tree['rootAssociations'];
    }

    private function liveRevision(string $layoutId): string
    {
        return $this->json('POST', 'live-revisions', ['ids' => [$layoutId]])['liveRevisionIds'][$layoutId];
    }

    /**
     * @param list<string> $elementIds
     * @param list<string> $rootAssociations
     *
     * @return array{id: string, expectedHeadRevisionId: string|null, layout: list<array<string, mixed>>, rootAssociations: list<string>}
     */
    private function row(string $layoutId, ?string $expectedHeadRevisionId, array $elementIds, array $rootAssociations = []): array
    {
        return [
            'id' => $layoutId,
            'expectedHeadRevisionId' => $expectedHeadRevisionId,
            'layout' => array_map(static fn (string $id): array => ['id' => $id, 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []], $elementIds),
            'rootAssociations' => $rootAssociations,
        ];
    }

    /**
     * @return list<string>
     */
    private function errorCodes(int $status): array
    {
        return array_column($this->errors($status), 'code');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function errors(int $status): array
    {
        return $this->decoded($status)['errors'];
    }

    /**
     * @return array<string, mixed>
     */
    private function decoded(int $status): array
    {
        $response = $this->getBrowser()->getResponse();
        static::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $privileges
     */
    private function actAs(array $privileges): void
    {
        $this->resetBrowser();
        $this->getBrowser(true, [], $privileges);
    }

    private function assertMissingPrivilege(string $privilege): void
    {
        $error = $this->errors(Response::HTTP_FORBIDDEN)[0];
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $error['code']);

        $detail = json_decode($error['detail'], true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame([$privilege], $detail['missingPrivileges']);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function json(string $method, string $path, array $payload = []): array
    {
        $this->getBrowser()->jsonRequest($method, self::BASE_URL . $path, $payload);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function createLayout(): string
    {
        $id = Uuid::randomHex();

        $this->repository()->create([[
            'id' => $id,
            'name' => 'write-' . $id,
            'version' => '1.0.0',
            'rootSource' => 'category',
            'rootAssociations' => [],
            'layout' => [['id' => 'live', 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []]],
        ]], Context::createDefaultContext());

        return $id;
    }

    /**
     * @return list<string>
     */
    private function liveIds(string $layoutId): array
    {
        return array_map(static fn (StoredElement $element): string => $element->id, $this->reload($layoutId)->getLayout());
    }

    private function reload(string $layoutId): ContentLayoutEntity
    {
        $layout = $this->find($layoutId);
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return $layout;
    }

    private function find(string $layoutId): ?ContentLayoutEntity
    {
        return $this->repository()->search(new Criteria([$layoutId]), Context::createDefaultContext())->getEntities()->first();
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function repository(): EntityRepository
    {
        return static::getContainer()->get('content_layout.repository');
    }
}
