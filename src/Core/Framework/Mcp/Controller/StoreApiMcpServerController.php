<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Controller;

use Mcp\Exception\SessionStoreException;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Server;
use Mcp\Server\Session\SessionStoreInterface;
use Mcp\Server\Stateless\StatelessProtocol;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Http\McpHttpTransportFactory;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\Framework\Mcp\McpProtocolEra;
use Shopware\Core\Framework\Mcp\McpServerInstructions;
use Shopware\Core\Framework\Mcp\Notification\McpListChangedNotificationSet;
use Shopware\Core\Framework\Mcp\Notification\McpListChangedNotifier;
use Shopware\Core\Framework\Mcp\RateLimit\McpRateLimiter;
use Shopware\Core\Framework\Mcp\Session\McpSessionIdValidator;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\Framework\Util\Exception\JsonDecodingException;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * @experimental stableVersion:v6.8.0
 *
 * Store API entry point for the MCP protocol over HTTP.
 * This endpoint uses the normal Store API sales-channel access key and
 * sales-channel context token instead of Admin API OAuth/integration keys.
 *
 * The endpoint is switched on or off per sales channel with the system config value
 * {@see self::CONFIG_KEY_ENABLED}, off by default. The sales channel access key is public,
 * so the merchant decides per sales channel whether agents may connect at all. A sales
 * channel without its own value uses the value for all sales channels. A disabled sales
 * channel gets a 404 before the session ID check, the rate limiter and the protocol run.
 *
 * No per-integration allowlist is applied here. The Admin API MCP endpoint
 * restricts capabilities per integration/user via McpAllowlistProvider, but
 * on an enabled sales channel any authenticated client can access all
 * registered Store API MCP capabilities.
 */
#[Package('framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]])]
class StoreApiMcpServerController
{
    public const CONFIG_KEY_ENABLED = 'core.mcp.storeApiEnabled';

    /**
     * @internal
     *
     * $server is nullable because it is injected via nullOnInvalid(): when the MCP bundle is absent
     * it resolves to null (as do the HTTP factories the transport factory wraps). Once MCP is
     * stable (v6.8.0) remove the nullable type and the null guard in handle().
     */
    public function __construct(
        private readonly ?Server $server,
        private readonly McpHttpTransportFactory $transportFactory,
        private readonly McpRateLimiter $rateLimiter,
        private readonly McpSessionIdValidator $sessionIdValidator,
        private readonly SystemConfigService $systemConfigService,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?McpListChangedNotifier $listChangedNotifier = null,
        private readonly ?SessionStoreInterface $sessionStore = null,
    ) {
    }

    #[Route(
        path: '/store-api/_mcp',
        name: 'store-api.mcp.endpoint',
        defaults: ['auth_required' => true],
        methods: [Request::METHOD_GET, Request::METHOD_POST, Request::METHOD_DELETE, Request::METHOD_OPTIONS],
    )]
    public function handle(Request $request): Response
    {
        if ($this->server === null || !$this->transportFactory->isAvailable()) {
            return new Response(null, Response::HTTP_NOT_FOUND);
        }

        $this->ensureEnabledForSalesChannel($request);

        $this->sessionIdValidator->validate($request);
        $this->rateLimiter->enforceForStoreApi($request);

        if ($this->deletesUnknownSession($request)) {
            return $this->transportFactory->createResponse(
                $this->server->run($this->transportFactory->createTransport($request, sessionNotFound: true)),
            );
        }

        $this->logger?->debug('Store API MCP request', [
            'method' => $request->getMethod(),
            'clientIp' => $request->getClientIp(),
        ]);

        if (($declined = $this->declineListen($request)) !== null) {
            return $declined;
        }

        $psrResponse = $this->server->run($this->transportFactory->createTransport($request));
        $this->flushPendingToolsListChanged($request);

        $response = $this->transportFactory->createResponse($psrResponse);
        McpServerInstructions::applyToStatelessDiscover($request, $response);

        return $response;
    }

    /**
     * Fails closed: without a resolved sales channel context there is no sales channel to ask.
     */
    private function ensureEnabledForSalesChannel(Request $request): void
    {
        $salesChannelContext = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);

        if (!$salesChannelContext instanceof SalesChannelContext
            || !$this->systemConfigService->getBool(self::CONFIG_KEY_ENABLED, $salesChannelContext->getSalesChannelId())
        ) {
            throw McpException::storeApiDisabled();
        }
    }

    /**
     * The Store API server has no notification bus and announces no list changes, so a
     * `subscriptions/listen` stream can never carry anything. mcp/sdk 0.9 still holds such a stream,
     * and the PHP worker with it, for the whole subscription lifetime. It is answered here like a
     * method the server does not serve, before a stream is opened.
     *
     * @todo Remove once mcp/sdk is raised to ^0.10.0, which ends a listen stream that can carry
     *       nothing right after its acknowledgment (https://github.com/modelcontextprotocol/php-sdk/pull/618).
     */
    private function declineListen(Request $request): ?JsonResponse
    {
        if (!$request->isMethod(Request::METHOD_POST) || !McpProtocolEra::isStateless($request)) {
            return null;
        }

        try {
            $message = Json::decodeToArray($request->getContent());
        } catch (JsonDecodingException) {
            return null;
        }

        if (($message['method'] ?? null) !== StatelessProtocol::LISTEN_METHOD) {
            return null;
        }

        $id = $message['id'] ?? null;
        $error = Error::forMethodNotFound(
            'The Store API MCP server publishes no notifications, so it does not serve subscriptions/listen.',
            \is_string($id) || \is_int($id) ? $id : null,
        );

        return new JsonResponse($error, Response::HTTP_NOT_FOUND);
    }

    /**
     * The SDK answers a DELETE without checking its session store, and `McpSessionCleanupSubscriber`
     * then drops the cached results and toolsets of the named session. Session ids are not scoped per
     * endpoint in those tables, so a DELETE here must not end a session of the Admin API endpoint.
     */
    private function deletesUnknownSession(Request $request): bool
    {
        $sessionId = $request->headers->get(PlatformRequest::HEADER_MCP_SESSION_ID) ?? '';
        if ($this->sessionStore === null || !$request->isMethod(Request::METHOD_DELETE) || !Uuid::isValid($sessionId)) {
            return false;
        }

        try {
            return !$this->sessionStore->exists(Uuid::fromString($sessionId));
        } catch (SessionStoreException) {
            return true;
        }
    }

    /**
     * Emits a tools/listChanged for the current store-api session when a tool asked for it (e.g.
     * shopware-toolset-enable). Runs after {@see Server::run()} has persisted the SDK session, so
     * the queued notification is not overwritten and the client drains it on its next poll.
     */
    private function flushPendingToolsListChanged(Request $request): void
    {
        if ($this->listChangedNotifier === null) {
            return;
        }

        if (!$request->attributes->getBoolean(McpListChangedNotifier::PENDING_TOOLS_LIST_CHANGED_ATTRIBUTE)) {
            return;
        }

        $sessionId = $request->headers->get('Mcp-Session-Id') ?? '';
        if ($sessionId === '') {
            return;
        }

        $this->listChangedNotifier->notifySession(
            $sessionId,
            new McpListChangedNotificationSet(tools: true, resources: false, prompts: false),
        );
    }
}
