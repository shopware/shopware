<?php declare(strict_types=1);

namespace Shopware\Core\System\User\Recovery;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Database\ReplicaConnection;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Owns the `user_recovery` table through plain SQL and stores only the SHA-256 verifier of a recovery token.
 *
 * @internal
 */
#[Package('fundamentals@framework')]
class UserRecoveryStorage
{
    private const VALIDITY = 'PT30M';

    private ?bool $legacyHashColumnExists = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Replaces any outstanding recovery of the user, so at most one token is redeemable per account.
     * The row id is regenerated so a queued flow holding a superseded id resolves to nothing.
     */
    public function issueToken(#[\SensitiveParameter] string $userId, #[\SensitiveParameter] string $token): ?UserRecoveryStruct
    {
        return RetryableTransaction::transactional($this->connection, function () use ($userId, $token): ?UserRecoveryStruct {
            $binaryUserId = Uuid::fromHexToBytes($userId);
            $user = $this->connection->fetchAssociative(
                'SELECT username, email, first_name, last_name FROM `user` WHERE id = :userId AND active = 1 FOR UPDATE',
                ['userId' => $binaryUserId]
            );

            if ($user === false) {
                return null;
            }

            $recoveryId = Uuid::randomBytes();
            $createdAt = \DateTimeImmutable::createFromInterface($this->clock->now());

            $row = [
                'id' => $recoveryId,
                'user_id' => $binaryUserId,
                'token_verifier' => $this->verifier($token),
                'created_at' => $createdAt->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ];

            // The legacy `hash` column is unused since 6.7 but still read by pre-upgrade nodes during a rolling
            // deployment. A random sentinel keeps it NOT NULL without ever matching an attacker's guessable value
            // (e.g. the `''` default), and is unrelated to $token so it never leaks it. Omitted once the 6.8
            // destructive migration has dropped the column.
            if ($this->legacyHashColumnExists()) {
                $row['hash'] = Random::getAlphanumericString(64);
            }

            $this->connection->delete('user_recovery', ['user_id' => $binaryUserId]);
            $this->connection->insert('user_recovery', $row);

            $user['created_at'] = $createdAt->format(Defaults::STORAGE_DATE_TIME_FORMAT);

            return $this->hydrate(Uuid::fromBytesToHex($recoveryId), $userId, $user);
        });
    }

    public function findRecovery(#[\SensitiveParameter] string $token): ?UserRecoveryStruct
    {
        ReplicaConnection::ensurePrimary();

        return $this->fetch(
            'r.token_verifier = :verifier',
            ['verifier' => $this->verifier($token)]
        );
    }

    public function findRecoveryById(string $recoveryId): ?UserRecoveryStruct
    {
        ReplicaConnection::ensurePrimary();

        return $this->fetch(
            'r.id = :recoveryId',
            ['recoveryId' => Uuid::fromHexToBytes($recoveryId)]
        );
    }

    /**
     * The conditional delete is the whole concurrency control: only the connection whose delete affected the
     * row may continue. A failure inside $updatePassword rolls the delete back, so the link stays redeemable.
     *
     * @param \Closure(string $userId): void $updatePassword
     */
    public function claim(#[\SensitiveParameter] string $token, \Closure $updatePassword): bool
    {
        $parameters = ['verifier' => $this->verifier($token), 'threshold' => $this->expiryThreshold()];

        return RetryableTransaction::transactional($this->connection, function () use ($parameters, $updatePassword): bool {
            // The locking read serialises competing claims and rechecks eligibility at redemption time.
            $userId = $this->connection->fetchOne(
                'SELECT r.user_id FROM user_recovery r
                 INNER JOIN `user` u ON u.id = r.user_id
                 WHERE r.token_verifier = :verifier AND r.created_at > :threshold AND u.active = 1
                 FOR UPDATE',
                $parameters
            );

            if ($userId === false) {
                return false;
            }

            $claimed = $this->connection->executeStatement(
                'DELETE FROM user_recovery WHERE token_verifier = :verifier AND created_at > :threshold',
                $parameters
            );

            if ($claimed !== 1) {
                return false;
            }

            $updatePassword(Uuid::fromBytesToHex($userId));

            return true;
        });
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function fetch(string $condition, array $parameters): ?UserRecoveryStruct
    {
        $row = $this->connection->fetchAssociative(
            'SELECT LOWER(HEX(r.id)) AS recovery_id, LOWER(HEX(r.user_id)) AS user_id, r.created_at,
                    u.username, u.email, u.first_name, u.last_name
             FROM user_recovery r
             INNER JOIN `user` u ON u.id = r.user_id
             WHERE ' . $condition . ' AND r.created_at > :threshold AND u.active = 1',
            [...$parameters, 'threshold' => $this->expiryThreshold()]
        );

        if ($row === false) {
            return null;
        }

        return $this->hydrate((string) $row['recovery_id'], (string) $row['user_id'], $row);
    }

    /**
     * @param array<string, mixed> $user
     */
    private function hydrate(string $recoveryId, string $userId, array $user): UserRecoveryStruct
    {
        return new UserRecoveryStruct(
            $recoveryId,
            $userId,
            (string) $user['username'],
            new \DateTimeImmutable((string) $user['created_at'], new \DateTimeZone('UTC')),
            new UserRecoveryRecipientStruct(
                (string) $user['email'],
                (string) ($user['first_name'] ?? ''),
                (string) ($user['last_name'] ?? ''),
            )
        );
    }

    private function verifier(#[\SensitiveParameter] string $token): string
    {
        return Hasher::hashSecretBinary($token);
    }

    private function expiryThreshold(): string
    {
        return $this->clock->now()
            ->sub(new \DateInterval(self::VALIDITY))
            ->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }

    private function legacyHashColumnExists(): bool
    {
        return $this->legacyHashColumnExists ??= TableHelper::columnExists($this->connection, 'user_recovery', 'hash');
    }
}
