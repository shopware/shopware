<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\Api;

use Doctrine\DBAL\Connection;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\RegisteredClaims;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\JWT\SalesChannel\JWTGenerator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\Framework\Store\InAppPurchase;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal
 */
#[Package('framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]])]
class AppJWTGenerateRoute
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ShopIdProvider $shopIdProvider,
        private readonly InAppPurchase $inAppPurchase,
    ) {
    }

    #[Route('/store-api/app-system/{name}/generate-token', name: 'store-api.app-system.generate-token', methods: ['POST'])]
    public function generate(string $name, SalesChannelContext $context): JsonResponse
    {
        if ($context->getCustomer() === null) {
            throw AppException::jwtGenerationRequiresCustomerLoggedIn();
        }

        ['app_secret' => $appSecret, 'privileges' => $privileges] = $this->fetchAppDetails($name);

        $configuration = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText($appSecret));
        $expiration = (new DatePoint())->modify('+10 minutes');

        /** @var non-empty-string $shopId */
        $shopId = $this->shopIdProvider->getShopId()->id;

        $claims = [
            RegisteredClaims::ISSUER => $shopId,
            'inAppPurchases' => $this->inAppPurchase->getJWTByExtension($name),
        ];

        if (\in_array('sales_channel:read', $privileges, true)) {
            $claims['salesChannelId'] = $context->getSalesChannelId();
        }

        if (\in_array('customer:read', $privileges, true)) {
            $claims['customerId'] = $context->getCustomerId();
        }

        if (\in_array('currency:read', $privileges, true)) {
            $claims['currencyId'] = $context->getCurrencyId();
        }

        if (\in_array('language:read', $privileges, true)) {
            $claims['languageId'] = $context->getLanguageId();
        }

        if (\in_array('payment_method:read', $privileges, true)) {
            $claims['paymentMethodId'] = $context->getPaymentMethod()->getId();
        }

        if (\in_array('shipping_method:read', $privileges, true)) {
            $claims['shippingMethodId'] = $context->getShippingMethod()->getId();
        }

        if ($context->hasState(CheckoutTestMode::STATE)) {
            $claims[CheckoutTestMode::APP_SIGNAL] = true;
        }

        return new JsonResponse([
            'token' => JWTGenerator::sign($configuration, $claims, $expiration),
            'expires' => $expiration->format(\DateTime::ATOM),
            'shopId' => $shopId,
        ]);
    }

    /**
     * @return array{app_secret: non-empty-string, privileges: array<string>}
     */
    private function fetchAppDetails(string $name): array
    {
        $row = $this->connection->fetchAssociative('SELECT
    `app`.app_secret,
    `acl_role`.privileges
FROM `app`
LEFT JOIN acl_role ON app.acl_role_id = acl_role.id
WHERE `app`.name = ? AND
      active = 1', [$name]);

        if ($row === false) {
            throw AppException::notFound($name);
        }

        $row['privileges'] = json_decode($row['privileges'], true, 512, \JSON_THROW_ON_ERROR);

        /** @phpstan-ignore-next-line PHPStan could not recognize the loaded array shape from the database */
        return $row;
    }
}
