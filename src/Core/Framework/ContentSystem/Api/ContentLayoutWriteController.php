<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutDefinition;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * The write path of the `layout` and `root_associations` columns for API clients, see
 * {@see LayoutRevisionService::write()}, and the live revision ids a write expects.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Api\ContentLayoutWriteControllerTest
 */
#[Package('framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
readonly class ContentLayoutWriteController
{
    /**
     * @internal
     */
    public function __construct(
        private LayoutRevisionService $revisionService,
        private StoredTreeCodec $treeCodec,
    ) {
    }

    #[Route(path: '/api/_action/content-system/layout/live-revisions', name: 'api.action.content_system.layout.revision.live', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['content_layout:read']], methods: [Request::METHOD_POST])]
    public function liveRevisions(
        #[MapRequestPayload(serializationContext: [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ContentLayoutLiveRevisionsRequest $payload,
    ): JsonResponse {
        return new JsonResponse(['liveRevisionIds' => $this->revisionService->liveRevisionIds($payload->ids)]);
    }

    #[Route(path: '/api/_action/content-system/layout/write', name: 'api.action.content_system.layout.write', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['content_layout:update']], methods: [Request::METHOD_POST])]
    public function write(
        #[MapRequestPayload(serializationContext: [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ContentLayoutWriteRequest $payload,
        Context $context,
    ): JsonResponse {
        $rows = [];

        foreach ($payload->rows as $index => $row) {
            $rows[] = [
                'id' => $row['id'],
                'expectedHeadRevisionId' => $row['expectedHeadRevisionId'],
                'layout' => $this->decode($row['layout'], $row['rootAssociations'], '/' . $index),
                'fields' => $row['fields'] ?? [],
            ];
        }

        return new JsonResponse(['liveRevisionIds' => $this->revisionService->write($rows, $context)]);
    }

    /**
     * Rejects a client defect of the decode as the DAL rejects it in a layout write, see
     * {@see \Shopware\Core\Framework\ContentSystem\Layout\Field\StoredElementListFieldSerializer::normalize()}.
     *
     * @param list<mixed> $layout
     * @param list<string> $rootAssociations
     */
    private function decode(array $layout, array $rootAssociations, string $writePath): StoredTree
    {
        try {
            return new StoredTree($this->treeCodec->decode($layout), null, $rootAssociations);
        } catch (ContentSystemException $exception) {
            if (!ContentSystemException::isClientDefect($exception)) {
                throw $exception;
            }

            throw ContentSystemException::layoutWriteRejection($exception, ContentLayoutDefinition::LAYOUT_FIELD, $layout, $writePath);
        }
    }
}
