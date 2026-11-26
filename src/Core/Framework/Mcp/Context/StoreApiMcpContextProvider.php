<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Context;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 */
#[Package('framework')]
class StoreApiMcpContextProvider implements McpContextProviderInterface
{
    public function __construct(
        private readonly RequestStack $requestStack,
    ) {
    }

    public function getSalesChannelContext(): ?SalesChannelContext
    {
        $request = $this->requestStack->getMainRequest();

        if ($request === null) {
            return null;
        }

        $context = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);

        return $context instanceof SalesChannelContext ? $context : null;
    }

    public function getContext(): Context
    {
        // No HTTP request at all: CLI / stdio, where the system context is the expected caller.
        if ($this->requestStack->getMainRequest() === null) {
            return Context::createCLIContext();
        }

        $salesChannelContext = $this->getSalesChannelContext();

        if ($salesChannelContext !== null) {
            return $salesChannelContext->getContext();
        }

        // An HTTP request without a resolved sales channel context must never run as the system user,
        // see McpContextProvider::getContext().
        throw McpException::missingAuthenticationContext();
    }
}
