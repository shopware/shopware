<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Privilege;

use Mcp\Capability\Registry\ElementReference;
use Mcp\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Capability\Registry\ToolReference;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProviderInterface;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * Enforces the privileges a tool declares before the tool runs. Every tool call of the Admin API server goes
 * through the reference handler of the MCP server, so this wrapper is the one place that decides, for core,
 * plugin, bundle and app tools alike. A call that lacks a privilege never reaches `__invoke()` or the app
 * endpoint and fails with {@see McpToolResult::missingPrivileges()}, which the result handler around this one renders.
 * Prompts and resources are passed through.
 *
 * Wired onto the Admin API server by McpToolResultRendererCompilerPass. The Store API server has no ACL
 * privileges, see McpStoreApiToolAdminAclRule.
 */
#[Package('framework')]
class McpToolPrivilegeReferenceHandler implements ReferenceHandlerInterface
{
    /**
     * @internal
     */
    public function __construct(
        private readonly ReferenceHandlerInterface $inner,
        private readonly McpToolPrivilegeEnforcer $enforcer,
        private readonly McpContextProviderInterface $contextProvider,
    ) {
    }

    public function handle(ElementReference $reference, array $arguments): mixed
    {
        if ($reference instanceof ToolReference) {
            $missing = $this->enforcer->missingPrivileges(
                $this->contextProvider->getContext(),
                $reference->tool->name,
                $arguments,
                $reference->handler instanceof \Closure,
            );

            if ($missing !== []) {
                return McpToolResult::missingPrivileges($missing);
            }
        }

        return $this->inner->handle($reference, $arguments);
    }
}
