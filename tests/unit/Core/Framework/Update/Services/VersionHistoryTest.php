<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Update\Services;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Update\Services\VersionHistory;
use Shopware\Core\Framework\Update\Services\VersionHistoryEntryType;
use Shopware\Core\Test\Stub\Framework\Adapter\Storage\ArrayKeyValueStorage;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(VersionHistory::class)]
class VersionHistoryTest extends TestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-04T10:00:00+00:00');
    }

    public function testRecordsAnInstall(): void
    {
        $versionHistory = new VersionHistory(new ArrayKeyValueStorage(), $this->clock, '6.7.17.0');

        $versionHistory->recordShopwareVersion(VersionHistoryEntryType::INSTALL);

        static::assertSame([
            ['version' => '6.7.17.0', 'recordedAt' => '2026-11-04T10:00:00+00:00', 'type' => 'install'],
        ], $versionHistory->shopwareVersions());
    }

    public function testAppendsAnUpdateToTheStoredHistoryOnlyOnce(): void
    {
        $storage = new ArrayKeyValueStorage([
            VersionHistory::SHOPWARE_VERSIONS_STORAGE_KEY => json_encode([
                ['version' => '6.7.16.0', 'recordedAt' => '2026-10-01T10:00:00+00:00', 'type' => 'install'],
            ]),
        ]);
        $versionHistory = new VersionHistory($storage, $this->clock, '6.7.17.0');

        $versionHistory->recordShopwareVersion(VersionHistoryEntryType::UPDATE);
        $this->clock->modify('+1 hour');
        $versionHistory->recordShopwareVersion(VersionHistoryEntryType::UPDATE);

        static::assertSame([
            ['version' => '6.7.16.0', 'recordedAt' => '2026-10-01T10:00:00+00:00', 'type' => 'install'],
            ['version' => '6.7.17.0', 'recordedAt' => '2026-11-04T10:00:00+00:00', 'type' => 'update'],
        ], $versionHistory->shopwareVersions());
    }

    public function testKeepsTheFirstArrivalOfAVersionAfterADowngrade(): void
    {
        $storage = new ArrayKeyValueStorage([
            VersionHistory::SHOPWARE_VERSIONS_STORAGE_KEY => json_encode([
                ['version' => '6.7.16.0', 'recordedAt' => '2026-09-01T10:00:00+00:00', 'type' => 'install'],
                ['version' => '6.7.17.0', 'recordedAt' => '2026-10-01T10:00:00+00:00', 'type' => 'update'],
            ]),
        ]);

        (new VersionHistory($storage, $this->clock, '6.7.16.0'))->recordShopwareVersion(VersionHistoryEntryType::UPDATE);
        $versionHistory = new VersionHistory($storage, $this->clock, '6.7.17.0');
        $versionHistory->recordShopwareVersion(VersionHistoryEntryType::UPDATE);

        static::assertSame([
            ['version' => '6.7.16.0', 'recordedAt' => '2026-09-01T10:00:00+00:00', 'type' => 'install'],
            ['version' => '6.7.17.0', 'recordedAt' => '2026-10-01T10:00:00+00:00', 'type' => 'update'],
        ], $versionHistory->shopwareVersions());
    }

    public function testStartsAFreshHistoryOnAReinstall(): void
    {
        $storage = new ArrayKeyValueStorage([
            VersionHistory::SHOPWARE_VERSIONS_STORAGE_KEY => json_encode([
                ['version' => '6.7.16.0', 'recordedAt' => '2026-09-01T10:00:00+00:00', 'type' => 'install'],
                ['version' => '6.7.17.0', 'recordedAt' => '2026-10-01T10:00:00+00:00', 'type' => 'update'],
            ]),
        ]);
        $versionHistory = new VersionHistory($storage, $this->clock, '6.7.17.0');

        $versionHistory->recordShopwareVersion(VersionHistoryEntryType::INSTALL);

        static::assertSame([
            ['version' => '6.7.17.0', 'recordedAt' => '2026-11-04T10:00:00+00:00', 'type' => 'install'],
        ], $versionHistory->shopwareVersions());
    }

    public function testReadsAnUnreadableStoredValueAsAnEmptyHistory(): void
    {
        $versionHistory = new VersionHistory(
            new ArrayKeyValueStorage([VersionHistory::SHOPWARE_VERSIONS_STORAGE_KEY => '{not json']),
            $this->clock,
            '6.7.17.0',
        );

        static::assertSame([], $versionHistory->shopwareVersions());
    }

    public function testKeepsTheLast24Entries(): void
    {
        $entries = array_map(
            static fn (int $minor): array => ['version' => '6.6.' . $minor . '.0', 'recordedAt' => '2024-01-01T10:00:00+00:00', 'type' => 'update'],
            range(0, 23),
        );
        $storage = new ArrayKeyValueStorage([VersionHistory::SHOPWARE_VERSIONS_STORAGE_KEY => $entries]);
        $versionHistory = new VersionHistory($storage, $this->clock, '6.7.17.0');

        $versionHistory->recordShopwareVersion(VersionHistoryEntryType::UPDATE);

        $history = $versionHistory->shopwareVersions();
        static::assertCount(24, $history);
        static::assertSame('6.6.1.0', $history[0]['version']);
        static::assertSame('6.7.17.0', $history[23]['version']);
    }

    public function testRecordsAPluginUpdateNextToTheShopwareVersions(): void
    {
        $versionHistory = new VersionHistory(new ArrayKeyValueStorage(), $this->clock, '6.7.17.0');
        $versionHistory->recordShopwareVersion(VersionHistoryEntryType::INSTALL);

        $versionHistory->recordPluginUpdate('SwagCommercial', '7.17.0', '7.18.0');

        static::assertSame([
            ['plugin' => 'SwagCommercial', 'from' => '7.17.0', 'to' => '7.18.0', 'recordedAt' => '2026-11-04T10:00:00+00:00'],
        ], $versionHistory->pluginUpdates());
        static::assertSame([
            ['version' => '6.7.17.0', 'recordedAt' => '2026-11-04T10:00:00+00:00', 'type' => 'install'],
        ], $versionHistory->shopwareVersions());
    }

    public function testIgnoresAPluginUpdateWithoutAVersionChange(): void
    {
        $versionHistory = new VersionHistory(new ArrayKeyValueStorage(), $this->clock, '6.7.17.0');

        $versionHistory->recordPluginUpdate('SwagCommercial', '7.18.0', '7.18.0');

        static::assertSame([], $versionHistory->pluginUpdates());
    }

    public function testDropsPluginUpdatesOlderThan30DaysOnTheNextUpdate(): void
    {
        $storage = new ArrayKeyValueStorage([
            VersionHistory::PLUGIN_UPDATES_STORAGE_KEY => json_encode([
                ['plugin' => 'SwagPayPal', 'from' => '10.8.0', 'to' => '10.9.0', 'recordedAt' => '2026-10-05T10:00:00+00:00'],
                ['plugin' => 'SwagCommercial', 'from' => '7.17.0', 'to' => '7.18.0', 'recordedAt' => '2026-10-05T10:00:01+00:00'],
            ]),
        ]);
        $versionHistory = new VersionHistory($storage, $this->clock, '6.7.17.0');

        $versionHistory->recordPluginUpdate('SwagCommercial', '7.18.0', '7.18.1');

        static::assertSame([
            ['plugin' => 'SwagCommercial', 'from' => '7.17.0', 'to' => '7.18.0', 'recordedAt' => '2026-10-05T10:00:01+00:00'],
            ['plugin' => 'SwagCommercial', 'from' => '7.18.0', 'to' => '7.18.1', 'recordedAt' => '2026-11-04T10:00:00+00:00'],
        ], $versionHistory->pluginUpdates());
    }
}
