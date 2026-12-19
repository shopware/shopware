<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Cors;

use Mcp\Schema\Wire\McpHeader;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;

/**
 * @internal
 */
#[Package('framework')]
final class CoreCorsHeaderProvider implements CorsHeaderProviderInterface
{
    /**
     * The MCP headers must be part of the global lists because preflight requests are answered
     * before routing, so the target route (e.g. the MCP endpoints) is unknown at that point.
     */
    private const DEFAULT_HEADERS = [
        'Content-Type',
        'Authorization',
        PlatformRequest::HEADER_CONTEXT_TOKEN,
        PlatformRequest::HEADER_ACCESS_KEY,
        PlatformRequest::HEADER_LANGUAGE_ID,
        PlatformRequest::HEADER_VERSION_ID,
        PlatformRequest::HEADER_INHERITANCE,
        PlatformRequest::HEADER_INDEXING_BEHAVIOR,
        PlatformRequest::HEADER_INCLUDE_SEO_URLS,
        PlatformRequest::HEADER_MCP_SESSION_ID,
        PlatformRequest::HEADER_MCP_PROTOCOL_VERSION,
    ];

    /**
     * The stateless MCP era requires these request headers on every request, so a browser client can only
     * send them when the preflight allows them. They are request headers only, so they are not exposed.
     */
    private const MCP_REQUEST_HEADERS = [
        McpHeader::METHOD,
        McpHeader::NAME,
    ];

    public function provide(CorsHeaders $headers): void
    {
        $headers->addAllowed(...self::DEFAULT_HEADERS);
        $headers->addAllowed(...self::MCP_REQUEST_HEADERS);
        // request header only: browser-based headless frontends send their test session token in it
        $headers->addAllowed(CheckoutTestMode::HEADER);
        $headers->addExposed(...self::DEFAULT_HEADERS);
        // not CORS-safelisted, so a browser client could not read the wait time of a 429 response otherwise
        $headers->addExposed('Retry-After');

        // A 401 from the Admin API MCP endpoint names its OAuth protected resource metadata here, so a
        // browser client must be able to read it to discover the authorization server.
        $headers->addExposed('WWW-Authenticate');
    }
}
