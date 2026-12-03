<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Cookie\ConsentLog;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cookie\ConsentLog\CookieConsentAction;
use Shopware\Core\Content\Cookie\ConsentLog\CookieConsentConfigSnapshot;
use Shopware\Core\Content\Cookie\ConsentLog\CookieConsentDecision;
use Shopware\Core\Content\Cookie\ConsentLog\CookieConsentRecord;
use Shopware\Core\Content\Cookie\ConsentLog\DatabaseCookieConsentLogStorage;
use Shopware\Core\Content\Cookie\Struct\CookieEntry;
use Shopware\Core\Content\Cookie\Struct\CookieEntryCollection;
use Shopware\Core\Content\Cookie\Struct\CookieGroup;
use Shopware\Core\Content\Cookie\Struct\CookieGroupCollection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('framework')]
class DatabaseCookieConsentLogStorageTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private const OTHER_SALES_CHANNEL = '0189f0c6d9a273f8a4e3c4b1d5f2e6a7';

    private Connection $connection;

    private DatabaseCookieConsentLogStorage $storage;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->storage = new DatabaseCookieConsentLogStorage($this->connection);
    }

    public function testARecordSurvivesTheRoundTrip(): void
    {
        $record = $this->record('visitor-a', new \DateTimeImmutable('2026-07-13 12:00:00.123'), [
            'consentAction' => CookieConsentAction::ACCEPT_SELECTED,
            'groupDecisions' => [
                'cookie.groupRequired' => CookieConsentDecision::ACCEPTED,
                'cookie.groupStatistical' => CookieConsentDecision::PARTIAL,
            ],
            'acceptedCookies' => ['lorem'],
        ]);

        $this->storage->log($record);

        static::assertEquals([$record], [...$this->storage->iterate(new \DateTimeImmutable('2026-07-13'), new \DateTimeImmutable('2026-07-14'))]);
    }

    public function testASnapshotIsStoredOncePerHash(): void
    {
        $group = new CookieGroup('cookie.groupStatistical');
        $group->name = 'Statistics';
        $group->setEntries(new CookieEntryCollection([new CookieEntry('lorem')]));

        $this->storage->snapshot(new CookieConsentConfigSnapshot('hash', new CookieGroupCollection([$group]), new \DateTimeImmutable('2026-07-13 12:00:00')));
        // A later call with the same hash keeps the original row
        $this->storage->snapshot(new CookieConsentConfigSnapshot('hash', new CookieGroupCollection(), new \DateTimeImmutable('2026-07-14 12:00:00')));

        $rows = $this->connection->fetchAllAssociative('SELECT `config_hash`, `cookie_groups`, `created_at` FROM `cookie_consent_config_snapshot`');
        static::assertCount(1, $rows);
        static::assertSame('hash', $rows[0]['config_hash']);
        static::assertSame('2026-07-13 12:00:00.000', $rows[0]['created_at']);

        $cookieGroups = json_decode((string) $rows[0]['cookie_groups'], true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($cookieGroups);
        static::assertCount(1, $cookieGroups);
        static::assertSame('cookie.groupStatistical', $cookieGroups[0]['technicalName']);
        static::assertSame('Statistics', $cookieGroups[0]['name']);
        static::assertSame('lorem', $cookieGroups[0]['entries'][0]['cookie']);
    }

    public function testAStoredSnapshotRetainsItsCookieGroupsAndIsReadBackInUtc(): void
    {
        $group = new CookieGroup('cookie.groupStatistical');
        $group->addArrayExtension('custom', ['settings' => new \stdClass(), 'options' => (object) ['a', 'b']]);

        $groups = new CookieGroupCollection([$group]);
        $snapshot = new CookieConsentConfigSnapshot('hash', $groups, new \DateTimeImmutable('2026-07-13 14:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->storage->snapshot($snapshot);

        $storedJson = $this->storage->getSnapshotJson('hash');

        static::assertNotNull($storedJson);
        $expectedJson = json_encode([
            'configHash' => 'hash',
            'cookieGroups' => $groups,
            'createdAt' => '2026-07-13T12:00:00.000+00:00',
        ], \JSON_THROW_ON_ERROR);
        static::assertEquals(
            json_decode($expectedJson, flags: \JSON_THROW_ON_ERROR),
            json_decode($storedJson, flags: \JSON_THROW_ON_ERROR),
        );
    }

    public function testAnUnknownSnapshotIsNull(): void
    {
        static::assertNull($this->storage->getSnapshotJson('unknown-hash'));
    }

    public function testASnapshotThatCannotBeStoredIsNotSkippedSilently(): void
    {
        // Longer than the `config_hash` column, so the database rejects it instead of treating it as a duplicate
        $this->expectException(DriverException::class);

        $this->storage->snapshot(new CookieConsentConfigSnapshot(str_repeat('a', 256), new CookieGroupCollection(), new \DateTimeImmutable('2026-07-13 12:00:00')));
    }

    public function testCleanupDeletesOldDecisionsButKeepsSnapshots(): void
    {
        $this->storage->snapshot(new CookieConsentConfigSnapshot('old-hash', new CookieGroupCollection(), new \DateTimeImmutable('2025-01-01 12:00:00')));
        $this->storage->log($this->record('expired', new \DateTimeImmutable('2026-03-14 11:59:59.999')));
        $this->storage->log($this->record('kept', new \DateTimeImmutable('2026-03-14 12:00:00.000')));

        $this->storage->cleanup(new \DateTimeImmutable('2026-03-14 12:00:00'));

        static::assertSame(['kept'], $this->connection->fetchFirstColumn('SELECT `consent_id` FROM `cookie_consent_log`'));
        static::assertSame(['old-hash'], $this->connection->fetchFirstColumn('SELECT `config_hash` FROM `cookie_consent_config_snapshot`'));
    }

    public function testIterateFiltersByRangeAndSalesChannel(): void
    {
        $this->storage->log($this->record('before-range', new \DateTimeImmutable('2026-06-30 23:59:59.999')));
        $this->storage->log($this->record('in-range', new \DateTimeImmutable('2026-07-01 00:00:00')));
        $this->storage->log($this->record('other-channel', new \DateTimeImmutable('2026-07-02 00:00:00'), ['salesChannelId' => self::OTHER_SALES_CHANNEL]));
        $this->storage->log($this->record('at-upper-bound', new \DateTimeImmutable('2026-08-01 00:00:00')));

        $all = $this->storage->iterate(new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2026-08-01'));
        static::assertSame(['in-range', 'other-channel'], $this->consentIds($all));

        $oneChannel = $this->storage->iterate(new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2026-08-01'), TestDefaults::SALES_CHANNEL);
        static::assertSame(['in-range'], $this->consentIds($oneChannel));
    }

    public function testDatesWithAnotherTimezoneAreConvertedToUtc(): void
    {
        // 14:30 in Berlin is 12:30 UTC
        $this->storage->log($this->record('berlin', new \DateTimeImmutable('2026-07-13 14:30:00', new \DateTimeZone('Europe/Berlin'))));
        $this->storage->log($this->record('utc', new \DateTimeImmutable('2026-07-13 13:30:00', new \DateTimeZone('UTC'))));

        static::assertSame(
            ['berlin' => '2026-07-13 12:30:00.000', 'utc' => '2026-07-13 13:30:00.000'],
            $this->connection->fetchAllKeyValue('SELECT `consent_id`, `created_at` FROM `cookie_consent_log` ORDER BY `created_at`'),
        );

        // 14:00 to 15:00 in Berlin is 12:00 to 13:00 UTC
        $from = new \DateTime('2026-07-13 14:00:00', new \DateTimeZone('Europe/Berlin'));
        $to = new \DateTime('2026-07-13 15:00:00', new \DateTimeZone('Europe/Berlin'));

        $records = [...$this->storage->iterate($from, $to)];
        static::assertSame(['berlin'], $this->consentIds($records));
        static::assertSame('2026-07-13T12:30:00+00:00', $records[0]->createdAt->format(\DATE_ATOM));

        // 15:00 in Berlin is 13:00 UTC, so only the earlier decision is deleted
        $this->storage->cleanup($to);
        static::assertSame(['utc'], $this->connection->fetchFirstColumn('SELECT `consent_id` FROM `cookie_consent_log`'));

        static::assertSame('2026-07-13 14:00:00 Europe/Berlin', $from->format('Y-m-d H:i:s e'));
    }

    public function testIteratePagesThroughMoreThanOneBatchWithoutSkippingOrRepeating(): void
    {
        // Same timestamp for every row, so the id tie-breaker of the keyset pagination is exercised
        $createdAt = (new \DateTimeImmutable('2026-07-13 12:00:00'))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $rows = [];
        for ($i = 0; $i < 1001; ++$i) {
            $rows[] = \sprintf(
                '(%s, \'visitor-%04d\', \'accept_all\', \'{}\', \'[]\', \'hash\', %s, %s, \'%s\')',
                $this->connection->quote(Uuid::randomBytes()),
                $i,
                $this->connection->quote(Uuid::fromHexToBytes(TestDefaults::SALES_CHANNEL)),
                $this->connection->quote(Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)),
                $createdAt,
            );
        }
        $this->connection->executeStatement(
            'INSERT INTO `cookie_consent_log` (`id`, `consent_id`, `consent_action`, `group_decisions`, `accepted_cookies`, `config_hash`, `sales_channel_id`, `language_id`, `created_at`) VALUES '
            . implode(', ', $rows),
        );

        $consentIds = $this->consentIds($this->storage->iterate(new \DateTimeImmutable('2026-07-13'), new \DateTimeImmutable('2026-07-14')));

        static::assertCount(1001, $consentIds);
        static::assertCount(1001, array_unique($consentIds));
    }

    /**
     * @param iterable<CookieConsentRecord> $records
     *
     * @return list<string>
     */
    private function consentIds(iterable $records): array
    {
        $consentIds = [];
        foreach ($records as $record) {
            $consentIds[] = $record->consentId;
        }

        return $consentIds;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function record(string $consentId, \DateTimeImmutable $createdAt, array $overrides = []): CookieConsentRecord
    {
        return new CookieConsentRecord(
            consentId: $consentId,
            consentAction: $overrides['consentAction'] ?? CookieConsentAction::ACCEPT_ALL,
            groupDecisions: $overrides['groupDecisions'] ?? ['cookie.groupRequired' => CookieConsentDecision::ACCEPTED],
            acceptedCookies: $overrides['acceptedCookies'] ?? [],
            configHash: 'hash',
            salesChannelId: $overrides['salesChannelId'] ?? TestDefaults::SALES_CHANNEL,
            languageId: Defaults::LANGUAGE_SYSTEM,
            createdAt: $createdAt,
        );
    }
}
