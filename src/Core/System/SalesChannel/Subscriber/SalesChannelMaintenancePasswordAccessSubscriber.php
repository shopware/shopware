<?php declare(strict_types=1);

namespace Shopware\Core\System\SalesChannel\Subscriber;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\Event\MaintenanceModeRequestEvent;
use Shopware\Core\Framework\Routing\SessionContextTokenAccessor;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Maintenance\MaintenancePasswordService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Allows clients whose session (Storefront) or context token (Store API) holds a valid maintenance password grant,
 * so every maintenance decision (routing, HTTP cache) treats them like an allowlisted client.
 *
 * @internal
 */
#[Package('discovery')]
class SalesChannelMaintenancePasswordAccessSubscriber implements EventSubscriberInterface
{
    private const ATTRIBUTE_GRANTED = '_sw_maintenance_password_granted';

    public function __construct(
        private readonly MaintenancePasswordService $maintenancePasswordService,
        private readonly SalesChannelContextPersister $contextPersister,
    ) {
    }

    /**
     * @return array<string, string|array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            MaintenanceModeRequestEvent::class => 'allowGrantedClient',
            // must run before the session listener saves the session, the HTTP cache decision comes after that
            KernelEvents::RESPONSE => ['rememberGrant', 0],
        ];
    }

    public function allowGrantedClient(MaintenanceModeRequestEvent $event): void
    {
        if (!$event->isClientAllowed() && $this->isGranted($event->getRequest())) {
            $event->allowClient();
        }
    }

    /**
     * Evaluates the grant while the session is still open, so the HTTP cache, which decides after the session
     * was saved, gets the same answer.
     */
    public function rememberGrant(ResponseEvent $event): void
    {
        $this->storeGrantDecision($event->getRequest());
    }

    private function isGranted(Request $request): bool
    {
        $this->storeGrantDecision($request);

        return $request->attributes->getBoolean(self::ATTRIBUTE_GRANTED);
    }

    private function storeGrantDecision(Request $request): void
    {
        if (!$request->attributes->has(self::ATTRIBUTE_GRANTED)) {
            $request->attributes->set(self::ATTRIBUTE_GRANTED, $this->hasValidGrant($request));
        }
    }

    private function hasValidGrant(Request $request): bool
    {
        $salesChannelId = (string) $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, '');
        $passwordHash = (string) $request->attributes->get(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD, '');

        if ($salesChannelId === '' || $passwordHash === '' || !$request->attributes->getBoolean(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE)) {
            return false;
        }

        $passwordGeneration = (string) $request->attributes->get(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD_GENERATION, '');

        return $this->maintenancePasswordService->isGrantValid($this->getSessionGrant($request, $salesChannelId), $salesChannelId, $passwordGeneration)
            || $this->maintenancePasswordService->isGrantValid($this->getContextTokenGrant($request, $salesChannelId), $salesChannelId, $passwordGeneration);
    }

    private function getSessionGrant(Request $request, string $salesChannelId): mixed
    {
        // Store API requests stay stateless unless they declare the session as their context source
        if ($this->isStoreApiRequest($request)
            && $request->headers->get(PlatformRequest::HEADER_CONTEXT_SOURCE) !== SessionContextTokenAccessor::CONTEXT_SOURCE_SESSION
        ) {
            return null;
        }

        // @phpstan-ignore shopware.unsafeRequestHasSession (The active maintenance gate must load the session grant.)
        if (!$request->hasSession()) {
            return null;
        }

        return $request->getSession()->get(MaintenancePasswordService::getSessionKey($salesChannelId));
    }

    private function getContextTokenGrant(Request $request, string $salesChannelId): mixed
    {
        $token = (string) $request->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN, '');
        if ($token === '') {
            return null;
        }

        $payload = $this->contextPersister->load($token, $salesChannelId);
        if (($payload['expired'] ?? true) === true) {
            return null;
        }

        return $payload[MaintenancePasswordService::CONTEXT_PAYLOAD_KEY] ?? null;
    }

    private function isStoreApiRequest(Request $request): bool
    {
        $routeScopes = $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, []);

        return \is_array($routeScopes) && \in_array(StoreApiRouteScope::ID, $routeScopes, true);
    }
}
