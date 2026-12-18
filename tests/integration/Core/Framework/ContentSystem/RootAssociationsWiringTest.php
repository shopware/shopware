<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * The root association list of a stored layout through its draft lifecycle: a mapping edit made in a draft adds the
 * association the mapping needs to the draft's list only, publishing moves the list onto the layout row, a draft
 * opened from an earlier revision restores that revision's list, and discarding a draft leaves the row unchanged.
 *
 * @internal
 */
#[Package('framework')]
class RootAssociationsWiringTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    private const BASE_URL = '/api/_action/content-system/layout/';

    private const INITIAL_LIST = ['manufacturer.media'];

    private const MAPPED_LIST = ['manufacturer.media', 'media.media'];

    #[TestDox('adds the association a mapped gallery needs once to the draft list, keeps it off the row until publish, and restores the earlier list from the earlier revision')]
    public function testMappingPublishAndRestoreMoveTheListWithTheRevisions(): void
    {
        $layoutId = $this->createLayout();
        $draft = $this->requestJson('POST', $layoutId . '/create-draft')['draft'];

        $first = $this->mapGallery($layoutId, $draft, 'gallery-a');
        static::assertSame(self::MAPPED_LIST, $first['rootAssociations']);

        $second = $this->mapGallery($layoutId, $first['draft'], 'gallery-b');
        static::assertSame(self::MAPPED_LIST, $second['rootAssociations'], 'A second mapping that needs the same association does not add it again.');
        static::assertSame(self::INITIAL_LIST, $this->reload($layoutId)->getRootAssociations(), 'The row keeps its list while the draft is unpublished.');

        $this->publish($layoutId, $second['draft']);
        static::assertSame(self::MAPPED_LIST, $this->reload($layoutId)->getRootAssociations());

        $revisions = $this->requestJson('GET', $layoutId . '/published-revisions')['revisions'];
        static::assertSame([false, true], [$revisions[1]['live'], $revisions[0]['live']]);

        $rollback = $this->requestJson('POST', $layoutId . '/create-draft', ['fromRevisionId' => $revisions[1]['id']])['draft'];
        $this->publish($layoutId, $rollback);

        static::assertSame(self::INITIAL_LIST, $this->reload($layoutId)->getRootAssociations());
    }

    #[TestDox('leaves the layout row unchanged when a draft that added an association is discarded')]
    public function testDiscardingADraftLeavesTheRowUnchanged(): void
    {
        $layoutId = $this->createLayout();
        $draft = $this->requestJson('POST', $layoutId . '/create-draft')['draft'];
        $mapped = $this->mapGallery($layoutId, $draft, 'gallery-a');
        static::assertSame(self::MAPPED_LIST, $mapped['rootAssociations']);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/discard-draft', [
            'draftId' => $draft['id'],
            'expectedHeadRevisionId' => $mapped['draft']['headRevisionId'],
        ]);
        static::assertSame(Response::HTTP_NO_CONTENT, $this->getBrowser()->getResponse()->getStatusCode());

        static::assertSame([], $this->requestJson('GET', $layoutId . '/drafts')['drafts']);
        static::assertSame(self::INITIAL_LIST, $this->reload($layoutId)->getRootAssociations());
    }

    /**
     * @param array<string, mixed> $draft
     *
     * @return array<string, mixed>
     */
    private function mapGallery(string $layoutId, array $draft, string $elementId): array
    {
        return $this->requestJson('POST', $layoutId . '/map-property', [
            'elementId' => $elementId,
            'propertyKey' => 'mediaItems',
            'source' => ['type' => 'root', 'id' => 'product', 'path' => 'media'],
            'draftId' => $draft['id'],
            'expectedHeadRevisionId' => $draft['headRevisionId'],
        ]);
    }

    /**
     * @param array<string, mixed> $draft
     */
    private function publish(string $layoutId, array $draft): void
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/publish-draft', [
            'draftId' => $draft['id'],
            'expectedHeadRevisionId' => $draft['headRevisionId'],
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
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

    private function createLayout(): string
    {
        $id = Uuid::randomHex();

        $this->repository()->create([[
            'id' => $id,
            'name' => 'root-associations-wiring-' . $id,
            'version' => '1.0.0',
            'rootSource' => 'product',
            'rootAssociations' => self::INITIAL_LIST,
            'layout' => [$this->galleryElement('gallery-a'), $this->galleryElement('gallery-b')],
        ]], Context::createDefaultContext());

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function galleryElement(string $id): array
    {
        return [
            'id' => $id,
            'component' => 'Sw:Media:Gallery',
            'properties' => ['mediaIds' => [Uuid::randomHex()]],
            'dataRequirements' => [
                'mediaItems' => ['source' => 'entity_collection', 'config' => ['entity' => 'media', 'property' => 'mediaIds']],
            ],
        ];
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
        return static::getContainer()->get('content_layout.repository');
    }
}
