<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\ShopId;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\Exception\ShopIdChangeSuggestedException;
use Shopware\Core\Framework\App\Recovery\AppSecretStore;
use Shopware\Core\Framework\App\ShopId\Fingerprint\AppUrl;
use Shopware\Core\Framework\App\ShopId\FingerprintComparisonResult;
use Shopware\Core\Framework\App\ShopId\FingerprintGenerator;
use Shopware\Core\Framework\App\ShopId\FingerprintMismatch;
use Shopware\Core\Framework\App\ShopId\ShopId;
use Shopware\Core\Framework\App\ShopId\ShopIdChangedEvent;
use Shopware\Core\Framework\App\ShopId\ShopIdDeletedEvent;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\EventDispatcher\CollectingEventDispatcher;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ShopIdProvider::class)]
class ShopIdProviderTest extends TestCase
{
    public function testGeneratesNewShopIdV2WhenNoOldShopIdPresent(): void
    {
        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($matcher = $this->exactly(4))
            ->method('get')
            ->willReturnCallback(static function (...$parameters) use ($matcher): null {
                if ($matcher->numberOfInvocations() === 1 || $matcher->numberOfInvocations() === 3) {
                    static::assertSame(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2, $parameters[0]);

                    return null;
                }

                if ($matcher->numberOfInvocations() === 2 || $matcher->numberOfInvocations() === 4) {
                    static::assertSame(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY, $parameters[0]);

                    return null;
                }

                static::fail(\sprintf('SystemConfigService was not expected to be called more than %s times', $matcher->numberOfInvocations()));
            });
        $systemConfigService->expects($this->once())
            ->method('set')
            ->with(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2, static::callback(static function (array $config): bool {
                static::assertSame(2, $config['version'] ?? null);
                static::assertSame([], $config['fingerprints'] ?? null);

                return true;
            }));

        $fingerprintGenerator = static::createStub(FingerprintGenerator::class);
        $fingerprintGenerator->method('matchFingerprints')->willReturn(new FingerprintComparisonResult([], [], 75));

        $provider = new ShopIdProvider(
            $systemConfigService,
            $eventDispatcher = new CollectingEventDispatcher(),
            static::createStub(Connection::class),
            $fingerprintGenerator,
            static::createStub(AppSecretStore::class),
            new MockClock(),
            new LockFactory(new InMemoryStore()),
        );

        $shopId = $provider->getShopId();

        static::assertCount(1, $eventDispatcher->getEvents());

        $shopIdChangedEvent = $eventDispatcher->getEvents()[0] ?? null;
        static::assertInstanceOf(ShopIdChangedEvent::class, $shopIdChangedEvent);
        static::assertNull($shopIdChangedEvent->oldShopId);
        static::assertSame($shopId->id, $shopIdChangedEvent->newShopId->id);
    }

    public function testUpgradesShopIdToV2IfShopIdInSystemConfigIsV1(): void
    {
        $shopIdV1Config = [
            'value' => '1234567890',
            'app_url' => 'https://foo.bar',
        ];

        $shopIdV2Config = [
            'id' => $shopIdV1Config['value'],
            'fingerprints' => [],
            'version' => 2,
        ];

        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($matcher = $this->exactly(4))
            ->method('get')
            ->willReturnCallback(static function (...$parameters) use ($matcher, $shopIdV1Config): ?array {
                if ($matcher->numberOfInvocations() === 1 || $matcher->numberOfInvocations() === 3) {
                    static::assertSame(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2, $parameters[0]);

                    return null;
                }

                if ($matcher->numberOfInvocations() === 2 || $matcher->numberOfInvocations() === 4) {
                    static::assertSame(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY, $parameters[0]);

                    return $shopIdV1Config;
                }

                static::fail(\sprintf('SystemConfigService was not expected to be called more than %s times', $matcher->numberOfInvocations()));
            });
        $systemConfigService->expects($this->once())
            ->method('set')
            ->with(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2, $shopIdV2Config);

        $fingerprintGenerator = static::createStub(FingerprintGenerator::class);
        $fingerprintGenerator->method('matchFingerprints')->willReturn(new FingerprintComparisonResult([], [], 75));

        $provider = new ShopIdProvider(
            $systemConfigService,
            $eventDispatcher = new CollectingEventDispatcher(),
            static::createStub(Connection::class),
            $fingerprintGenerator,
            static::createStub(AppSecretStore::class),
            new MockClock(),
            new LockFactory(new InMemoryStore()),
        );

        $upgradedShopId = $provider->getShopId();

        // The id is preserved across the V1->V2 upgrade, so no ShopIdChangedEvent is dispatched.
        static::assertCount(0, $eventDispatcher->getEvents());
        static::assertSame($shopIdV1Config['value'], $upgradedShopId->id);
    }

