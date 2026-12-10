<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Authentication;

use Doctrine\DBAL\Exception\ConnectionException;
use League\OAuth2\Server\Exception\OAuthServerException;
use Mcp\Schema\JsonRpc\Error;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\ShopwareException;
use Shopware\Core\PlatformRequest;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 *
 * @experimental stableVersion:v6.8.0
 *
 * Converts exceptions thrown on the MCP endpoint into JSON-RPC error responses,
 * so MCP clients receive a parseable error instead of an HTML page.
 * A Shopware exception also puts its error code into `error.data.errorCode`.
 *
 * Without this, a 401 from a wrong access key causes some clients to fall back
 * to non-standard endpoints (e.g. POST /register), making the real error invisible.
 *
 * A 401 on the Admin API endpoint also carries `WWW-Authenticate` pointing to the protected resource
 * metadata (RFC 9728), which is how MCP clients discover the OAuth authorization server.
 */
#[Package('framework')]
class McpExceptionListener implements EventSubscriberInterface
{
    // Not covered by the MCP SDK's Error constants — defined here for clarity.
    public const CODE_UNAUTHORIZED = -32001;
    public const CODE_RATE_LIMITED = -32029;
    private const MCP_ROUTE_NAME = 'api.mcp.endpoint';
    private const STORE_API_MCP_ROUTE_NAME = 'store-api.mcp.endpoint';

    // Must run before Symfony's default exception listener (priority 0) so we intercept before an HTML error page is rendered.
    private const PRIORITY = 10;

    /**
     * Some MCP clients (e.g. Cursor) fall back to POST {origin}/register when the primary
     * connection fails, expecting a JSON OAuth error response. Without this, they get a
     * Symfony HTML 404 (or a redirect to a customer-register storefront page) which they
     * cannot parse, hiding the real error. POST is used as the gate because browser
     * navigation to a register page is GET, so POST + /register is a strong signal of an
     * OAuth client registration attempt.
     */
    private const OAUTH_FALLBACK_PATH = '/register';

    private const HEADER_SECRET_ACCESS_KEY = 'sw-secret-access-key';

    public function __construct(
        private readonly McpOAuthMetadata $oauthMetadata,
        private readonly bool $debug = false,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onException', self::PRIORITY],
        ];
    }

    public function onException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();

        if (\in_array($request->attributes->get('_route'), [self::MCP_ROUTE_NAME, self::STORE_API_MCP_ROUTE_NAME], true)) {
            $this->handleMcpException($event);

            return;
        }

        if ($request->getPathInfo() === self::OAUTH_FALLBACK_PATH && $request->getMethod() === 'POST') {
            $event->setResponse(new JsonResponse([
                'error' => 'invalid_client',
                'error_description' => 'Authentication failed. Configure your MCP client with the correct Admin API integration credentials for /api/_mcp or Store API sales-channel credentials for /store-api/_mcp.',
            ], Response::HTTP_UNAUTHORIZED));

            return;
        }
    }

    private function handleMcpException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        $message = $exception->getMessage();

        if (!$this->debug && $exception instanceof ConnectionException) {
            $message = Response::$statusTexts[Response::HTTP_INTERNAL_SERVER_ERROR];
        }

        if ($exception instanceof OAuthServerException) {
            // OAuth errors (missing, invalid, or expired bearer token) do not implement getStatusCode()
            $httpCode = $exception->getHttpStatusCode();

            if ($exception->getHint() !== null) {
                // the hint names the actual cause, e.g. a missing Authorization header or an expired token
                $message .= ' ' . $exception->getHint();
            }
        } else {
            $httpCode = method_exists($exception, 'getStatusCode') ? $exception->getStatusCode() : Response::HTTP_INTERNAL_SERVER_ERROR;
        }

        $error = new Error(
            id: '',
            code: $this->toJsonRpcCode($httpCode),
            message: $message,
            // the JSON-RPC code is coarse, so a client tells e.g. a switched off endpoint from a missing one by this code
            data: $exception instanceof ShopwareException ? ['errorCode' => $exception->getErrorCode()] : null,
        );

        $response = new JsonResponse($error->jsonSerialize(), $httpCode);

        if ($httpCode === Response::HTTP_UNAUTHORIZED && $event->getRequest()->attributes->get('_route') === self::MCP_ROUTE_NAME) {
            $response->headers->set('WWW-Authenticate', $this->buildBearerChallenge($event->getRequest()));
        }

        $event->setResponse($response);
    }

    /**
     * RFC 6750 section 3: a request without any credentials gets the challenge without an error code.
     */
    private function buildBearerChallenge(Request $request): string
    {
        $parameters = [];

        $hasCredentials = $request->headers->has('Authorization')
            || $request->headers->has(PlatformRequest::HEADER_ACCESS_KEY)
            || $request->headers->has(self::HEADER_SECRET_ACCESS_KEY);

        if ($hasCredentials) {
            $parameters[] = 'error="invalid_token"';
        }

        // the URL keeps the request's query, so escape it for the quoted-string (RFC 9110 §5.6.4)
        $metadataUrl = addcslashes($this->oauthMetadata->getProtectedResourceMetadataUrl($request), '"\\');
        $parameters[] = 'resource_metadata="' . $metadataUrl . '"';

        return 'Bearer ' . implode(', ', $parameters);
    }

    private function toJsonRpcCode(int $httpCode): int
    {
        return match (true) {
            $httpCode === Response::HTTP_UNAUTHORIZED, $httpCode === Response::HTTP_FORBIDDEN => self::CODE_UNAUTHORIZED,
            $httpCode === Response::HTTP_TOO_MANY_REQUESTS => self::CODE_RATE_LIMITED,
            $httpCode >= Response::HTTP_BAD_REQUEST && $httpCode < Response::HTTP_INTERNAL_SERVER_ERROR => Error::INVALID_REQUEST,
            default => Error::SERVER_ERROR,
        };
    }
}
