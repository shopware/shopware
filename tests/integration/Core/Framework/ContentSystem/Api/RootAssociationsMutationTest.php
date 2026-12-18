<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Api;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionStore;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class RootAssociationsMutationTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    private const BASE_URL = '/api/_action/content-system/layout/';

    private IdsCollection $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = new IdsCollection();
    }

    #[TestDox('edits the draft list with a read privilege: removes first, then appends, and returns the list')]
    public function testDraftUpdateRootAssociations(): void
    {
        $this->getBrowser(permissions: ['content_layout:read']);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'update-root-associations', [
            'rootAssociations' => ['media', 'children'],
            'add' => ['parent', 'media'],
            'remove' => ['children', 'media'],
            'rootSource' => 'category',
            'layout' => [$this->element('block-a')],
        ]);
        $body = $this->body(Response::HTTP_OK);

        static::assertSame(['parent', 'media'], $body['rootAssociations']);
        static::assertSame('block-a', $body['layout'][0]['id']);
        static::assertSame([], $body['affectedElementIds']);
    }

    #[TestDox('requires the read privilege on the draft route')]
    public function testDraftUpdateRootAssociationsRequiresTheReadPrivilege(): void
    {
        $this->getBrowser(permissions: []);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'update-root-associations', [
            'rootAssociations' => [],
            'add' => ['parent'],
            'rootSource' => 'category',
        ]);

        $this->body(Response::HTTP_FORBIDDEN);
    }

    #[TestDox('refuses a draft update-root-associations request without a path to add or remove')]
    public function testDraftUpdateRootAssociationsRefusesAnEmptyEdit(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'update-root-associations', [
            'rootAssociations' => ['media'],
            'add' => [],
            'remove' => [],
            'rootSource' => 'category',
        ]);

        $this->body(Response::HTTP_BAD_REQUEST);
    }

    #[TestDox('refuses an added path that does not resolve against the root source')]
    public function testDraftUpdateRootAssociationsRefusesAnUnresolvablePath(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'update-root-associations', [
            'rootAssociations' => [],
            'add' => ['vendor'],
            'rootSource' => 'category',
        ]);

        $body = $this->body(Response::HTTP_BAD_REQUEST);
        static::assertSame(ContentSystemException::ROOT_ASSOCIATION_UNRESOLVABLE, $body['errors'][0]['code']);
    }

    #[TestDox('refuses a draft envelope that carries no rootAssociations')]
    public function testDraftEnvelopeRequiresRootAssociations(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'insert-element', [
            'type' => TestElementTypeLoader::RESOLVABLE,
            'rootSource' => 'category',
        ]);

        $body = $this->body(Response::HTTP_BAD_REQUEST);
        static::assertStringContainsString('rootAssociations:', $body['errors'][0]['meta']['previous'][0]['detail'] ?? '');

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'insert-element', [
            'rootAssociations' => [],
            'type' => TestElementTypeLoader::RESOLVABLE,
            'rootSource' => 'category',
        ]);

        $this->body(Response::HTTP_OK);
    }

    #[TestDox('carries a listed path that does not resolve through an unrelated draft mutation')]
    public function testDraftMutationKeepsAListedUnresolvablePath(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'insert-element', [
            'rootAssociations' => ['vendor'],
            'type' => TestElementTypeLoader::RESOLVABLE,
            'rootSource' => 'category',
        ]);

        static::assertSame(['vendor'], $this->body(Response::HTTP_OK)['rootAssociations']);
    }

    #[TestDox('keeps the list through a replace-element that carries a mapping over and still diagnoses the mapping as missing its association')]
    public function testDraftReplaceKeepsTheListAndDiagnosesACarriedMapping(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'replace-element', [
            'rootAssociations' => [],
            'rootSource' => 'product',
            'layout' => [$this->mappedGallery('mapped')],
            'elementId' => 'mapped',
            'newType' => 'Sw:Media:Gallery',
        ]);
        $body = $this->body(Response::HTTP_OK);

        static::assertSame([], $body['rootAssociations']);
        $this->assertMissingRootAssociationWarning($body, 'mapped');
    }

    #[TestDox('keeps the list through an attach-element whose subtree carries a mapping and still diagnoses the mapping as missing its association')]
    public function testDraftAttachKeepsTheListAndDiagnosesACarriedMapping(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'attach-element', [
            'rootAssociations' => [],
            'rootSource' => 'product',
            'layout' => [$this->element('block-a')],
            'element' => $this->mappedGallery('incoming'),
        ]);
        $body = $this->body(Response::HTTP_OK);

        static::assertSame([], $body['rootAssociations']);
        $this->assertMissingRootAssociationWarning($body, $body['affectedElementIds'][0]);
    }

    #[TestDox('refuses a draft envelope whose rootAssociations list holds a malformed path')]
    public function testDraftEnvelopeRefusesAMalformedRootAssociationList(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'insert-element', [
            'rootAssociations' => ['media.'],
            'type' => TestElementTypeLoader::RESOLVABLE,
            'rootSource' => 'category',
        ]);

        $body = $this->body(Response::HTTP_BAD_REQUEST);
        static::assertStringContainsString('The root association "media." must be one or more non-empty segments', $body['errors'][0]['detail']);
    }

    #[TestDox('keeps a stale listed path that is in both the add and the remove list, without resolving it')]
    public function testPersistedUpdateKeepsAStaleListedPathInBothLists(): void
    {
        $layoutId = $this->createLayout(['media']);
        $this->storeRootAssociationsBypassingTheGate($layoutId, ['vendor', 'media']);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/update-root-associations', [
            'add' => ['vendor'],
            'remove' => ['vendor'],
            'expectedHeadRevisionId' => $this->revisions()->liveRevisionId($layoutId),
        ]);

        static::assertSame(['media', 'vendor'], $this->body(Response::HTTP_OK)['rootAssociations']);
        static::assertSame(['media', 'vendor'], $this->reload($layoutId)->getRootAssociations());
    }

    #[TestDox('refuses a stale path that is not listed and is in both the add and the remove list')]
    public function testPersistedUpdateRefusesAnUnlistedStalePathInBothLists(): void
    {
        $layoutId = $this->createLayout(['media']);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/update-root-associations', [
            'add' => ['vendor'],
            'remove' => ['vendor'],
            'expectedHeadRevisionId' => $this->revisions()->liveRevisionId($layoutId),
        ]);

        $body = $this->body(Response::HTTP_BAD_REQUEST);
        static::assertSame(ContentSystemException::ROOT_ASSOCIATION_UNRESOLVABLE, $body['errors'][0]['code']);
        static::assertSame(['media'], $this->reload($layoutId)->getRootAssociations());
    }

    #[TestDox('commits the edited list to the layout row and the new live revision')]
    public function testPersistedUpdateRootAssociationsCommitsTheList(): void
    {
        $layoutId = $this->createLayout(['media']);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/update-root-associations', [
            'add' => ['parent'],
            'expectedHeadRevisionId' => $this->revisions()->liveRevisionId($layoutId),
        ]);
        $body = $this->body(Response::HTTP_OK);

        static::assertSame(['media', 'parent'], $body['rootAssociations']);
        static::assertSame(['media', 'parent'], $this->reload($layoutId)->getRootAssociations());
        static::assertSame($this->revisions()->liveRevisionId($layoutId), $body['liveRevisionId']);
        $live = $this->store()->tree($layoutId, $body['liveRevisionId']);
        static::assertNotNull($live);
        static::assertSame(['media', 'parent'], $live['rootAssociations']);
    }

    #[TestDox('stores the edited list on the appended draft revision and leaves the layout row alone')]
    public function testPersistedUpdateRootAssociationsOnADraft(): void
    {
        $layoutId = $this->createLayout(['media']);
        $draft = $this->revisions()->createDraft($layoutId, Context::createDefaultContext());

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/update-root-associations', [
            'draftId' => $draft->id,
            'remove' => ['media'],
            'expectedHeadRevisionId' => $draft->head,
        ]);
        $body = $this->body(Response::HTTP_OK);

        static::assertSame([], $body['rootAssociations']);
        static::assertSame([], $this->revisions()->getDraft($layoutId, $draft->id)['rootAssociations']);
        static::assertSame(['media'], $this->reload($layoutId)->getRootAssociations());
    }

    #[TestDox('starts a draft mutation from the draft head list, not the layout row')]
    public function testPersistedDraftMutationStartsFromTheHeadList(): void
    {
        $layoutId = $this->createLayout(['media']);
        $draft = $this->revisions()->createDraft($layoutId, Context::createDefaultContext());
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/update-root-associations', [
            'draftId' => $draft->id,
            'add' => ['parent'],
            'expectedHeadRevisionId' => $draft->head,
        ]);
        $head = $this->body(Response::HTTP_OK)['draft']['headRevisionId'];

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/insert-element', [
            'draftId' => $draft->id,
            'type' => TestElementTypeLoader::RESOLVABLE,
            'expectedHeadRevisionId' => $head,
        ]);

        static::assertSame(['media', 'parent'], $this->body(Response::HTTP_OK)['rootAssociations']);
        static::assertSame(['media', 'parent'], $this->revisions()->getDraft($layoutId, $draft->id)['rootAssociations']);
        static::assertSame(['media'], $this->reload($layoutId)->getRootAssociations());
    }

    #[TestDox('refuses a persisted update-root-associations request without a path to add or remove')]
    public function testPersistedUpdateRootAssociationsRefusesAnEmptyEdit(): void
    {
        $layoutId = $this->createLayout(['media']);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/update-root-associations', [
            'expectedHeadRevisionId' => $this->revisions()->liveRevisionId($layoutId),
        ]);

        $this->body(Response::HTTP_BAD_REQUEST);
    }

    #[TestDox('starts a persisted mutation from the stored list and returns it')]
    public function testPersistedMutationStartsFromTheStoredList(): void
    {
        $layoutId = $this->createLayout(['media']);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/insert-element', [
            'type' => TestElementTypeLoader::RESOLVABLE,
            'expectedHeadRevisionId' => $this->revisions()->liveRevisionId($layoutId),
        ]);

        static::assertSame(['media'], $this->body(Response::HTTP_OK)['rootAssociations']);
        static::assertSame(['media'], $this->reload($layoutId)->getRootAssociations());
    }

    #[TestDox('keeps the stored list through a persisted translation')]
    public function testPersistedTranslateKeepsTheList(): void
    {
        $layoutId = $this->createLayout(['media'], [[
            'id' => 'block-a',
            'component' => TestElementTypeLoader::TRANSLATABLE_REQUIRED,
            'properties' => ['label' => [Defaults::LANGUAGE_SYSTEM => 'Autumn sale']],
        ]]);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/translate-element', [
            'elementId' => 'block-a',
            'values' => ['label' => [Defaults::LANGUAGE_SYSTEM => 'Winter sale']],
            'expectedHeadRevisionId' => $this->revisions()->liveRevisionId($layoutId),
        ]);

        static::assertSame(['media'], $this->body(Response::HTTP_OK)['rootAssociations']);
        static::assertSame(['media'], $this->reload($layoutId)->getRootAssociations());
    }

    #[TestDox('requires the update privilege on the persisted route')]
    public function testPersistedUpdateRootAssociationsRequiresTheUpdatePrivilege(): void
    {
        $layoutId = $this->createLayout(['media']);
        $this->getBrowser(permissions: ['content_layout:read']);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/update-root-associations', [
            'add' => ['parent'],
            'expectedHeadRevisionId' => $this->revisions()->liveRevisionId($layoutId),
        ]);

        $this->body(Response::HTTP_FORBIDDEN);
        static::assertSame(['media'], $this->reload($layoutId)->getRootAssociations());
    }

    /**
     * @return array<string, mixed>
     */
    private function body(int $status): array
    {
        $response = $this->getBrowser()->getResponse();
        static::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $rootAssociations
     * @param list<array<string, mixed>>|null $tree
     */
    private function createLayout(array $rootAssociations, ?array $tree = null): string
    {
        $id = $this->ids->get('layout');
        $this->repository()->create([[
            'id' => $id,
            'name' => 'root-associations-' . $id,
            'version' => '1.0.0',
            'rootSource' => 'category',
            'rootAssociations' => $rootAssociations,
            'layout' => $tree ?? [$this->element('block-a')],
        ]], Context::createDefaultContext());

        return $id;
    }

    /**
     * Stands in for a stored path that stopped resolving, for example after the plugin that added its association
     * was uninstalled, on the layout row and on its live revision.
     *
     * @param list<string> $rootAssociations
     */
    private function storeRootAssociationsBypassingTheGate(string $layoutId, array $rootAssociations): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $encoded = Json::encode($rootAssociations);

        $connection->executeStatement(
            'UPDATE `content_layout` SET `root_associations` = :rootAssociations WHERE `id` = :id',
            ['rootAssociations' => $encoded, 'id' => Uuid::fromHexToBytes($layoutId)]
        );
        $connection->executeStatement(
            'UPDATE `content_layout_revision` SET `root_associations` = :rootAssociations WHERE `id` = :id',
            ['rootAssociations' => $encoded, 'id' => Uuid::fromHexToBytes($this->revisions()->liveRevisionId($layoutId))]
        );
    }

    /**
     * A gallery whose `mediaItems` property is mapped to the product's media, which needs the `media.media`
     * association.
     *
     * @return array<string, mixed>
     */
    private function mappedGallery(string $id): array
    {
        return [
            'id' => $id,
            'component' => 'Sw:Media:Gallery',
            'properties' => ['mediaIds' => [Uuid::randomHex()]],
            'dataRequirements' => [
                'mediaItems' => ['source' => 'entity_collection', 'config' => ['entity' => 'media', 'property' => 'mediaIds']],
            ],
            'acceptsContext' => [
                'mediaItems' => ['type' => 'collection', 'required' => false, 'scope' => 'root', 'source' => ['type' => 'root', 'id' => 'product', 'path' => 'media']],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function assertMissingRootAssociationWarning(array $body, string $elementId): void
    {
        $warnings = array_values(array_filter(
            $body['diagnostics']['violations'],
            static fn (array $violation): bool => $violation['code'] === 'missing_root_association',
        ));

        static::assertCount(1, $warnings);
        static::assertSame('warning', $warnings[0]['severity']);
        static::assertSame($elementId, $warnings[0]['elementId']);
        static::assertSame('mediaItems', $warnings[0]['key']);
        static::assertSame('Mapping "product.media" needs the root associations "media.media", which the layout does not list.', $warnings[0]['message']);
    }

    /**
     * @return array<string, mixed>
     */
    private function element(string $id): array
    {
        return ['id' => $id, 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []];
    }

    private function revisions(): LayoutRevisionService
    {
        return static::getContainer()->get(LayoutRevisionService::class);
    }

    private function store(): LayoutRevisionStore
    {
        return static::getContainer()->get(LayoutRevisionStore::class);
    }

    private function reload(string $layoutId): ContentLayoutEntity
    {
        $layout = $this->repository()->search(new Criteria([$layoutId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return $layout;
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function repository(): EntityRepository
    {
        $repository = static::getContainer()->get('content_layout.repository');
        static::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
