<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\ShopId;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Adapter\Database\ReplicaConnection;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Exception\ShopIdChangeSuggestedException;
use Shopware\Core\Framework\App\Lifecycle\Registration\AppRegistrationService;
use Shopware\Core\Framework\App\Recovery\AppSecret;
use Shopware\Core\Framework\App\Recovery\AppSecretStore;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 *
 * @phpstan-import-type ShopIdV1Config from ShopId
 * @phpstan-import-type ShopIdV2Config from ShopId
 */
#[Package('framework')]
class ShopIdProvider implements ResetInterface
{
    /**
     * @deprecated tag:v6.8.0 - Will be removed together with every read of it, a migration converts the old shop ID format
     */
    final public const SHOP_ID_SYSTEM_CONFIG_KEY = 'core.app.shopId';
    final public const SHOP_ID_SYSTEM_CONFIG_KEY_V2 = 'core.app.shopIdV2';

    public const APP_SECRET_TYPE_RECOVERY = 'recovery';

    private const APP_SECRET_RECOVERY_PERIOD = '+72 hours';

    private ?ShopId $shopId = null;

    public function __construct(
        private readonly SystemConfigService $systemConfigService,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly Connection $connection,
        private readonly FingerprintGenerator $fingerprintGenerator,
        private readonly AppSecretStore $appSecretStore,
        private readonly ClockInterface $clock,
        private readonly LockFactory $lockFactory,
    ) {
    }

    /**
     * @throws ShopIdChangeSuggestedException
     */
    public function getShopId(): ShopId
    {
        if ($this->shopId) {
            return $this->shopId;
        }

        $shopId = $this->getStoredShopId() ?? $this->generateShopId();

        $fingerprintsComparison = $this->fingerprintGenerator->matchFingerprints($shopId->fingerprints);
        if (!$fingerprintsComparison->isMatching()) {
            if ($this->hasAppsRegisteredAtAppServers()) {
                throw AppException::shopIdChangeSuggested($shopId, $fingerprintsComparison);
            }

            // The fingerprints changed and no app knows this shop ID yet, so the installation gets a new one.
            // Keeping it would let a copy of a shop register with apps under the original shop's ID.
            return $this->generateShopId();
        }

        return $this->shopId = $shopId;
    }

    public function regenerateAndSetShopId(?string $existingShopId = null): ShopId
    {
        $shopId = ShopId::v2(
            $existingShopId ?? Random::getAlphanumericString(16),
            $this->fingerprintGenerator->takeFingerprints(),
        );

        $this->setShopId($shopId);

        return $shopId;
    }

    public function deleteShopId(): void
    {
        $this->storeAppSecretsForRecovery();

        $this->systemConfigService->delete(self::SHOP_ID_SYSTEM_CONFIG_KEY, null, true);
        $this->systemConfigService->delete(self::SHOP_ID_SYSTEM_CONFIG_KEY_V2, null, false);

        $this->reset();

        $this->eventDispatcher->dispatch(new ShopIdDeletedEvent());
    }

    public function reset(): void
    {
        $this->shopId = null;
    }

    public function getStoredShopId(bool $migrateV1 = true): ?ShopId
    {
        /** @var ShopIdV2Config|null $shopIdV2 */
        $shopIdV2 = $this->systemConfigService->get(self::SHOP_ID_SYSTEM_CONFIG_KEY_V2);
        if (\is_array($shopIdV2)) {
            return ShopId::fromSystemConfig($shopIdV2);
        }

        if (!$migrateV1) {
            return null;
        }

        /** @var ShopIdV1Config|null $shopIdV1 */
        $shopIdV1 = $this->systemConfigService->get(self::SHOP_ID_SYSTEM_CONFIG_KEY);
        if (\is_array($shopIdV1)) {
            $shopIdV1 = ShopId::fromSystemConfig($shopIdV1);

            return $this->regenerateAndSetShopId($shopIdV1->id);
        }

        return null;
    }

    public function requiresResolution(ShopId $shopId): bool
    {
        if ($this->fingerprintGenerator->matchFingerprints($shopId->fingerprints)->isMatching()) {
            return false;
        }

        return $this->hasAppsRegisteredAtAppServers();
    }

