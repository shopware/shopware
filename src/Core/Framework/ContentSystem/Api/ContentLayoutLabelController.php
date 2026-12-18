<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\Label\LayoutLabelManager;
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
 * The labels of the Layout overview of the Experience Studio: the list of all labels with the number of layouts that
 * have each, and the actions that create, change, delete, assign and unassign a label, see {@see LayoutLabelManager}.
 * The list needs the privilege to read a layout, every change the privilege to update one.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Api\ContentLayoutLabelControllerTest
 */
#[Package('framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
readonly class ContentLayoutLabelController
{
    private const LABEL_ID = ['labelId' => '[0-9a-f]{32}'];

    /**
     * @internal
     */
    public function __construct(private LayoutLabelManager $labelManager)
    {
    }

    #[Route(path: '/api/_action/content-system/layout/label', name: 'api.action.content_system.layout.label.list', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['content_layout:read']], methods: [Request::METHOD_GET])]
    public function list(): JsonResponse
    {
        return new JsonResponse(['labels' => $this->labelManager->loadLabels()]);
    }

    #[Route(path: '/api/_action/content-system/layout/label', name: 'api.action.content_system.layout.label.create', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['content_layout:update']], methods: [Request::METHOD_POST])]
    public function create(
        #[MapRequestPayload(serializationContext: [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ContentLayoutLabelRequest $payload,
    ): JsonResponse {
        return new JsonResponse($this->labelManager->createLabel($payload->name, $payload->color));
    }

    #[Route(path: '/api/_action/content-system/layout/label/assign', name: 'api.action.content_system.layout.label.assign', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['content_layout:update']], methods: [Request::METHOD_POST])]
    public function assign(
        #[MapRequestPayload(serializationContext: [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ContentLayoutLabelAssignRequest $payload,
    ): JsonResponse {
        if ($payload->label !== null) {
            return new JsonResponse($this->labelManager->createAndAssignLabel($payload->label->name, $payload->label->color, $payload->layoutIds));
        }

        return new JsonResponse($this->labelManager->assignLabel((string) $payload->labelId, $payload->layoutIds));
    }

    #[Route(path: '/api/_action/content-system/layout/label/unassign', name: 'api.action.content_system.layout.label.unassign', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['content_layout:update']], methods: [Request::METHOD_POST])]
    public function unassign(
        #[MapRequestPayload(serializationContext: [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ContentLayoutLabelUnassignRequest $payload,
    ): JsonResponse {
        return new JsonResponse($this->labelManager->unassignLabel($payload->labelId, $payload->layoutIds));
    }

    #[Route(path: '/api/_action/content-system/layout/label/{labelId}', name: 'api.action.content_system.layout.label.update', requirements: self::LABEL_ID, defaults: [PlatformRequest::ATTRIBUTE_ACL => ['content_layout:update']], methods: [Request::METHOD_PATCH])]
    public function update(
        string $labelId,
        #[MapRequestPayload(serializationContext: [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ContentLayoutLabelRequest $payload,
    ): JsonResponse {
        return new JsonResponse($this->labelManager->updateLabel($labelId, $payload->name, $payload->color));
    }

    #[Route(path: '/api/_action/content-system/layout/label/{labelId}', name: 'api.action.content_system.layout.label.delete', requirements: self::LABEL_ID, defaults: [PlatformRequest::ATTRIBUTE_ACL => ['content_layout:update']], methods: [Request::METHOD_DELETE])]
    public function delete(string $labelId): Response
    {
        $this->labelManager->deleteLabel($labelId);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
