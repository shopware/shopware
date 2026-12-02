<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\Api;

use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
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
use Shopware\Core\Framework\Uuid\Uuid;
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
    private const TOKEN_LIFETIME = '+5 minutes';

    /**
     * @param EntityRepository<AppCollection> $appRepository
     */
    public function __construct(
        private readonly EntityRepository $appRepository,
        private readonly ShopIdProvider $shopIdProvider,
        private readonly ClockInterface $clock,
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

        $integrationId = $source->getIntegrationId();
        if ($integrationId === null && !$source->isAllowed('app.all') && !$source->isAllowed('app.' . $appName)) {
            throw ApiException::missingPrivileges(['app.' . $appName]); // @phpstan-ignore shopware.domainException (Same exception as route ACL listener)
        }

        $app = $this->loadActiveApp($appName, $context);

        if ($integrationId !== null && $integrationId !== $app->getIntegrationId()) {
            throw AppException::missingIntegration();
        }

        $appSecret = $app->getAppSecret();
        if ($appSecret === null || $appSecret === '') {
            throw AppException::appSecretMissing($app->getName());
        }

        $appPrivileges = $app->getAclRole()?->getPrivileges() ?? [];
        $permissions = $source->isAdmin()
            ? $appPrivileges
            : array_intersect($appPrivileges, [...$source->getPermissions(), ...AdminApiSource::DEFAULT_USER_PRIVILEGES]);

        /** @var non-empty-string $shopId */
        $shopId = $this->shopIdProvider->getShopId()->id;
        $issuedAt = $this->clock->now();
        $expiresAt = $issuedAt->modify(self::TOKEN_LIFETIME);

        $configuration = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText($appSecret));

        $token = $configuration
            ->builder(ChainedFormatter::withUnixTimestampDates())
            ->issuedBy($shopId)
            ->permittedFor('app:' . $app->getName())
            ->relatedTo($userId)
            ->identifiedBy(Uuid::randomHex())
            ->issuedAt($issuedAt)
            ->canOnlyBeUsedAfter($issuedAt)
            ->expiresAt($expiresAt)
            ->withClaim('shopId', $shopId)
            ->withClaim('shopUrl', $this->shopUrl)
            ->withClaim('appName', $app->getName())
            ->withClaim('appVersion', $app->getVersion())
            ->withClaim('integrationId', $app->getIntegrationId())
            ->withClaim('permissions', array_values($permissions))
            ->getToken($configuration->signer(), $configuration->signingKey());

        return new JsonResponse([
            'token' => $token->toString(),
            'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
        ]);
    }

    private function loadActiveApp(string $appName, Context $context): AppEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('name', $appName));
        $criteria->addAssociation('aclRole');

        $app = $this->appRepository->search($criteria, $context)->getEntities()->first();
        if ($app === null || !$app->isActive()) {
            throw AppException::appNotFoundByName($appName);
        }

        return $app;
    }
}