    private function setShopId(ShopId $shopId): void
    {
        $oldShopId = $this->systemConfigService->get(self::SHOP_ID_SYSTEM_CONFIG_KEY_V2)
            ?? $this->systemConfigService->get(self::SHOP_ID_SYSTEM_CONFIG_KEY);
        if (\is_array($oldShopId)) {
            $oldShopId = ShopId::fromSystemConfig($oldShopId);
        } else {
            $oldShopId = null;
        }

        $this->systemConfigService->set(self::SHOP_ID_SYSTEM_CONFIG_KEY_V2, $shopId->toArray(), null, false);

        // A regeneration can keep the id while refreshing fingerprints (APP_URL move, V1->V2 upgrade);
        // that is not a change of shop identity, so the event only fires when the id actually differs.
        if ($oldShopId?->id !== $shopId->id) {
            $this->eventDispatcher->dispatch(new ShopIdChangedEvent($shopId, $oldShopId));
        }

        $this->shopId = $shopId;
    }

    private function hasAppsRegisteredAtAppServers(): bool
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(id) FROM app WHERE app_secret IS NOT NULL') > 0;
    }

    private function generateShopId(): ShopId
    {
        $lock = $this->lockFactory->createLock('app-shop-id-generation');
        $lock->acquire(true);
        ReplicaConnection::ensurePrimary();

        try {
            return $this->findShopIdGeneratedMeanwhile() ?? $this->regenerateAndSetShopId();
        } finally {
            $lock->release();
        }
    }

    private function findShopIdGeneratedMeanwhile(): ?ShopId
    {
        $shopId = $this->fetchStoredShopIdFromDatabase();
        if ($shopId === null || !$this->fingerprintGenerator->matchFingerprints($shopId->fingerprints)->isMatching()) {
            return null;
        }

        return $this->shopId = $shopId;
    }

    private function fetchStoredShopIdFromDatabase(): ?ShopId
    {
        $value = $this->connection->fetchOne(
            'SELECT configuration_value FROM system_config WHERE configuration_key = :key AND sales_channel_id IS NULL',
            ['key' => self::SHOP_ID_SYSTEM_CONFIG_KEY_V2],
        );

        if (!\is_string($value)) {
            return null;
        }

        /** @var array{_value: ShopIdV2Config} $config */
        $config = json_decode($value, true, flags: \JSON_THROW_ON_ERROR);

        return ShopId::fromSystemConfig($config['_value']);
    }

    /**
     * @codeCoverageIgnore
     *
     * @see \Shopware\Tests\Integration\Core\Framework\App\ShopId\ShopIdProviderTest::testStoresTheAppSecretsForRecoveryWhenDeletingTheShopId
     */
    private function storeAppSecretsForRecovery(): void
    {
        try {
            $shopId = $this->getStoredShopId(migrateV1: false);
        } catch (AppException) {
            return;
        }

        if ($shopId === null || !$this->fingerprintGenerator->matchFingerprints($shopId->fingerprints)->isMatching()) {
            return;
        }

        $expiresAt = $this->clock->now()->modify(self::APP_SECRET_RECOVERY_PERIOD);
        foreach ($this->connection->fetchAllKeyValue('SELECT name, app_secret FROM app WHERE app_secret IS NOT NULL') as $appName => $appSecret) {
            $unconfirmed = $this->appSecretStore->find(AppRegistrationService::APP_SECRET_TYPE_UNCONFIRMED, (string) $appName);
            $secrets = [(string) $appSecret, ...array_reverse(array_map(static fn (AppSecret $secret): string => $secret->secret, $unconfirmed))];

            foreach ($secrets as $secret) {
                $this->appSecretStore->forget(self::APP_SECRET_TYPE_RECOVERY, (string) $appName, $secret);
                $this->appSecretStore->add(self::APP_SECRET_TYPE_RECOVERY, new AppSecret((string) $appName, $secret, $expiresAt, ['shopId' => $shopId->id]));
            }
        }
    }
}
