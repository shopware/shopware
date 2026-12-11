<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\Api;

use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\App\AclToken\AppAclToken;
use Shopware\Core\Framework\App\AclToken\AppAclTokenGenerator;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\Validation\DataValidator;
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
    /**
     * @param EntityRepository<AppCollection> $appRepository
     */
    public function __construct(
        private readonly EntityRepository $appRepository,
        private readonly ShopIdProvider $shopIdProvider,
        private readonly DataValidator $validator,
        private readonly string $shopUrl,
    ) {
    }

    #[Route(path: '/api/app-system/{appName}/acl-token', name: 'api.app_system.acl_token', methods: ['POST'])]
    public function generate(string $appName, Context $context): JsonResponse
    {
        $source = $context->getSource();
        if (!$source instanceof AdminApiSource) {
            throw AppException::invalidContextSource(AdminApiSource::class, $source::class);
        }

        $userId = $source->getUserId();
        if ($userId === null || $userId === '') {
            throw AppException::missingUserInContextSource($source::class);
        }

        $app = $this->findApp($appName, $context);

        $integrationId = $source->getIntegrationId();
        if ($integrationId === null) {
            if (!$source->isAllowed('app.all') && !$source->isAllowed('app.' . $appName)) {
                throw ApiException::missingPrivileges(['app.' . $appName]); // @phpstan-ignore shopware.domainException (Same exception as route ACL listener)
            }
        } else {
            // The context resolver has already checked that the acting user may use the integration's app
            if ($integrationId !== $app?->getIntegrationId()) {
                throw AppException::missingIntegration();
            }
        }

        if ($app === null || !$app->isActive()) {
            throw AppException::appNotFoundByName($appName);
        }

        $appSecret = $app->getAppSecret();
        if ($appSecret === null || $appSecret === '') {
            throw AppException::appSecretMissing($app->getName());
        }

        $appPrivileges = $app->getAclRole()?->getPrivileges() ?? [];
        $permissions = $source->isAdmin()
            ? $appPrivileges
            : array_intersect($appPrivileges, [...$source->getPermissions(), ...AdminApiSource::DEFAULT_USER_PRIVILEGES]);

        $shopId = $this->shopIdProvider->getShopId()->id;

        $token = new AppAclToken();
        $token->iss = $shopId;
        $token->aud = ['app:' . $app->getName()];
        $token->sub = $userId;
        $token->shopId = $shopId;
        $token->shopUrl = $this->shopUrl;
        $token->appName = $app->getName();
        $token->appVersion = $app->getVersion();
        $token->integrationId = $app->getIntegrationId();
        $token->permissions = array_values($permissions);

        $encoded = (new AppAclTokenGenerator($appSecret, $this->validator))->encode($token);

        return new JsonResponse([
            'token' => $encoded,
            'expiresAt' => $token->exp?->format(\DateTimeInterface::ATOM),
        ]);
    }

    private function findApp(string $appName, Context $context): ?AppEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('name', $appName));
        $criteria->addAssociation('aclRole');

        return $this->appRepository->search($criteria, $context)->getEntities()->first();
    }
}
