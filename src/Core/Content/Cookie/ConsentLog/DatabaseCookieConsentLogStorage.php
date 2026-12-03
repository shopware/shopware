<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cookie\ConsentLog;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Keeps the consent log in the `cookie_consent_log` and `cookie_consent_config_snapshot`
 * tables of the shop database.
 *
 * Snapshots are never deleted: they hold no personal data, there is one row per
 * configuration hash, and keeping them is what lets a decision be written with a
 * single insert instead of a transaction that guards against a concurrent cleanup.
 *
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Content\Cookie\ConsentLog\DatabaseCookieConsentLogStorageTest
 *
 * @phpstan-type LogRow array{
 *     id: string,
 *     consent_id: string,
 *     consent_action: string,
 *     group_decisions: string,
 *     accepted_cookies: string,
 *     config_hash: string,
 *     sales_channel_id: string,
 *     language_id: string,
 *     created_at: string
 * }
 */
#[Package('framework')]
final class DatabaseCookieConsentLogStorage implements CookieConsentLogStorageInterface
{
    public const NAME = 'database';

    private const DELETE_BATCH_SIZE = 10000;

    private const READ_BATCH_SIZE = 1000;

    private const SELECT_LOG = 'SELECT `id`, `consent_id`, `consent_action`, `group_decisions`, `accepted_cookies`, `config_hash`,
        LOWER(HEX(`sales_channel_id`)) AS `sales_channel_id`, LOWER(HEX(`language_id`)) AS `language_id`, `created_at`
        FROM `cookie_consent_log`';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function log(CookieConsentRecord $record): void
    {
        $this->connection->insert('cookie_consent_log', [
            'id' => Uuid::randomBytes(),
            'consent_id' => $record->consentId,
            'consent_action' => $record->consentAction->value,
            'group_decisions' => json_encode(
                array_map(static fn (CookieConsentDecision $decision) => $decision->value, $record->groupDecisions),
                \JSON_THROW_ON_ERROR | \JSON_FORCE_OBJECT,
            ),
            'accepted_cookies' => json_encode($record->acceptedCookies, \JSON_THROW_ON_ERROR),
            'config_hash' => $record->configHash,
            'sales_channel_id' => Uuid::fromHexToBytes($record->salesChannelId),
            'language_id' => Uuid::fromHexToBytes($record->languageId),
            'created_at' => $this->toStorageDate($record->createdAt),
        ]);
    }

    /**
     * A known hash keeps its first snapshot. Only the duplicate is skipped, every other
     * error is raised, so a decision is never stored without its snapshot.
     */
    public function snapshot(CookieConsentConfigSnapshot $snapshot): void
    {
        $this->connection->executeStatement(
            'INSERT INTO `cookie_consent_config_snapshot` (`id`, `config_hash`, `cookie_groups`, `created_at`)
            VALUES (:id, :configHash, :cookieGroups, :createdAt)
            ON DUPLICATE KEY UPDATE `id` = `id`',
            [
                'id' => Uuid::randomBytes(),
                'configHash' => $snapshot->configHash,
                'cookieGroups' => json_encode($snapshot->cookieGroups, \JSON_THROW_ON_ERROR),
                'createdAt' => $this->toStorageDate($snapshot->createdAt),
            ],
        );
    }

    public function getSnapshotJson(string $configHash): ?string
    {
        $row = $this->connection->fetchAssociative(
            'SELECT `config_hash`, `cookie_groups`, `created_at` FROM `cookie_consent_config_snapshot` WHERE `config_hash` = :configHash',
            ['configHash' => $configHash],
        );

        if ($row === false) {
            return null;
        }

        $createdAt = new \DateTimeImmutable($row['created_at'], new \DateTimeZone('UTC'));

        return \sprintf(
            '{"configHash":%s,"cookieGroups":%s,"createdAt":%s}',
            json_encode($row['config_hash'], \JSON_THROW_ON_ERROR),
            $row['cookie_groups'],
            json_encode($createdAt->format(\DateTimeInterface::RFC3339_EXTENDED), \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Deletes in batches so a large table does not hold locks for too long
     */
    public function cleanup(\DateTimeInterface $before): void
    {
        do {
            $deleted = (int) $this->connection->executeStatement(
                'DELETE FROM `cookie_consent_log` WHERE `created_at` < :before LIMIT ' . self::DELETE_BATCH_SIZE,
                ['before' => $this->toStorageDate($before)],
            );
        } while ($deleted === self::DELETE_BATCH_SIZE);
    }

    /**
     * Pages by (created_at, id) instead of OFFSET, so an export of a large table does
     * not get slower with every batch.
     */
    public function iterate(\DateTimeInterface $from, \DateTimeInterface $to, ?string $salesChannelId = null): iterable
    {
        $parameters = [
            'from' => $this->toStorageDate($from),
            'to' => $this->toStorageDate($to),
        ];
        $conditions = ['`created_at` >= :from', '`created_at` < :to'];

        if ($salesChannelId !== null) {
            $conditions[] = '`sales_channel_id` = :salesChannelId';
            $parameters['salesChannelId'] = Uuid::fromHexToBytes($salesChannelId);
        }

        $keysetCondition = '';
        do {
            /** @var list<LogRow> $rows */
            $rows = $this->connection->fetchAllAssociative(
                self::SELECT_LOG
                . ' WHERE ' . implode(' AND ', $conditions) . $keysetCondition
                . ' ORDER BY `created_at`, `id` LIMIT ' . self::READ_BATCH_SIZE,
                $parameters,
            );

            foreach ($rows as $row) {
                yield $this->hydrate($row);
            }

            $last = end($rows);
            if ($last !== false) {
                $keysetCondition = ' AND (`created_at` > :lastCreatedAt OR (`created_at` = :lastCreatedAt AND `id` > :lastId))';
                $parameters['lastCreatedAt'] = $last['created_at'];
                $parameters['lastId'] = $last['id'];
            }
        } while (\count($rows) === self::READ_BATCH_SIZE);
    }

    /**
     * The columns hold UTC, so a date with another timezone is converted first. Works on a copy,
     * so a mutable `DateTime` of the caller keeps its timezone.
     */
    private function toStorageDate(\DateTimeInterface $dateTime): string
    {
        return \DateTimeImmutable::createFromInterface($dateTime)
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }

    /**
     * @param LogRow $row
     */
    private function hydrate(array $row): CookieConsentRecord
    {
        /** @var array<string, string> $groupDecisions */
        $groupDecisions = json_decode($row['group_decisions'], true, 512, \JSON_THROW_ON_ERROR);
        /** @var list<string> $acceptedCookies */
        $acceptedCookies = json_decode($row['accepted_cookies'], true, 512, \JSON_THROW_ON_ERROR);

        return new CookieConsentRecord(
            consentId: $row['consent_id'],
            consentAction: CookieConsentAction::from($row['consent_action']),
            groupDecisions: array_map(CookieConsentDecision::from(...), $groupDecisions),
            acceptedCookies: $acceptedCookies,
            configHash: $row['config_hash'],
            salesChannelId: $row['sales_channel_id'],
            languageId: $row['language_id'],
            createdAt: new \DateTimeImmutable($row['created_at'], new \DateTimeZone('UTC')),
        );
    }
}
