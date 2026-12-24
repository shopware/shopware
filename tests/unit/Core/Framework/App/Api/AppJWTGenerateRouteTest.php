<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\Api;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\App\Api\AppJWTGenerateRoute;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\ShopId\ShopId;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\Store\StaticInAppPurchaseFactory;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Generator;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AppJWTGenerateRoute::class)]
class AppJWTGenerateRouteTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testNotLoggedIn(): void
    {
        $appJWTGenerateRoute = new AppJWTGenerateRoute(
            static::createStub(Connection::class),
            static::createStub(ShopIdProvider::class),
            StaticInAppPurchaseFactory::createWithFeatures()
        );

        $context = Generator::generateSalesChannelContext();
        $context->assign(['customer' => null]);

        $this->expectExceptionObject(AppException::jwtGenerationRequiresCustomerLoggedIn());
        $appJWTGenerateRoute->generate('test', $context);
    }

    public function testNotExistingApp(): void
    {
        $appJWTGenerateRoute = new AppJWTGenerateRoute(
            static::createStub(Connection::class),
            static::createStub(ShopIdProvider::class),
            StaticInAppPurchaseFactory::createWithFeatures()
        );

        $context = Generator::generateSalesChannelContext();

        $this->expectExceptionObject(AppException::notFound('test'));
        $appJWTGenerateRoute->generate('test', $context);
    }

    public function testGenerate(): void
    {
        self::mockTime('2026-12-02 10:00:00 UTC');
        $shopId = ShopId::v2('shop-id');
        $shopIdProvider = static::createStub(ShopIdProvider::class);
        $shopIdProvider
            ->method('getShopId')
            ->willReturn($shopId);

        $inAppPurchase = StaticInAppPurchaseFactory::createWithFeatures(['extension-1' => ['purchase-1', 'purchase-2'], 'extension-2' => ['purchase-3']]);

        $privileges = [
            'sales_channel:read',
            'customer:read',
            'currency:read',
            'language:read',
            'payment_method:read',
            'shipping_method:read',
        ];

        $connection = static::createStub(Connection::class);
        $connection
            ->method('fetchAssociative')
            ->willReturn(['id' => 'extension-1', 'app_secret' => '454545454545454545454545454544545454545', 'privileges' => json_encode($privileges, \JSON_THROW_ON_ERROR)]);

        $appJWTGenerateRoute = new AppJWTGenerateRoute(
            $connection,
            $shopIdProvider,
            $inAppPurchase
        );

        $context = Generator::generateSalesChannelContext();

        $response = $appJWTGenerateRoute->generate('extension-1', $context);
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('token', $data);
        $token = $data['token'];

        $parts = explode('.', $token);
        static::assertCount(3, $parts);

        $payload = json_decode((string) base64_decode($parts[1], true), true, 512, \JSON_THROW_ON_ERROR);

        static::assertIsArray($payload);
        static::assertSame('shop-id', $payload['iss']);
        static::assertTrue(Uuid::isValid($payload['jti']));
        static::assertSame(1796205600, $payload['iat']);
        static::assertSame(1796205600, $payload['nbf']);
        static::assertSame(1796206200, $payload['exp']);
        static::assertSame('2026-12-02T10:10:00+00:00', $data['expires']);
        static::assertArrayHasKey('salesChannelId', $payload);
        static::assertArrayHasKey('customerId', $payload);
        static::assertSame($context->getSalesChannelId(), $payload['salesChannelId']);
        static::assertSame($context->getCustomerId(), $payload['customerId']);
        static::assertSame($context->getPaymentMethod()->getId(), $payload['paymentMethodId']);
        static::assertSame($context->getShippingMethod()->getId(), $payload['shippingMethodId']);
        static::assertSame($context->getCurrencyId(), $payload['currencyId']);
        static::assertSame($context->getLanguageId(), $payload['languageId']);
        static::assertSame('a6a4063ffda65516983ad40e8dc91db6', $payload['inAppPurchases']);
        static::assertArrayNotHasKey('testMode', $payload, 'a live checkout carries no test claim');
    }

    public function testGenerateClaimsTestModeInATestCheckoutWithoutAnyPrivilege(): void
    {
        $shopIdProvider = static::createStub(ShopIdProvider::class);
        $shopIdProvider
            ->method('getShopId')
            ->willReturn(ShopId::v2('shop-id'));

        $connection = static::createStub(Connection::class);
        $connection
            ->method('fetchAssociative')
            ->willReturn(['id' => 'extension-1', 'app_secret' => '454545454545454545454545454544545454545', 'privileges' => '[]']);

        $appJWTGenerateRoute = new AppJWTGenerateRoute(
            $connection,
            $shopIdProvider,
            StaticInAppPurchaseFactory::createWithFeatures()
        );

        $context = Generator::generateSalesChannelContext();
        $context->addState(CheckoutTestMode::STATE);

        $response = $appJWTGenerateRoute->generate('extension-1', $context);
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $parts = explode('.', $data['token']);
        $payload = json_decode((string) base64_decode($parts[1], true), true, 512, \JSON_THROW_ON_ERROR);

        static::assertIsArray($payload);
        static::assertTrue($payload['testMode']);
    }
}
