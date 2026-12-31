<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\Recovery;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\App\Recovery\AppSecretStoreTest
 */
#[Package('framework')]
readonly class AppSecretStore
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    public function add(string $type, AppSecret $secret): void
    {
        $this->connection->insert('app_recovery', [
            'type' => $type,
            'app_name' => $secret->appName,
            'secret' => $secret->secret,
            'expires_at' => $secret->expiresAt?->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'payload' => $secret->payload === [] ? null : json_encode($secret->payload, \JSON_THROW_ON_ERROR),
            'created_at' => $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    /**
     * @return list<AppSecret> newest first
     */
    public function find(string $type, ?string $appName = null): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT app_name, secret, expires_at, payload FROM app_recovery
            WHERE type = :type AND (:app_name IS NULL OR app_name = :app_name) AND (expires_at IS NULL OR expires_at > :now)
            ORDER BY id DESC',
            ['type' => $type, 'app_name' => $appName, 'now' => $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT)]
        );

        return array_map($this->toAppSecret(...), $rows);
    }

    public function has(string $type, string $appName): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM app_recovery WHERE type = :type AND app_name = :app_name AND (expires_at IS NULL OR expires_at > :now)',
            ['type' => $type, 'app_name' => $appName, 'now' => $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT)]
        ) !== false;
    }

    public function forget(string $type, string $appName, #[\SensitiveParameter] ?string $secret = null): void
    {
        $criteria = ['type' => $type, 'app_name' => $appName];
        if ($secret !== null) {
            $criteria['secret'] = $secret;
        }

        $this->connection->delete('app_recovery', $criteria);
    }

    public function forgetType(string $type): void
    {
        $this->connection->delete('app_recovery', ['type' => $type]);
    }

    public function deleteExpired(): void
    {
        $this->connection->executeStatement('DELETE FROM app_recovery WHERE expires_at <= :now', ['now' => $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT)]);
    }

    /**
     * @param array<string, string|null> $row
     */
    private function toAppSecret(array $row): AppSecret
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) ($row['payload'] ?? '[]'), true, 512, \JSON_THROW_ON_ERROR);

        return new AppSecret(
            (string) $row['app_name'],
            (string) $row['secret'],
            $row['expires_at'] === null ? null : new \DateTimeImmutable((string) $row['expires_at']),
            $payload,
        );
    }
}
