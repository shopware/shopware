<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Loader;

use GuzzleHttp\Client;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Api\OAuth\OAuthResource;
use Shopware\Core\Framework\App\AppSecretResolver;
use Shopware\Core\Framework\App\Hmac\RequestSigner;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * @experimental stableVersion:v6.8.0
 *
 * Executes app MCP capability calls (tools, prompts, resources). For external URLs, uses
 * HMAC-signed HTTP POST to the app's webhook URL. For internal paths (starting with '/'),
 * dispatches a Symfony subrequest so app scripts at /api/script/{path} can serve capability
 * logic without an external server.
 */
#[Package('framework')]
class AppMcpCapabilityExecutor
{
    /**
     * An app decides how long its error detail is, so the log keeps only this many characters of it.
     */
    public const MAX_LOGGED_ERROR_LENGTH = 1000;

    /**
     * The redaction only runs on this many characters of a message, so a large error body (an HTML page) cannot make
     * the regular expressions slow. It leaves room for redactions that shorten the text before the final cut.
     */
    private const MAX_REDACTED_ERROR_LENGTH = 4 * self::MAX_LOGGED_ERROR_LENGTH;
    private const SCRIPT_ROUTE = 'api.script_endpoint';

    /**
     * @internal
     */
    public function __construct(
        private readonly Client $client,
        private readonly string $shopUrl,
        private readonly ShopIdProvider $shopIdProvider,
        private readonly int $timeout,
        private readonly LoggerInterface $logger,
        private readonly KernelInterface $kernel,
        private readonly RequestStack $requestStack,
        private readonly RouterInterface $router,
        private readonly AppSecretResolver $secretResolver,
    ) {
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function execute(string $capabilityName, string $appName, string $url, array $arguments, string $appVersion = '0.0.0'): string
    {
        if (str_starts_with($url, '/')) {
            return $this->executeSubRequest($capabilityName, $url, $arguments);
        }

        $appSecret = $this->secretResolver->resolve($appName);

        $payload = Json::encode([
            'tool' => $capabilityName,
            'arguments' => $arguments,
            'source' => [
                'url' => $this->shopUrl,
                'shopId' => $this->shopIdProvider->getShopId()->id,
                'appVersion' => $appVersion,
            ],
        ]);

        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];

        if ($appSecret !== null) {
            $headers[RequestSigner::SHOPWARE_SHOP_SIGNATURE] = (new RequestSigner())->signPayload($payload, $appSecret);
        }

        try {
            $response = $this->client->post($url, [
                'body' => $payload,
                'headers' => $headers,
                'timeout' => $this->timeout,
                // handleResponse() checks the status; a Guzzle exception would only carry the URL and the truncated body
                'http_errors' => false,
            ]);

            $this->logger->debug('App MCP capability executed', [
                'capability' => $capabilityName,
                'url' => $this->loggableUrl($url),
                'statusCode' => $response->getStatusCode(),
            ]);

            return $this->handleResponse($capabilityName, $url, $response->getStatusCode(), $response->getBody()->getContents());
        } catch (\Throwable $e) {
            $this->logger->error('App MCP capability execution failed', [
                'capability' => $capabilityName,
                'url' => $this->loggableUrl($url),
                'error' => $this->loggableMessage($e->getMessage()),
            ]);

            // The exception message can name internal hosts, proxies or TLS details, so it stays in the log.
            return $this->appFailure(\sprintf('App capability "%s" could not be reached.', $capabilityName));
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function executeSubRequest(string $capabilityName, string $url, array $arguments): string
    {
        $parent = $this->requestStack->getCurrentRequest();
        if ($parent === null) {
            return Json::encode(['success' => false, 'error' => 'No active request context']);
        }

        try {
            $route = $this->router->match($url);

            $server = [];
            if ($parent->headers->has('Authorization')) {
                $server['HTTP_AUTHORIZATION'] = $parent->headers->get('Authorization');
            }
            $server['CONTENT_TYPE'] = 'application/json';

            $body = Json::encode(['arguments' => $arguments]);
            $subRequest = Request::create($url, 'POST', [], [], [], $server, $body);
            $subRequest->attributes->add($route);

            // lets an app script subrequest accept the MCP-bound token of the parent, see ApiAuthenticationListener.
            // Only the script route: `url` in mcp.xml may name any Admin API route.
            $resource = $parent->attributes->get(OAuthResource::REQUEST_ATTRIBUTE);
            if (\is_string($resource) && $resource !== '' && ($route['_route'] ?? null) === self::SCRIPT_ROUTE) {
                $subRequest->attributes->set(OAuthResource::SUBREQUEST_ATTRIBUTE, $resource);
            }

            if ($parent->attributes->get(PlatformRequest::ATTRIBUTE_OAUTH_PRE_AUTHENTICATED, false)) {
                $subRequest->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_ACCESS_TOKEN_ID, $parent->attributes->get(PlatformRequest::ATTRIBUTE_OAUTH_ACCESS_TOKEN_ID));
                $subRequest->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, $parent->attributes->get(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID));
                $subRequest->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_PRE_AUTHENTICATED, true);
            }

            $response = $this->kernel->handle($subRequest, HttpKernelInterface::SUB_REQUEST);

            $this->logger->debug('App MCP capability executed via subrequest', [
                'capability' => $capabilityName,
                'url' => $this->loggableUrl($url),
                'statusCode' => $response->getStatusCode(),
            ]);

            return $this->handleResponse($capabilityName, $url, $response->getStatusCode(), (string) $response->getContent());
        } catch (\Throwable $e) {
            $this->logger->error('App MCP capability subrequest execution failed', [
                'capability' => $capabilityName,
                'url' => $this->loggableUrl($url),
                'error' => $this->loggableMessage($e->getMessage()),
            ]);

            // The exception message can carry SQL or other internals, so it stays in the log.
            return $this->appFailure(\sprintf('App capability "%s" internal execution failed.', $capabilityName));
        }
    }

    /**
     * Turns an error response of the app into a failure envelope with the `app_error` code, so the caller
     * reports a failed call instead of passing the error body on as a result.
     */
    private function handleResponse(string $capabilityName, string $url, int $statusCode, string $body): string
    {
        $decoded = json_decode($body, true);

        if ($statusCode < 200 || $statusCode >= 300) {
            // The app answered with the failure envelope itself, its message and code are meant for the client.
            if (\is_array($decoded) && ($decoded['success'] ?? null) === false) {
                return $body;
            }

            // Shopware's error response puts the exception message into `detail`, which can carry SQL or
            // other internals, so the detail of an error response stays in the log for every status.
            // A body without that detail (HTML, plain text or the app's own JSON) is logged as it is.
            $this->logger->error('App MCP capability returned an error response', [
                'capability' => $capabilityName,
                'url' => $this->loggableUrl($url),
                'statusCode' => $statusCode,
                'error' => $this->loggableMessage($this->errorDetail($decoded) ?? $body),
            ]);

            return $this->appFailure(\sprintf('App capability "%s" failed with HTTP status %d.', $capabilityName, $statusCode));
        }

        if (trim($body) === '') {
            $this->logger->error('App MCP capability returned an empty response', [
                'capability' => $capabilityName,
                'url' => $this->loggableUrl($url),
                'statusCode' => $statusCode,
            ]);

            return $this->appFailure(\sprintf('App capability "%s" returned an empty response with HTTP status %d.', $capabilityName, $statusCode));
        }

        if (\is_array($decoded) && !\array_key_exists('success', $decoded)) {
            $this->logger->warning('App MCP capability response does not follow the response convention (missing "success" key)', [
                'capability' => $capabilityName,
                'url' => $this->loggableUrl($url),
            ]);
        }

        return $body;
    }

    /**
     * The `detail` (or `title`) of the first entry of Shopware's `{"errors": [...]}` response, which an
     * app script answers with when it fails. Only for the log, never for the client.
     */
    private function errorDetail(mixed $decoded): ?string
    {
        $error = \is_array($decoded) && \is_array($decoded['errors'] ?? null) ? ($decoded['errors'][0] ?? null) : null;
        if (!\is_array($error)) {
            return null;
        }

        foreach (['detail', 'title'] as $key) {
            if (\is_string($error[$key] ?? null) && $error[$key] !== '') {
                return $error[$key];
            }
        }

        return null;
    }

    private function appFailure(string $message): string
    {
        return Json::encode([
            'success' => false,
            'error' => $message,
            'code' => McpToolError::APP_ERROR,
        ]);
    }

    /**
     * The URL of an app endpoint without user info, query and fragment, which can carry credentials or tokens.
     */
    private function loggableUrl(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return '[invalid url]';
        }

        if (!isset($parts['host'])) {
            return $parts['path'] ?? '';
        }

        return ($parts['scheme'] ?? 'https') . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . ($parts['path'] ?? '');
    }

    /**
     * An error message an app or an HTTP client produced, for the log: URLs lose their credentials and query,
     * credentials and email addresses are replaced, control characters cannot forge log lines, and the length is
     * bounded.
     */
    private function loggableMessage(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }

        $truncated = mb_strlen($message) > self::MAX_REDACTED_ERROR_LENGTH;
        if ($truncated) {
            $message = mb_substr($message, 0, self::MAX_REDACTED_ERROR_LENGTH);
        }

        $message = (string) preg_replace_callback(
            '~\\b[a-z][a-z0-9+.\\-]*://[^\\s"\'<>]+~i',
            fn (array $match): string => $this->loggableUrl($match[0]),
            $message,
        );
        $message = (string) preg_replace('#\\b(Bearer|Basic)\\s+[A-Za-z0-9._~+/=\\-]+#i', '$1 [redacted]', $message);
        // Header values have any scheme and can hold spaces, so everything up to the end of the line goes.
        $message = $this->redactCredentialValues(
            $message,
            '(?:proxy-)?authorization|(?:set-)?cookie',
            '[^\\r\\n]+',
        );
        $message = $this->redactCredentialValues(
            $message,
            '[\\w-]*?(?:password|passwd|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|signature|credentials?)',
            '[^\\s"\',;&)\\]}]+',
        );
        $message = (string) preg_replace('~[A-Z0-9._%+\\-]+@[A-Z0-9.\\-]+\\.[A-Z]{2,}~i', '[email]', $message);
        $message = (string) preg_replace('~[\\x00-\\x1F\\x7F]+~', ' ', $message);

        if ($truncated || mb_strlen($message) > self::MAX_LOGGED_ERROR_LENGTH) {
            $message = mb_substr($message, 0, self::MAX_LOGGED_ERROR_LENGTH) . ' [truncated]';
        }

        return $message;
    }

    /**
     * Replaces the value after `key: `, `key=` or `key => ` for every key that matches $keyPattern, also in a quoted
     * key, an escaped JSON string (`\"key\":\"value\"`) or a printed array (`[key] => value`). A quoted value is
     * replaced up to its closing quote, or to the end when the quote is not closed, so spaces and commas inside it
     * cannot leave a part of it behind. Only one branch of the quoted value can take a backslash, so an unclosed quote
     * cannot make the expression backtrack.
     */
    private function redactCredentialValues(string $message, string $keyPattern, string $unquotedValuePattern): string
    {
        return (string) preg_replace_callback(
            '~\\b(' . $keyPattern . ')((?:\\\\?["\'])?\\]?\\s*(?:=>|[:=])\\s*)(?:(\\\\?["\'])(?:\\\\(?:.|\\z)|(?!\\3)[^\\\\])*?(?:\\3|\\z)|' . $unquotedValuePattern . ')~is',
            static fn (array $match): string => $match[1] . $match[2]
                . (($match[3] ?? '') !== '' ? $match[3] . '[redacted]' . $match[3] : '[redacted]'),
            $message,
        );
    }
}
