<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Store\InAppPurchases\Services;

use Doctrine\DBAL\Connection;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\JWT\JWTDecoder;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Store\Authentication\AbstractStoreRequestOptionsProvider;
use Shopware\Core\Framework\Store\Authentication\StoreRequestOptionsProvider;
use Shopware\Core\Framework\Store\InAppPurchase;
use Shopware\Core\Framework\Store\InAppPurchase\Event\InAppPurchaseChangedEvent;
use Shopware\Core\Framework\Store\InAppPurchase\Services\InAppPurchaseProvider;
use Shopware\Core\Framework\Store\InAppPurchase\Services\InAppPurchaseUpdater;
use Shopware\Core\Framework\Store\InAppPurchase\Services\KeyFetcher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(InAppPurchaseUpdater::class)]
class InAppPurchaseUpdaterTest extends TestCase
{
    public function testUpdateActiveInAppPurchases(): void
    {
        $jwt = file_get_contents(__DIR__ . '../../../_fixtures/jwt.json');
        static::assertIsString($jwt);

        $jwks = file_get_contents(__DIR__ . '/../../../JWT/_fixtures/valid-jwks.json');
        static::assertIsString($jwks);

        $client = $this->createMock(ClientInterface::class);

        $client->expects($this->once())
            ->method('request')
            ->with('GET', 'https://test.com', ['query' => ['a'], 'headers' => ['b']])
            ->willReturn(new Response(200, [], $jwt));

        $systemConfig = new StaticSystemConfigService([
            'core.store.licenseHost' => 'example.com',
            InAppPurchaseProvider::CONFIG_STORE_IAP_KEY => $jwt,
            KeyFetcher::CORE_STORE_JWKS => $jwks,
        ]);

        $optionsProvider = $this->createMock(AbstractStoreRequestOptionsProvider::class);
        $optionsProvider->expects($this->once())
            ->method('getDefaultQueryParameters')
            ->willReturn(['a']);
        $optionsProvider->expects($this->once())
            ->method('getAuthenticationHeader')
            ->willReturn(['b']);

        $context = Context::createDefaultContext();
        $appId = Uuid::randomHex();
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher
            ->expects($this->once())
            ->method('dispatch')
            ->with(static::equalTo(new InAppPurchaseChangedEvent('TestApp', '["test","test2"]', $appId, $context)));

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->willReturn(['TestApp' => $appId]);

        $iap = new InAppPurchase(
            new InAppPurchaseProvider(
                $systemConfig,
                new JWTDecoder(),
                new KeyFetcher(
                    static::createStub(ClientInterface::class),
                    static::createStub(StoreRequestOptionsProvider::class),
                    $systemConfig,
                    static::createStub(LoggerInterface::class)
                ),
                static::createStub(LoggerInterface::class),
                new NativeClock()
            )
        );

        $service = new InAppPurchaseUpdater(
            $client,
            $systemConfig,
            'https://test.com',
            $optionsProvider,
            $iap,
            $eventDispatcher,
            $connection,
            static::createStub(LoggerInterface::class)
        );
        $service->update($context);

        static::assertSame($jwt, $systemConfig->get('core.store.iapKey'));
    }

    public function testUpdateActiveInAppPurchasesWithoutAuthentication(): void
    {
        $jwt = file_get_contents(__DIR__ . '../../../_fixtures/jwt.json');
        static::assertIsString($jwt);

        $jwks = file_get_contents(__DIR__ . '/../../../JWT/_fixtures/valid-jwks.json');
        static::assertIsString($jwks);

        $client = $this->createMock(ClientInterface::class);

        $client->expects($this->never())
            ->method('request');

        $systemConfig = new StaticSystemConfigService([
            'core.store.licenseHost' => 'example.com',
            InAppPurchaseProvider::CONFIG_STORE_IAP_KEY => $jwt,
            KeyFetcher::CORE_STORE_JWKS => $jwks,
        ]);

        $optionsProvider = $this->createMock(AbstractStoreRequestOptionsProvider::class);
        $optionsProvider->expects($this->never())
            ->method('getDefaultQueryParameters');
        $optionsProvider->expects($this->once())
            ->method('getAuthenticationHeader')
            ->willReturn([]);

        $context = Context::createDefaultContext();
        $appId = Uuid::randomHex();
        $eventDispatcher = static::createStub(EventDispatcherInterface::class);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->willReturn(['TestApp' => $appId]);

        $iap = new InAppPurchase(
            new InAppPurchaseProvider(
                $systemConfig,
                new JWTDecoder(),
                new KeyFetcher(
                    static::createStub(ClientInterface::class),
                    static::createStub(StoreRequestOptionsProvider::class),
                    $systemConfig,
                    static::createStub(LoggerInterface::class)
                ),
                static::createStub(LoggerInterface::class),
                new NativeClock()
            )
        );

        $service = new InAppPurchaseUpdater(
            $client,
            $systemConfig,
            'https://test.com',
            $optionsProvider,
            $iap,
            $eventDispatcher,
            $connection,
            static::createStub(LoggerInterface::class)
        );
        $service->update($context);

        static::assertSame($jwt, $systemConfig->get('core.store.iapKey'));
    }

    public function testUpdateDoesNotWriteUnchangedInAppPurchases(): void
    {
        $body = '{"TestApp":"jwt"}';

        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('getString')->with(InAppPurchaseProvider::CONFIG_STORE_IAP_KEY)->willReturn($body);
        $systemConfig->expects($this->never())->method('set');

        $this->createUpdater($systemConfig, $body)->update(Context::createDefaultContext());
    }

    public function testUpdateWritesChangedInAppPurchasesNonSilent(): void
    {
        $body = '{"TestApp":"jwt"}';

        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('getString')->with(InAppPurchaseProvider::CONFIG_STORE_IAP_KEY)->willReturn('{}');
        $systemConfig->expects($this->once())
            ->method('set')
            ->with(InAppPurchaseProvider::CONFIG_STORE_IAP_KEY, $body, null, false);

        $this->createUpdater($systemConfig, $body)->update(Context::createDefaultContext());
    }

    private function createUpdater(SystemConfigService $systemConfig, string $body): InAppPurchaseUpdater
    {
        $client = static::createStub(ClientInterface::class);
        $client->method('request')->willReturn(new Response(200, [], $body));

        $optionsProvider = static::createStub(AbstractStoreRequestOptionsProvider::class);
        $optionsProvider->method('getDefaultQueryParameters')->willReturn(['a']);
        $optionsProvider->method('getAuthenticationHeader')->willReturn(['b']);

        $staticConfig = new StaticSystemConfigService();

        $iap = new InAppPurchase(
            new InAppPurchaseProvider(
                $staticConfig,
                new JWTDecoder(),
                new KeyFetcher(
                    static::createStub(ClientInterface::class),
                    static::createStub(StoreRequestOptionsProvider::class),
                    $staticConfig,
                    static::createStub(LoggerInterface::class)
                ),
                static::createStub(LoggerInterface::class),
                new NativeClock()
            )
        );

        return new InAppPurchaseUpdater(
            $client,
            $systemConfig,
            'https://test.com',
            $optionsProvider,
            $iap,
            static::createStub(EventDispatcherInterface::class),
            static::createStub(Connection::class),
            static::createStub(LoggerInterface::class)
        );
    }
}
