<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutCreator;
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
 * The create action of the Layout overview of the Experience Studio: a product template, a category template, or a
 * page together with the inactive landing page that shows it, see {@see LayoutCreator}.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Api\ContentLayoutCreateControllerTest
 */
#[Package('framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
readonly class ContentLayoutCreateController
{
    /**
     * @internal
     */
    public function __construct(private LayoutCreator $layoutCreator)
    {
    }

    #[Route(path: '/api/_action/content-system/layout/create', name: 'api.action.content_system.layout.create', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['content_layout:create']], methods: [Request::METHOD_POST])]
    public function create(
        #[MapRequestPayload(serializationContext: [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ContentLayoutCreateRequest $payload,
        Context $context,
    ): JsonResponse {
        if ($payload->kind === ContentLayoutCreateRequest::KIND_PAGE) {
            return new JsonResponse($this->layoutCreator->createPage($payload->name, (string) $payload->url, $payload->salesChannelIds ?? [], $context));
        }

        return new JsonResponse([
            'id' => $this->layoutCreator->createTemplate($payload->name, $payload->kind, $context),
            'landingPageId' => null,
        ]);
    }
}