    public function testThrowsIfFingerprintsHaveChangedAndHasAppsRegisteredAtAppServers(): void
    {
        $shopId = ShopId::v2('1234567890');

        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($this->once())
            ->method('get')
            ->with(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2)
            ->willReturn((array) $shopId);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchOne')
            ->willReturn(1);

        $fingerprintGenerator = static::createStub(FingerprintGenerator::class);
        $fingerprintGenerator->method('matchFingerprints')
            ->willReturn(new FingerprintComparisonResult(
                [],
                [
                    AppUrl::IDENTIFIER => new FingerprintMismatch(
                        AppUrl::IDENTIFIER,
                        'https://old.url',
                        'https://new.url',
                        100,
                    ),
                ],
                75,
            ));

        $provider = new ShopIdProvider(
            $systemConfigService,
            new CollectingEventDispatcher(),
            $connection,
            $fingerprintGenerator,
            static::createStub(AppSecretStore::class),
            new MockClock(),
            new LockFactory(new InMemoryStore()),
        );

        static::expectException(ShopIdChangeSuggestedException::class);
        $provider->getShopId();
    }

    public function testKeepsThrowingWhileFingerprintsStillMismatch(): void
    {
        $systemConfigService = static::createStub(SystemConfigService::class);
        $systemConfigService->method('get')->willReturn((array) ShopId::v2('1234567890'));

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(1);

        $fingerprintGenerator = static::createStub(FingerprintGenerator::class);
        $fingerprintGenerator->method('matchFingerprints')
            ->willReturn(new FingerprintComparisonResult(
                [],
                [
                    AppUrl::IDENTIFIER => new FingerprintMismatch(
                        AppUrl::IDENTIFIER,
                        'https://old.url',
                        'https://new.url',
                        100,
                    ),
                ],
                75,
            ));

        $provider = new ShopIdProvider(
            $systemConfigService,
            new CollectingEventDispatcher(),
            $connection,
            $fingerprintGenerator,
            static::createStub(AppSecretStore::class),
            new MockClock(),
            new LockFactory(new InMemoryStore()),
        );

        try {
            $provider->getShopId();
            static::fail('Expected the first call to suggest a ShopId change');
        } catch (ShopIdChangeSuggestedException) {
        }

        static::expectException(ShopIdChangeSuggestedException::class);
        $provider->getShopId();
    }

    public function testAShopWithoutRegisteredAppsGetsANewShopIdWhenItsFingerprintsChange(): void
    {
        $shopId = ShopId::v2('1234567890', [
            AppUrl::IDENTIFIER => 'https://old.url',
        ]);

        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($this->exactly(2))
            ->method('get')
            ->with(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2)
            ->willReturnOnConsecutiveCalls((array) $shopId, (array) $shopId);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly(2))
            ->method('fetchOne')
            ->willReturnOnConsecutiveCalls(0, json_encode(['_value' => $shopId->toArray()]));

        $fingerprintGenerator = $this->createMock(FingerprintGenerator::class);
        $fingerprintGenerator->expects($this->exactly(2))
            ->method('matchFingerprints')
            ->willReturn(new FingerprintComparisonResult(
                [],
                [
                    AppUrl::IDENTIFIER => new FingerprintMismatch(
                        AppUrl::IDENTIFIER,
                        'https://old.url',
                        'https://new.url',
                        100,
                    ),
                ],
                75,
            ));
        $fingerprintGenerator->expects($this->once())
            ->method('takeFingerprints')
            ->willReturn([
                AppUrl::IDENTIFIER => 'https://new.url',
            ]);

        $provider = new ShopIdProvider(
            $systemConfigService,
            $eventDispatcher = new CollectingEventDispatcher(),
            $connection,
            $fingerprintGenerator,
            static::createStub(AppSecretStore::class),
            new MockClock(),
            new LockFactory(new InMemoryStore()),
        );

        $newShopId = $provider->getShopId();

