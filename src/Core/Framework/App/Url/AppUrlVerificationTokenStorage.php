<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\Url;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\App\Url\AppUrlVerificationTokenStorageTest
 */
#[Package('framework')]
class AppUrlVerificationTokenStorage
{
    private const KEY_PREFIX = 'core.appUrlVerification.';

    private const LIFETIME_SECONDS = 120;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function save(string $runId, #[\SensitiveParameter] string $token): void
    {
        $this->deleteExpired();

        $this->connection->executeStatement(
            'INSERT INTO system_config (id, configuration_key, configuration_value, sales_channel_id, created_at)
            VALUES (:id, :key, :value, NULL, UTC_TIMESTAMP(3))',
            [
                'id' => Uuid::randomBytes(),
                'key' => self::KEY_PREFIX . $runId,
                'value' => json_encode(['_value' => $token], \JSON_THROW_ON_ERROR),
            ]
        );
    }

    public function get(string $runId): ?string
    {
        $token = $this->connection->fetchOne(
            'SELECT JSON_VALUE(configuration_value, \'$._value\') FROM system_config
            WHERE configuration_key = :key AND sales_channel_id IS NULL
            AND created_at > UTC_TIMESTAMP(3) - INTERVAL :lifetime SECOND',
            ['key' => self::KEY_PREFIX . $runId, 'lifetime' => self::LIFETIME_SECONDS]
        );

        if ($token === false) {
            return null;
        }

        \assert(\is_string($token));

        return $token;
    }

    public function delete(string $runId): void
    {
        $this->connection->delete('system_config', ['configuration_key' => self::KEY_PREFIX . $runId]);
    }

    private function deleteExpired(): void
    {
        $this->connection->executeStatement(
            'DELETE FROM system_config
            WHERE configuration_key LIKE :prefix AND created_at <= UTC_TIMESTAMP(3) - INTERVAL :lifetime SECOND',
            ['prefix' => self::KEY_PREFIX . '%', 'lifetime' => self::LIFETIME_SECONDS]
        );
    }
}
