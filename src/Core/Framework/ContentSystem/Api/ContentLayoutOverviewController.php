<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewLoader;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The Layout overview of the Experience Studio: every content layout with its kind, status, last edit, usage and
 * defaults in one read, see {@see LayoutOverviewLoader}.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Api\ContentLayoutOverviewControllerTest
 */
#[Package('framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
readonly class ContentLayoutOverviewController
{
    /**
     * @internal
     */
    public function __construct(private LayoutOverviewLoader $overviewLoader)
    {
    }

    #[Route(path: '/api/_action/content-system/layout/overview', name: 'api.action.content_system.layout.overview', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['content_layout:read']], methods: [Request::METHOD_GET])]
    public function overview(Context $context): JsonResponse
    {
        return new JsonResponse(['items' => $this->overviewLoader->load($context)]);
    }
}
