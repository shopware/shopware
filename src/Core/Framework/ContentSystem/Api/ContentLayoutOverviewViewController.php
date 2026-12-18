<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewViewStore;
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
 * The saved views of the Layout overview of the Experience Studio, see {@see LayoutOverviewViewStore}. Each route
 * requires only `content_layout:read`: a saved view changes no layout, it only stores how its user reads the
 * Overview. What a caller may do with a view depends on who created it, and the store decides that from the user of
 * the request, never from the body.
 *
 * Sharing a view needs more: every user reads a shared view, so only a user who can change layouts, the editor role
 * of the Experience Studio with {@see self::SHARE_PRIVILEGE}, makes a view shared. A user who can only view the
 * Overview saves personal views.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Api\ContentLayoutOverviewViewControllerTest
 */
#[Package('framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID], PlatformRequest::ATTRIBUTE_ACL => ['content_layout:read']])]
readonly class ContentLayoutOverviewViewController
{
    private const PATH = '/api/_action/content-system/layout/overview-view';

    private const VIEW_ID = ['viewId' => '[0-9a-f]{32}'];

    private const SHARE_PRIVILEGE = 'content_layout:update';

    /**
     * @internal
     */
    public function __construct(private LayoutOverviewViewStore $viewStore)
    {
    }

    #[Route(path: self::PATH, name: 'api.action.content_system.layout.overview_view.list', methods: [Request::METHOD_GET])]
    public function list(Context $context): JsonResponse
    {
        return new JsonResponse(['views' => $this->viewStore->list($this->getUserId($context))]);
    }

    #[Route(path: self::PATH, name: 'api.action.content_system.layout.overview_view.create', methods: [Request::METHOD_POST])]
    public function create(
        #[MapRequestPayload(serializationContext: [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ContentLayoutOverviewViewRequest $payload,
        Context $context,
    ): JsonResponse {
        $userId = $this->getUserId($context);

        if ($userId === null) {
            throw ContentSystemException::layoutOverviewViewRequiresUser();
        }

        return new JsonResponse($this->viewStore->create($payload->name, $payload->shared, $payload->state, $userId, mayShare: $context->isAllowed(self::SHARE_PRIVILEGE)));
    }

    #[Route(path: self::PATH . '/{viewId}', name: 'api.action.content_system.layout.overview_view.update', requirements: self::VIEW_ID, methods: [Request::METHOD_PATCH])]
    public function update(
        string $viewId,
        #[MapRequestPayload(serializationContext: [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ContentLayoutOverviewViewUpdateRequest $payload,
        Context $context,
    ): JsonResponse {
        return new JsonResponse($this->viewStore->update(
            $viewId,
            $this->getUserId($context),
            $payload->name,
            $payload->shared,
            $payload->state,
            mayShare: $context->isAllowed(self::SHARE_PRIVILEGE),
        ));
    }

    #[Route(path: self::PATH . '/{viewId}', name: 'api.action.content_system.layout.overview_view.delete', requirements: self::VIEW_ID, methods: [Request::METHOD_DELETE])]
    public function delete(string $viewId, Context $context): Response
    {
        $this->viewStore->delete($viewId, $this->getUserId($context));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    private function getUserId(Context $context): ?string
    {
        $source = $context->getSource();

        return $source instanceof AdminApiSource ? $source->getUserId() : null;
    }
}
