<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Context;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @experimental stableVersion:v6.8.0
 *
 * Bridges the authenticated HTTP request context into MCP tool invocations.
 * Shopware's own MCP endpoints (api.mcp.endpoint, store-api.mcp.endpoint) run through the API
 * middleware, so the Context is already resolved and attached to the request by the context resolver.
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

        if ($context instanceof Context) {
            return $context;
        }

        // An HTTP request reached a Shopware MCP tool without a resolved API context. This happens
        // when the tool is served outside Shopware's authenticated endpoints, e.g. through the MCP
        // bundle's own HTTP transport (the default server a Flex recipe configures). Falling back to
        // the all-privileged system context here would let an unauthenticated caller run every tool,
        // so refuse the request instead of silently escalating privileges.
        throw McpException::missingAuthenticationContext();
    }
}
