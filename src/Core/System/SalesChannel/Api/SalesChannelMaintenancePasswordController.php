<?php declare(strict_types=1);

namespace Shopware\Core\System\SalesChannel\Api;

use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Maintenance\MaintenancePasswordService;
use Shopware\Core\System\SalesChannel\SalesChannelException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal
 */
#[Package('discovery')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class SalesChannelMaintenancePasswordController extends AbstractController
{
    public function __construct(private readonly MaintenancePasswordService $maintenancePasswordService)
    {
    }

    #[Route(
        path: '/api/_action/sales-channel/{salesChannelId}/maintenance-password',
        name: 'api.action.sales-channel.maintenance-password.status',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['sales_channel:read']],
        methods: [Request::METHOD_GET]
    )]
    public function status(Context $context, string $salesChannelId): JsonResponse
    {
        if (!$context->getSource() instanceof AdminApiSource) {
            throw SalesChannelException::maintenancePasswordInvalidSource();
        }

        // only the information whether a password is set leaves the server, never the hash itself
        return new JsonResponse([
            'isSet' => $this->maintenancePasswordService->isPasswordSet($salesChannelId, $context),
        ]);
    }

    #[Route(
        path: '/api/_action/sales-channel/{salesChannelId}/maintenance-password',
        name: 'api.action.sales-channel.maintenance-password',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['sales_channel:update']],
        methods: [Request::METHOD_POST]
    )]
    public function save(Request $request, Context $context, string $salesChannelId): Response
    {
        if (!$context->getSource() instanceof AdminApiSource) {
            throw SalesChannelException::maintenancePasswordInvalidSource();
        }

        $password = $request->toArray()['password'] ?? null;
        if (!\is_string($password)) {
            throw SalesChannelException::maintenancePasswordInvalidLength();
        }

        $this->maintenancePasswordService->setPassword($salesChannelId, $password, $context);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