        static::assertNotSame($shopId->id, $newShopId->id);
        static::assertCount(1, $eventDispatcher->getEvents());
        $shopIdChangedEvent = $eventDispatcher->getEvents()[0];
        static::assertInstanceOf(ShopIdChangedEvent::class, $shopIdChangedEvent);
        static::assertSame($shopId->id, $shopIdChangedEvent->oldShopId?->id);
        static::assertSame($newShopId->id, $shopIdChangedEvent->newShopId->id);
    }

    public function testDeletesShopId(): void
    {
        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($matcher = $this->exactly(2))
            ->method('delete')
            ->willReturnCallback(static function (...$parameters) use ($matcher): void {
                if ($matcher->numberOfInvocations() === 1) {
                    static::assertSame(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY, $parameters[0]);
                }

                if ($matcher->numberOfInvocations() === 2) {
                    static::assertSame(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2, $parameters[0]);
                }
            });

        $provider = new ShopIdProvider(
            $systemConfigService,
            $eventDispatcher = new CollectingEventDispatcher(),
            static::createStub(Connection::class),
            static::createStub(FingerprintGenerator::class),
            static::createStub(AppSecretStore::class),
            new MockClock(),
            new LockFactory(new InMemoryStore()),
        );

        $provider->deleteShopId();

        static::assertCount(1, $eventDispatcher->getEvents());
        static::assertInstanceOf(ShopIdDeletedEvent::class, $eventDispatcher->getEvents()[0]);
    }

    public function testStoresNothingWhenFingerprintsMismatch(): void
    {
        $systemConfigService = static::createStub(SystemConfigService::class);
        $systemConfigService->method('get')->willReturn(ShopId::v2('stored-id')->toArray());

        $fingerprintGenerator = static::createStub(FingerprintGenerator::class);
        $fingerprintGenerator->method('matchFingerprints')->willReturn(new FingerprintComparisonResult([], [
            AppUrl::IDENTIFIER => new FingerprintMismatch(AppUrl::IDENTIFIER, 'https://other.test', 'https://shop.test', 100),
        ], 0));

        $appSecretStore = $this->createMock(AppSecretStore::class);
        $appSecretStore->expects($this->never())->method('add');

        $eventDispatcher = new CollectingEventDispatcher();
        $provider = new ShopIdProvider(
            $systemConfigService,
            $eventDispatcher,
            static::createStub(Connection::class),
            $fingerprintGenerator,
            $appSecretStore,
            new MockClock(),
            new LockFactory(new InMemoryStore()),
        );

        $provider->deleteShopId();

        static::assertCount(1, $eventDispatcher->getEvents());
    }

    public function testDeletesUnreadableShopIdWithoutStoringSecrets(): void
    {
        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->method('get')->willReturn(['value' => 'broken']);
        $systemConfigService->expects($this->exactly(2))->method('delete');

        $appSecretStore = $this->createMock(AppSecretStore::class);
        $appSecretStore->expects($this->never())->method('add');

        $provider = new ShopIdProvider(
            $systemConfigService,
            new CollectingEventDispatcher(),
            static::createStub(Connection::class),
            static::createStub(FingerprintGenerator::class),
            $appSecretStore,
            new MockClock(),
            new LockFactory(new InMemoryStore()),
        );

        $provider->deleteShopId();
    }

    public function testMatchingFingerprintsRequireNoResolution(): void
    {
        $fingerprintGenerator = static::createStub(FingerprintGenerator::class);
        $fingerprintGenerator->method('matchFingerprints')->willReturn(new FingerprintComparisonResult([], [], 75));

        $provider = new ShopIdProvider(
            static::createStub(SystemConfigService::class),
            new CollectingEventDispatcher(),
            static::createStub(Connection::class),
            $fingerprintGenerator,
            static::createStub(AppSecretStore::class),
            new MockClock(),
            new LockFactory(new InMemoryStore()),
        );

        static::assertFalse($provider->requiresResolution(ShopId::v2('1234567890')));
    }

    public function testAChangeWithARegisteredAppRequiresResolution(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(1);

        $fingerprintGenerator = static::createStub(FingerprintGenerator::class);
        $fingerprintGenerator->method('matchFingerprints')
            ->willReturn(new FingerprintComparisonResult(
                [],
                [
                    AppUrl::IDENTIFIER => new FingerprintMismatch(
                        AppUrl::IDENTIFIER,
                        'https://old.url',
                        'https://new.url',
                        100,
                    ),
                ],
                75,
            ));

        $provider = new ShopIdProvider(
            static::createStub(SystemConfigService::class),
            new CollectingEventDispatcher(),
            $connection,
            $fingerprintGenerator,
            static::createStub(AppSecretStore::class),
            new MockClock(),
            new LockFactory(new InMemoryStore()),
        );

        static::assertTrue($provider->requiresResolution(ShopId::v2('1234567890')));
    }

    public function testARequestThatWaitedForTheLockUsesTheShopIdAnotherRequestGenerated(): void
    {
        $storedShopId = ShopId::v2('1234567890', [
            AppUrl::IDENTIFIER => 'https://old.url',
        ]);
        $generatedShopId = ShopId::v2('generatedMeanwhile', [
            AppUrl::IDENTIFIER => 'https://new.url',
        ]);

        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->method('get')->willReturn((array) $storedShopId);
        $systemConfigService->expects($this->never())->method('set');

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')
            ->willReturnOnConsecutiveCalls(0, json_encode(['_value' => $generatedShopId->toArray()]));

        $fingerprintGenerator = static::createStub(FingerprintGenerator::class);
        $fingerprintGenerator->method('matchFingerprints')
            ->willReturnOnConsecutiveCalls(
                new FingerprintComparisonResult(
                    [],
                    [
                        AppUrl::IDENTIFIER => new FingerprintMismatch(
                            AppUrl::IDENTIFIER,
                            'https://old.url',
                            'https://new.url',
                            100,
                        ),
                    ],
                    75,
                ),
                new FingerprintComparisonResult([], [], 75),
            );

        $provider = new ShopIdProvider(
            $systemConfigService,
            $eventDispatcher = new CollectingEventDispatcher(),
            $connection,
            $fingerprintGenerator,
            static::createStub(AppSecretStore::class),
            new MockClock(),
            new LockFactory(new InMemoryStore()),
        );

        static::assertSame('generatedMeanwhile', $provider->getShopId()->id);
        static::assertCount(0, $eventDispatcher->getEvents());
    }
}
