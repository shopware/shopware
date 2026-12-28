<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\Api;

use Shopware\Core\Framework\App\AclToken\AppAclTokenIssuer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal only for use by the app-system
 */
#[Package('framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class AppAclTokenController
{
    public function __construct(private readonly AppAclTokenIssuer $issuer)
    {
    }

    #[Route(path: '/api/app-system/{appName}/acl-token', name: 'api.app_system.acl_token', methods: ['POST'])]
    public function generate(string $appName, Context $context): JsonResponse
    {
        $token = $this->issuer->issue($appName, $context);

        return new JsonResponse([
            'token' => $token->token,
            'expiresAt' => $token->expiresAt->format(\DateTimeInterface::ATOM),
        ]);
    }
}
