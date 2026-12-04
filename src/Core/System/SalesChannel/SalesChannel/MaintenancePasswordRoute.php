<?php declare(strict_types=1);

namespace Shopware\Core\System\SalesChannel\SalesChannel;

use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\ContextTokenResponse;
use Shopware\Core\System\SalesChannel\Extension\MaintenancePasswordRouteExtension;
use Shopware\Core\System\SalesChannel\Maintenance\MaintenancePasswordService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Stores a maintenance access grant on the context token, so headless clients can pass the maintenance mode.
 *
 * @internal
 */
#[Package('discovery')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]])]
class MaintenancePasswordRoute
{
    public function __construct(
        private readonly MaintenancePasswordService $maintenancePasswordService,
        private readonly SalesChannelContextPersister $contextPersister,
        private readonly RateLimiter $rateLimiter,
        private readonly ExtensionDispatcher $extensions,
    ) {
    }

    #[Route(
        path: '/store-api/maintenance/password',
        name: 'store-api.maintenance.password',
        defaults: [PlatformRequest::ATTRIBUTE_IS_ALLOWED_IN_MAINTENANCE => true],
        methods: [Request::METHOD_POST]
    )]
    public function authenticate(RequestDataBag $data, Request $request, SalesChannelContext $context): ContextTokenResponse
    {
        return $this->extensions->publish(
            name: MaintenancePasswordRouteExtension::NAME,
            extension: new MaintenancePasswordRouteExtension($data, $request, $context),
            function: $this->_authenticate(...),
        );
    }

    private function _authenticate(RequestDataBag $data, Request $request, SalesChannelContext $context): ContextTokenResponse
    {
        $salesChannelId = $context->getSalesChannelId();
        $limiterKey = Hasher::hash($salesChannelId . ':' . (string) $request->getClientIp());
        $this->rateLimiter->ensureAcceptedIfConfigured(RateLimiter::MAINTENANCE_PASSWORD, $limiterKey);

        // the attributes are only set by the sales channel authentication while the maintenance mode is active
        $passwordHash = (string) $request->attributes->get(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD, '');
        $passwordGeneration = (string) $request->attributes->get(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD_GENERATION, '');

        if ($passwordGeneration === '' || !$this->maintenancePasswordService->verifyPassword($data->getString('password'), $passwordHash)) {
            throw SalesChannelException::maintenancePasswordInvalid();
        }

        $this->contextPersister->save(
            $context->getToken(),
            [MaintenancePasswordService::CONTEXT_PAYLOAD_KEY => $this->maintenancePasswordService->createGrant($salesChannelId, $passwordGeneration)],
            $salesChannelId,
            $context->getCustomerId()
        );
        $this->rateLimiter->resetIfConfigured(RateLimiter::MAINTENANCE_PASSWORD, $limiterKey);

        return new ContextTokenResponse($context->getToken());
    }
}
