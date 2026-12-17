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
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class ContentLayoutDraftControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    private const BASE_URL = '/api/_action/content-system/layout/';

    #[TestDox('creates a named draft with a creator id, based on the revision live when it opened')]
    public function testCreateDraft(): void
    {
        $layoutId = $this->createLayout();

        $draft = $this->requestJson('POST', $layoutId . '/create-draft', ['name' => 'My draft'])['draft'];

        static::assertSame('My draft', $draft['name']);
        static::assertIsString($draft['createdById']);
        static::assertSame($draft['baseRevisionId'], $draft['liveAtOpenRevisionId']);
    }

    #[TestDox('edits a draft through a mutation route without touching the live layout')]
    public function testEditDraftThroughAMutationRoute(): void
    {
        [$layoutId, $draft, $edited] = $this->createEditedDraft();

        static::assertSame($draft['id'], $edited['draft']['id']);
        static::assertSame(['live'], array_column($edited['layout'], 'id'));
        static::assertSame(['live', 'other'], $this->getLiveIds($layoutId));
    }

    #[TestDox('lists an edited draft with its moved head')]
    public function testListDrafts(): void
    {
        [$layoutId, , $edited] = $this->createEditedDraft();

        $drafts = $this->requestJson('GET', $layoutId . '/drafts')['drafts'];

        static::assertSame([$edited['draft']], $drafts);
    }

    #[TestDox('reads the head and the tree of an edited draft')]
    public function testReadDraftDetail(): void
    {
        [$layoutId, $draft, $edited] = $this->createEditedDraft();

        $detail = $this->requestJson('GET', $layoutId . '/drafts/' . $draft['id']);

        static::assertSame($edited['draft']['headRevisionId'], $detail['draft']['headRevisionId']);
        static::assertSame(['live'], array_column($detail['layout'], 'id'));
    }

    #[TestDox('reads the root associations of the draft head beside its tree, not those of the live layout')]
    public function testReadDraftDetailReturnsTheHeadsRootAssociations(): void
    {
        $layoutId = $this->createLayout(['media']);
        $draft = $this->requestJson('POST', $layoutId . '/create-draft')['draft'];
        static::getContainer()->get(LayoutRevisionService::class)->appendRevision(
            $layoutId,
            $draft['id'],
            $draft['headRevisionId'],
            static fn (array $head, array $rootAssociations): StoredTree => new StoredTree($head, null, [...$rootAssociations, 'tags']),
            Context::createDefaultContext(),
        );

        $detail = $this->requestJson('GET', $layoutId . '/drafts/' . $draft['id']);

        static::assertSame(['media', 'tags'], $detail['rootAssociations']);
    }

    #[TestDox('publishes an edited draft to the live layout and removes the draft')]
    public function testPublishDraft(): void
    {
        [$layoutId, $draft, $edited] = $this->createEditedDraft();

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/publish-draft', [
            'draftId' => $draft['id'],
            'expectedHeadRevisionId' => $edited['draft']['headRevisionId'],
        ]);

        static::assertSame(Response::HTTP_NO_CONTENT, $this->getBrowser()->getResponse()->getStatusCode());
        static::assertSame(['live'], $this->getLiveIds($layoutId));
        static::assertSame([], $this->requestJson('GET', $layoutId . '/drafts')['drafts']);
    }

    #[TestDox('discards an edited draft without publishing its head')]
    public function testDiscardDraft(): void
    {
        $layoutId = $this->createLayout();
        $draft = $this->requestJson('POST', $layoutId . '/create-draft')['draft'];
        $edited = $this->removeElement($layoutId, $draft)['draft'];

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/discard-draft', [
            'draftId' => $draft['id'],
            'expectedHeadRevisionId' => $edited['headRevisionId'],
        ]);
        static::assertSame(Response::HTTP_NO_CONTENT, $this->getBrowser()->getResponse()->getStatusCode());

        static::assertSame([], $this->requestJson('GET', $layoutId . '/drafts')['drafts']);
        static::assertSame(['live', 'other'], $this->getLiveIds($layoutId));
    }

    #[TestDox('lists the published revisions newest first, flags the live one and answers the declared fields')]
    public function testPublishedRevisionsListNewestFirstWithTheLiveFlag(): void
    {
        $layoutId = $this->createLayout();
        $draft = $this->requestJson('POST', $layoutId . '/create-draft')['draft'];
        $edited = $this->removeElement($layoutId, $draft);
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/publish-draft', [
            'draftId' => $draft['id'],
            'expectedHeadRevisionId' => $edited['draft']['headRevisionId'],
        ]);

        $revisions = $this->requestJson('GET', $layoutId . '/published-revisions')['revisions'];

        static::assertSame([$edited['draft']['headRevisionId'], $draft['baseRevisionId']], array_column($revisions, 'id'));
        static::assertSame([true, false], array_column($revisions, 'live'));
        static::assertEqualsCanonicalizing(
            ['id', 'live', 'createdAt', 'createdById', 'publishedAt', 'publishedById', 'lastLiveAt'],
            array_keys($revisions[0]),
        );
    }

    #[TestDox('restores a published revision by publishing a draft opened from it')]
    public function testADraftOpenedFromAPublishedRevisionRestoresIt(): void
    {
        $layoutId = $this->createLayout();
        $draft = $this->requestJson('POST', $layoutId . '/create-draft')['draft'];
        $edited = $this->removeElement($layoutId, $draft);
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/publish-draft', [
            'draftId' => $draft['id'],
            'expectedHeadRevisionId' => $edited['draft']['headRevisionId'],
        ]);
        $revisions = $this->requestJson('GET', $layoutId . '/published-revisions')['revisions'];

        $rollback = $this->requestJson('POST', $layoutId . '/create-draft', ['fromRevisionId' => $revisions[1]['id']])['draft'];
        static::assertSame($revisions[1]['id'], $rollback['baseRevisionId']);
        static::assertSame($revisions[0]['id'], $rollback['liveAtOpenRevisionId']);
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/publish-draft', [
            'draftId' => $rollback['id'],
            'expectedHeadRevisionId' => $rollback['headRevisionId'],
        ]);

        static::assertSame(['live', 'other'], $this->getLiveIds($layoutId));
        static::assertSame($draft['baseRevisionId'], $this->requestJson('GET', $layoutId . '/published-revisions')['revisions'][0]['id']);
    }

    #[TestDox('reads the drafts, a draft and the published revisions with the read privilege alone')]
    public function testReadingRoutesNeedOnlyTheReadPrivilege(): void
    {
        $layoutId = $this->createLayout();
        $draft = $this->requestJson('POST', $layoutId . '/create-draft')['draft'];
        $this->actAs(['content_layout:read']);

        static::assertSame([$draft], $this->requestJson('GET', $layoutId . '/drafts')['drafts']);
        static::assertSame($draft['headRevisionId'], $this->requestJson('GET', $layoutId . '/drafts/' . $draft['id'])['draft']['headRevisionId']);
        static::assertSame([$draft['baseRevisionId']], array_column($this->requestJson('GET', $layoutId . '/published-revisions')['revisions'], 'id'));
    }

    #[TestDox('rejects discarding a head the client has not seen with a 409 and keeps the draft')]
    public function testDiscardWithAStaleHeadConflicts(): void
    {
        $layoutId = $this->createLayout();
        $draft = $this->requestJson('POST', $layoutId . '/create-draft')['draft'];
        $edited = $this->removeElement($layoutId, $draft)['draft'];

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/discard-draft', [
            'draftId' => $draft['id'],
            'expectedHeadRevisionId' => $draft['headRevisionId'],
        ]);

        static::assertSame([ContentSystemException::LAYOUT_VERSION_CONFLICT], $this->getErrorCodes(Response::HTTP_CONFLICT));
        static::assertSame([$edited['headRevisionId']], array_column($this->requestJson('GET', $layoutId . '/drafts')['drafts'], 'headRevisionId'));
    }

    #[TestDox('rejects publishing a head the client has not seen with a 409, keeping the draft and the live layout')]
    public function testPublishWithAStaleHeadConflicts(): void
    {
        $layoutId = $this->createLayout();
        $draft = $this->requestJson('POST', $layoutId . '/create-draft')['draft'];
        $edited = $this->removeElement($layoutId, $draft)['draft'];

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/publish-draft', [
            'draftId' => $draft['id'],
            'expectedHeadRevisionId' => $draft['headRevisionId'],
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        static::assertStringContainsString(ContentSystemException::LAYOUT_VERSION_CONFLICT, (string) $response->getContent());
        static::assertSame([$edited['headRevisionId']], array_column($this->requestJson('GET', $layoutId . '/drafts')['drafts'], 'headRevisionId'));
        static::assertSame(['live', 'other'], $this->getLiveIds($layoutId));
    }

    #[TestDox('rejects publishing without the head token with a 400')]
    public function testPublishWithoutExpectedHeadIsABadRequest(): void
    {
        $layoutId = $this->createLayout();
        $draft = $this->requestJson('POST', $layoutId . '/create-draft')['draft'];

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/publish-draft', ['draftId' => $draft['id']]);

        static::assertSame([RoutingException::MISSING_REQUEST_PARAMETER_CODE], $this->getErrorCodes(Response::HTTP_BAD_REQUEST));
        static::assertSame(['live', 'other'], $this->getLiveIds($layoutId));
    }

    #[DataProvider('draftRouteProvider')]
    #[TestDox('rejects $_dataName with an upper-case draft id as a 400, not a missing draft')]
    public function testUpperCaseDraftIdIsABadRequest(string $route): void
    {
        $layoutId = $this->createLayout();
        $draft = $this->requestJson('POST', $layoutId . '/create-draft')['draft'];

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/' . $route, [
            'draftId' => strtoupper($draft['id']),
            'expectedHeadRevisionId' => $draft['headRevisionId'],
        ]);

        static::assertSame([ContentSystemException::INVALID_REVISION_ID], $this->getErrorCodes(Response::HTTP_BAD_REQUEST));
        static::assertSame([$draft], $this->requestJson('GET', $layoutId . '/drafts')['drafts']);
        static::assertSame(['live', 'other'], $this->getLiveIds($layoutId));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function draftRouteProvider(): iterable
    {
        yield 'discarding a draft' => ['discard-draft'];
        yield 'publishing a draft' => ['publish-draft'];
    }

    #[TestDox('answers 404 for an unknown draft')]
    public function testUnknownDraftIsNotFound(): void
    {
        $layoutId = $this->createLayout();

        $this->getBrowser()->request('GET', self::BASE_URL . $layoutId . '/drafts/' . Uuid::randomHex());

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        static::assertStringContainsString(ContentSystemException::CONTENT_LAYOUT_DRAFT_NOT_FOUND, (string) $response->getContent());
    }

    #[TestDox('rejects a body field the draft route does not declare with a 400 instead of ignoring it')]
    public function testUnknownBodyFieldIsABadRequest(): void
    {
        $layoutId = $this->createLayout();

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/create-draft', ['fromRevison' => Uuid::randomHex()]);

        static::assertSame([ContentSystemException::UNKNOWN_REQUEST_FIELD], $this->getErrorCodes(Response::HTTP_BAD_REQUEST));
        static::assertSame([], $this->requestJson('GET', $layoutId . '/drafts')['drafts']);
    }

    #[TestDox('rejects a non-string fromRevisionId with a 400 instead of opening a draft of the live revision')]
    public function testNonStringFromRevisionIdIsABadRequest(): void
    {
        $layoutId = $this->createLayout();

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/create-draft', ['fromRevisionId' => 5]);

        static::assertSame(['This value should be of type null|string.'], $this->getErrorDetails(Response::HTTP_BAD_REQUEST));
        static::assertSame([], $this->requestJson('GET', $layoutId . '/drafts')['drafts']);
    }

    #[TestDox('answers 404 for an unknown fromRevisionId')]
    public function testUnknownFromRevisionIdIsNotFound(): void
    {
        $layoutId = $this->createLayout();

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/create-draft', ['fromRevisionId' => Uuid::randomHex()]);

        static::assertSame([ContentSystemException::CONTENT_LAYOUT_REVISION_NOT_FOUND], $this->getErrorCodes(Response::HTTP_NOT_FOUND));
    }

    #[TestDox('answers 404 for the published revisions of an unknown layout')]
    public function testPublishedRevisionsOfAnUnknownLayoutAreNotFound(): void
    {
        $this->getBrowser()->jsonRequest('GET', self::BASE_URL . Uuid::randomHex() . '/published-revisions');

        static::assertSame([ContentSystemException::CONTENT_LAYOUT_NOT_FOUND], $this->getErrorCodes(Response::HTTP_NOT_FOUND));
    }

    #[DataProvider('writingRouteProvider')]
    #[TestDox('requires the update privilege for $_dataName and changes nothing without it')]
    public function testWritingRouteRequiresTheUpdatePrivilege(string $route, \Closure $payload): void
    {
        $layoutId = $this->createLayout();
        $draft = $this->requestJson('POST', $layoutId . '/create-draft')['draft'];
        $this->actAs(['content_layout:read']);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/' . $route, $payload($draft));

        $this->assertMissingPrivilege('content_layout:update');
        static::assertSame([$draft], $this->requestJson('GET', $layoutId . '/drafts')['drafts']);
        static::assertSame(['live', 'other'], $this->getLiveIds($layoutId));
    }

    /**
     * @return iterable<string, array{string, \Closure(array<string, mixed>): array<string, mixed>}>
     */
    public static function writingRouteProvider(): iterable
    {
        $noBody = static fn (array $draft): array => [];
        $draftHead = static fn (array $draft): array => ['draftId' => $draft['id'], 'expectedHeadRevisionId' => $draft['headRevisionId']];

        yield 'creating a draft' => ['create-draft', $noBody];
        yield 'discarding a draft' => ['discard-draft', $draftHead];
        yield 'publishing a draft' => ['publish-draft', $draftHead];
    }

    #[DataProvider('readingRouteProvider')]
    #[TestDox('requires the read privilege for reading $_dataName')]
    public function testReadingRouteRequiresTheReadPrivilege(string $path): void
    {
        $layoutId = $this->createLayout();
        $draft = $this->requestJson('POST', $layoutId . '/create-draft')['draft'];
        $this->actAs([]);

        $this->getBrowser()->jsonRequest('GET', self::BASE_URL . $layoutId . str_replace('{draftId}', $draft['id'], $path));

        $this->assertMissingPrivilege('content_layout:read');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function readingRouteProvider(): iterable
    {
        yield 'the drafts' => ['/drafts'];
        yield 'a draft' => ['/drafts/{draftId}'];
        yield 'the published revisions' => ['/published-revisions'];
    }

    /**
     * @return list<string>
     */
    private function getErrorCodes(int $status): array
    {
        return array_column($this->getErrors($status), 'code');
    }

    /**
     * @return list<string>
     */
    private function getErrorDetails(int $status): array
    {
        return array_column($this->getErrors($status), 'detail');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getErrors(int $status): array
    {
        $response = $this->getBrowser()->getResponse();
        static::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['errors'];
    }

    /**
     * Replaces the default admin browser with one authenticated as a non-admin user holding exactly $privileges, so
     * every later request in the test runs through the route ACL.
     *
     * @param list<string> $privileges
     */
    private function actAs(array $privileges): void
    {
        $this->resetBrowser();
        $this->getBrowser(true, [], $privileges);
    }

    private function assertMissingPrivilege(string $privilege): void
    {
        $error = $this->getErrors(Response::HTTP_FORBIDDEN)[0];
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $error['code']);

        $detail = json_decode($error['detail'], true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame([$privilege], $detail['missingPrivileges']);
    }

    /**
     * Creates a layout and a draft of it, and removes an element from the draft through a mutation route.
     *
     * @return array{string, array<string, mixed>, array<string, mixed>} the layout id, the created draft and the mutation response
     */
    private function createEditedDraft(): array
    {
        $layoutId = $this->createLayout();
        $draft = $this->requestJson('POST', $layoutId . '/create-draft', ['name' => 'My draft'])['draft'];

        return [$layoutId, $draft, $this->removeElement($layoutId, $draft)];
    }

    /**
     * @param array<string, mixed> $draft
     *
     * @return array<string, mixed>
     */
    private function removeElement(string $layoutId, array $draft): array
    {
        return $this->requestJson('POST', $layoutId . '/remove-element', [
            'elementId' => 'other',
            'draftId' => $draft['id'],
            'expectedHeadRevisionId' => $draft['headRevisionId'],
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function requestJson(string $method, string $path, array $payload = []): array
    {
        $this->getBrowser()->jsonRequest($method, self::BASE_URL . $path, $payload);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $rootAssociations
     */
    private function createLayout(array $rootAssociations = []): string
    {
        $id = Uuid::randomHex();

        $this->getRepository()->create([[
            'id' => $id,
            'name' => 'draft-' . $id,
            'version' => '1.0.0',
            'rootSource' => 'category',
            'rootAssociations' => $rootAssociations,
            'layout' => [$this->createElement('live'), $this->createElement('other')],
        ]], Context::createDefaultContext());

        return $id;
    }

    /**
     * @return array{id: string, component: string, properties: array<string, mixed>}
     */
    private function createElement(string $id): array
    {
        return ['id' => $id, 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []];
    }

    /**
     * @return list<string>
     */
    private function getLiveIds(string $layoutId): array
    {
        $layout = $this->getRepository()->search(new Criteria([$layoutId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return array_map(static fn (StoredElement $element): string => $element->id, $layout->getLayout());
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function getRepository(): EntityRepository
    {
        return static::getContainer()->get('content_layout.repository');
    }
}
