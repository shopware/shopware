<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Controller;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlist;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\Integration\IntegrationCollection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @experimental stableVersion:v6.8.0
 *
 * Saves the per-integration MCP allowlist (tools, resources, prompts).
 *
 * Requires `api_action_integration_mcp-allowlist` and `integration:update`. The entity privilege
 * was already enforced by AclWriteValidator on the write; naming it on the route turns the DAL
 * exception into a plain 403 and matches {@see UserMcpAllowlistController}.
 */
#[Package('framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class IntegrationMcpAllowlistController
{
    /**
     * @internal
     *
     * @param EntityRepository<IntegrationCollection> $integrationRepository
     */
    public function __construct(
        private readonly EntityRepository $integrationRepository,
    ) {
    }

    #[Route(
        path: '/api/_action/integration/{integrationId}/mcp-allowlist',
        name: 'api.action.integration.mcp-allowlist',
        defaults: [
            'auth_required' => true,
            PlatformRequest::ATTRIBUTE_ACL => ['api_action_integration_mcp-allowlist', 'integration:update'],
        ],
        methods: ['POST'],
    )]
    public function save(string $integrationId, Request $request, Context $context): Response
    {
        if (!$this->integrationRepository->searchIds(new Criteria([$integrationId]), $context)->has($integrationId)) {
            return new Response(null, Response::HTTP_NOT_FOUND);
        }

        $body = $request->toArray();

        if (!\array_key_exists('allowlist', $body)) {
            return new Response(null, Response::HTTP_BAD_REQUEST);
        }

        $allowlist = $body['allowlist'];

        if ($allowlist !== null && !\is_array($allowlist)) {
            return new Response(null, Response::HTTP_BAD_REQUEST);
        }

        if ($allowlist !== null && !McpAllowlist::isValidPayload($allowlist)) {
            return new Response(null, Response::HTTP_BAD_REQUEST);
        }

        $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($integrationId, $allowlist): void {
            $this->integrationRepository->update([
                ['id' => $integrationId, 'mcpAllowlist' => $allowlist],
            ], $context);
        });

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
