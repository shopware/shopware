<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\AclToken;

use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\Builder as TokenBuilder;
use Lcobucci\JWT\Token\RegisteredClaims;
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
use Shopware\Core\Framework\JWT\SalesChannel\JWTGenerator;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Clock\DatePoint;

/**
 * @internal only for use by the app-system
 */
#[Package('framework')]
class AppAclTokenIssuer
{
    private const TOKEN_LIFETIME = 300;

    /**
     * @param EntityRepository<AppCollection> $appRepository
     */
    public function __construct(
        private readonly EntityRepository $appRepository,
        private readonly ShopIdProvider $shopIdProvider,
        private readonly string $shopUrl,
    ) {
    }

    public function issue(string $appName, Context $context): IssuedAppAclToken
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

        $expiresAt = (new DatePoint())->modify(\sprintf('+%d seconds', self::TOKEN_LIFETIME));

        $token = JWTGenerator::sign($this->createConfiguration($appSecret), [
            RegisteredClaims::ISSUER => $shopId,
            RegisteredClaims::AUDIENCE => 'app:' . $app->getName(),
            RegisteredClaims::SUBJECT => $userId,
            'shopId' => $shopId,
            'shopUrl' => $this->shopUrl,
            'appName' => $app->getName(),
            'appVersion' => $app->getVersion(),
            'integrationId' => $app->getIntegrationId(),
            'permissions' => array_values($permissions),
        ], $expiresAt);

        return new IssuedAppAclToken($token, $expiresAt);
    }

    /**
     * @param non-empty-string $appSecret
     */
    private function createConfiguration(string $appSecret): Configuration
    {
        return Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText($appSecret))
            ->withBuilderFactory(static fn (): TokenBuilder => TokenBuilder::new(new JoseEncoder(), ChainedFormatter::withUnixTimestampDates()));
    }

    private function findApp(string $appName, Context $context): ?AppEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('name', $appName));
        $criteria->addAssociation('aclRole');

        return $this->appRepository->search($criteria, $context)->getEntities()->first();
    }
}
