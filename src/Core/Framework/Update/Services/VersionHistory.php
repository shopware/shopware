<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Update\Services;

use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @phpstan-type ShopwareVersionEntry array{version: string, recordedAt: string, type: value-of<VersionHistoryEntryType>}
 * @phpstan-type PluginUpdateEntry array{plugin: string, from: string, to: string, recordedAt: string}
 */
#[Package('framework')]
final readonly class VersionHistory
{
    final public const SHOPWARE_VERSIONS_STORAGE_KEY = 'core.versionHistory';

    final public const PLUGIN_UPDATES_STORAGE_KEY = 'core.pluginUpdateHistory';

    private const MAX_SHOPWARE_VERSIONS = 24;

    private const PLUGIN_UPDATES_PERIOD = '-30 days';

    public function __construct(
        private AbstractKeyValueStorage $storage,
        private ClockInterface $clock,
        private string $shopwareVersion,
    ) {
    }

    public function recordShopwareVersion(VersionHistoryEntryType $type): void
    {
        $entries = $type === VersionHistoryEntryType::INSTALL ? [] : $this->shopwareVersions();

        if (\in_array($this->shopwareVersion, array_column($entries, 'version'), true)) {
            return;
        }

        $entries[] = [
            'version' => $this->shopwareVersion,
            'recordedAt' => $this->clock->now()->format(\DateTimeInterface::ATOM),
            'type' => $type->value,
        ];

        $this->storage->set(
            self::SHOPWARE_VERSIONS_STORAGE_KEY,
            \array_slice($entries, -self::MAX_SHOPWARE_VERSIONS)
        );
    }

    public function recordPluginUpdate(string $plugin, string $from, string $to): void
    {
        if ($from === $to) {
            return;
        }

        $now = $this->clock->now();
        $periodStart = $now->modify(self::PLUGIN_UPDATES_PERIOD);

        $entries = array_filter(
            $this->pluginUpdates(),
            static fn (array $entry): bool => new \DateTimeImmutable($entry['recordedAt']) > $periodStart,
        );

        $entries[] = [
            'plugin' => $plugin,
            'from' => $from,
            'to' => $to,
            'recordedAt' => $now->format(\DateTimeInterface::ATOM),
        ];

        $this->storage->set(
            self::PLUGIN_UPDATES_STORAGE_KEY,
            array_values($entries),
        );
    }

    /**
     * @return list<ShopwareVersionEntry>
     */
    public function shopwareVersions(): array
    {
        /** @var list<ShopwareVersionEntry> $entries */
        $entries = $this->read(self::SHOPWARE_VERSIONS_STORAGE_KEY);

        return $entries;
    }

    /**
     * @return list<PluginUpdateEntry>
     */
    public function pluginUpdates(): array
    {
        /** @var list<PluginUpdateEntry> $entries */
        $entries = $this->read(self::PLUGIN_UPDATES_STORAGE_KEY);

        return $entries;
    }

    /**
     * @return array<mixed>
     */
    private function read(string $key): array
    {
        $stored = $this->storage->get($key, []);

        if (\is_string($stored)) {
            $stored = \json_decode($stored, true);
        }

        if (!\is_array($stored)) {
            return [];
        }

        return $stored;
    }
}
