<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutAssigner;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutCopier;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutDefaultChanger;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutDeleter;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * The copy, the delete, the assignment and the default action of the Layout overview of the Experience Studio, see
 * {@see LayoutCopier}, {@see LayoutDeleter}, {@see LayoutAssigner} and {@see LayoutDefaultChanger}.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Api\ContentLayoutManagementControllerTest
 */
#[Package('framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
readonly class ContentLayoutManagementController
{
    private const LAYOUT_ID = ['layoutId' => '[0-9a-f]{32}'];

    /**
     * @internal
     */
    public function __construct(
        private LayoutCopier $layoutCopier,
        private LayoutDeleter $layoutDeleter,
        private LayoutAssigner $layoutAssigner,
        private LayoutDefaultChanger $layoutDefaultChanger,
    ) {
    }

    #[Route(path: '/api/_action/content-system/layout/{layoutId}/copy', name: 'api.action.content_system.layout.copy', requirements: self::LAYOUT_ID, defaults: [PlatformRequest::ATTRIBUTE_ACL => ['content_layout:read', 'content_layout:create']], methods: [Request::METHOD_POST])]
    public function copy(string $layoutId, Context $context): JsonResponse
    {
        return new JsonResponse($this->layoutCopier->copy($layoutId, $context));
    }

    #[Route(path: '/api/_action/content-system/layout/{layoutId}', name: 'api.action.content_system.layout.delete', requirements: self::LAYOUT_ID, defaults: [PlatformRequest::ATTRIBUTE_ACL => ['content_layout:delete']], methods: [Request::METHOD_DELETE])]
    public function delete(
        string $layoutId,
        Context $context,
        #[MapQueryParameter(options: ['min_range' => 0], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ?int $landingPageCount = null,
    ): Response {
        $this->layoutDeleter->delete($layoutId, $context, $landingPageCount);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route(path: '/api/_action/content-system/layout/{layoutId}/assignments', name: 'api.action.content_system.layout.assignments', requirements: self::LAYOUT_ID, defaults: [PlatformRequest::ATTRIBUTE_ACL => ['content_layout:read']], methods: [Request::METHOD_POST])]
    public function changeAssignments(
        string $layoutId,
        #[MapRequestPayload(serializationContext: [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ContentLayoutAssignmentRequest $payload,
        Context $context,
    ): Response {
        $this->layoutAssigner->changeAssignments($layoutId, $payload->assign, $payload->unassign, $context);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route(path: '/api/_action/content-system/layout/{layoutId}/default', name: 'api.action.content_system.layout.default.kept', requirements: self::LAYOUT_ID, defaults: [PlatformRequest::ATTRIBUTE_ACL => ['content_layout:read']], methods: [Request::METHOD_GET])]
    public function loadKeptDefaults(string $layoutId, Context $context): JsonResponse
    {
        return new JsonResponse(['keptDefaults' => $this->layoutDefaultChanger->loadKeptDefaults($layoutId, $context)]);
    }

    #[Route(path: '/api/_action/content-system/layout/{layoutId}/default', name: 'api.action.content_system.layout.default', requirements: self::LAYOUT_ID, defaults: [PlatformRequest::ATTRIBUTE_ACL => ['content_layout:update', 'system_config:update', 'system_config:create']], methods: [Request::METHOD_POST])]
    public function makeDefault(string $layoutId): Response
    {
        $this->layoutDefaultChanger->makeDefault($layoutId);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
