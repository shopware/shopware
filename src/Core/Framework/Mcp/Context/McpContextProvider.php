<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Context;

use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @experimental stableVersion:v6.8.0
 *
 * Bridges the authenticated HTTP request context into MCP tool invocations of the Admin API server.
 * Shopware's Admin API MCP endpoint (api.mcp.endpoint) runs through the API middleware, so the Context
 * is already resolved and attached to the request by the context resolver, with an AdminApiSource.
 * The Store API server resolves its context through StoreApiMcpContextProvider instead.
 */
#[Package('framework')]
class McpContextProvider implements McpContextProviderInterface
{
    /**
     * @internal
     */
    public function __construct(
        private readonly RequestStack $requestStack,
    ) {
    }

    public function getContext(): Context
    {
        $request = $this->requestStack->getMainRequest();

        // No HTTP request at all: the tool runs through a non-HTTP transport (CLI / stdio),
        // where the system context is the expected caller.
        if ($request === null) {
            return Context::createCLIContext();
        }

        $context = $request->attributes->get(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT);

        if ($context instanceof Context && $context->getSource() instanceof AdminApiSource) {
            return $context;
        }

        // Over HTTP only an Admin API source is accepted, because Context::isAllowed() grants every privilege to any other source.
        throw McpException::missingAuthenticationContext();
    }
}
