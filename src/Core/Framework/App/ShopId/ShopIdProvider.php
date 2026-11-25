<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\ShopId;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Exception\ShopIdChangeSuggestedException;
use Shopware\Core\Framework\App\Lifecycle\Registration\AppRegistrationService;
use Shopware\Core\Framework\App\Recovery\AppSecret;
use Shopware\Core\Framework\App\Recovery\AppSecretStore;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\System\SystemConfig\SystemConfigService;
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

        $shopId = $this->fetchShopIdFromSystemConfig() ?? $this->regenerateAndSetShopId();

        $fingerprintsComparison = $this->fingerprintGenerator->matchFingerprints($shopId->fingerprints);
        if (!$fingerprintsComparison->isMatching()) {
            if ($this->hasAppsRegisteredAtAppServers()) {
                throw AppException::shopIdChangeSuggested($shopId, $fingerprintsComparison);
            }

            // if the shop does not have any apps we can update the existing shop id value
            // with the new APP_URL as no app knows the shop id
            return $this->regenerateAndSetShopId($shopId->id);
        }

        return $this->shopId = $shopId;
    }

    /**
     * Compares the fingerprints of the stored shop ID with the current ones, without changing anything.
     * Null when no shop ID with fingerprints is stored yet.
     */
    public function compareFingerprints(): ?FingerprintComparisonResult
    {
        /** @var ShopIdV2Config|null $shopIdV2 */
        $shopIdV2 = $this->systemConfigService->get(self::SHOP_ID_SYSTEM_CONFIG_KEY_V2);
        if (!\is_array($shopIdV2)) {
            return null;
        }

        return $this->fingerprintGenerator->matchFingerprints(ShopId::fromSystemConfig($shopIdV2)->fingerprints);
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

    private function fetchShopIdFromSystemConfig(bool $migrateV1 = true): ?ShopId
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

    /**
     * @codeCoverageIgnore
     *
     * @see \Shopware\Tests\Integration\Core\Framework\App\ShopId\ShopIdProviderTest::testStoresTheAppSecretsForRecoveryWhenDeletingTheShopId
     */
    private function storeAppSecretsForRecovery(): void
    {
        try {
            $shopId = $this->fetchShopIdFromSystemConfig(migrateV1: false);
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
