<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 *
 * @phpstan-type State array{username: string, active: int|null, reset_hash: ?string, reset_until: int|string|null, setup_hash: ?string, setup_until: int|string|null, last_step: int|string|null, attempts: int|string|null, retry_at: int|string|null, legacy_secret: ?string, legacy_pending: ?string}
 */
#[Package('framework')]
class LocalMfa
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
        private readonly TotpAuthenticator $authenticator,
        private readonly TotpSecrets $secrets,
        private readonly LoggerInterface $logger,
        private readonly MfaPolicy $policy,
        private readonly MfaProof $proof,
    ) {
    }

    /**
     * Called after password validation. The grant holds the row lock until token issuance.
     *
     * @param array<string, mixed> $body
     */
    public function authenticate(string $id, #[\SensitiveParameter] array $body): ?int
    {
        $state = $this->lock($id);
        $minutes = $this->policy->maxAge($id);
        if ($minutes !== null && !$state['active'] && $state['reset_hash'] === null) {
            // A password alone must not authorize the first authenticator after enforcement starts.
            throw ApiException::mfaChallenge('mfa_enrollment_required');
        }
        $now = $this->clock->now()->getTimestamp();
        $interactive = ($body['scope'] ?? '') === 'write';
        $action = $body['mfa_action'] ?? null;
        $code = \is_string($body['totp'] ?? null) ? $body['totp'] : '';
        $ticket = \is_string($body['mfa_ticket'] ?? null) ? $body['mfa_ticket'] : '';

        if ($state['retry_at'] > $now) {
            throw ApiException::mfaChallenge('mfa_throttled');
        }

        if ($action === 'confirm') {
            if (!$this->validTicket($state['setup_hash'], (int) $state['setup_until'], $ticket, $now)) {
                throw ApiException::mfaChallenge('mfa_expired');
            }
            $secret = $this->secrets->get($id, true, $state['legacy_pending']);
            $step = $this->verify($id, $secret, $code, $now, -1, (int) $state['attempts']);
            $this->secrets->put($id, $secret, false);
            $this->secrets->delete($id, true);
            $this->update($id, [
                'active' => 1,
                'last_step' => $step,
                'setup_hash' => null,
                'setup_until' => null,
                'reset_hash' => null,
                'reset_until' => null,
            ]);
            $this->revoke($id);
            $this->logger->notice('Administration authenticator enrolled', ['userId' => $id]);

            if ($interactive) {
                $this->proof->remember($id, $minutes, $now);
            }

            return $now;
        }

        if ($state['reset_hash'] !== null) {
            if (!$this->validTicket($state['reset_hash'], (int) $state['reset_until'], $ticket, $now)) {
                throw ApiException::mfaChallenge('mfa_reset_required');
            }
            // Keep the account locked if this setup is abandoned or expires.
            $this->update($id, ['reset_until' => 0]);
            $this->begin($id, $state['username'], $now);
        }

        if ($state['active']) {
            if ($code === '') {
                if ($interactive && $action === null && ($verified = $this->proof->remembered($id, $minutes)) !== null) {
                    return $verified;
                }
                throw ApiException::mfaChallenge('mfa_required');
            }

            $secret = $this->secrets->get($id, false, $state['legacy_secret']);
            $step = $this->verify($id, $secret, $code, $now, (int) $state['last_step'], (int) $state['attempts']);
            $this->update($id, ['last_step' => $step]);
        }

        if ($action === 'setup') {
            $this->begin($id, $state['username'], $now);
        }

        if ($interactive && $state['active']) {
            $this->proof->remember($id, $minutes, $now);
        }

        return $state['active'] ? $now : null;
    }

    public function origin(string $id, string $token): ?string
    {
        return $this->proof->origin($id, $token);
    }

    public function bindSso(string $id, string $token, int $expires): void
    {
        $this->proof->bindSso($id, $token, $expires);
    }

    public function refresh(string $id, string $token): ?int
    {
        return $this->proof->refresh($id, $token, $this->policy->maxAge($id));
    }

    public function bindRefresh(string $id, string $token, int $verifiedAt, int $expires): void
    {
        $this->proof->bindRefresh($id, $token, $verifiedAt, $expires);
    }

    public function reset(string $id, ?string $actor): string
    {
        return $this->connection->transactional(function () use ($id, $actor): string {
            $this->lock($id);
            $token = bin2hex(random_bytes(24));
            $this->ensureRow($id);
            $this->secrets->delete($id, true);
            $this->secrets->delete($id, false);
            $this->update($id, [
                'active' => 0,
                'last_step' => null,
                'setup_hash' => null,
                'setup_until' => null,
                'reset_hash' => Hasher::hashSecretBinary($token),
                'reset_until' => $this->clock->now()->getTimestamp() + 900,
                'attempts' => 0,
                'retry_at' => 0,
            ]);
            $this->revoke($id);
            $this->logger->notice('Administration authenticator reset', ['userId' => $id, 'actor' => $actor ?? 'CLI']);

            return $token;
        });
    }

    /**
     * @return array<string, string>
     */
    public function states(): array
    {
        $result = [];
        foreach ($this->connection->fetchAllAssociative('SELECT user_id, active FROM user_totp WHERE active = 1 OR reset_hash IS NOT NULL') as $row) {
            $result[Uuid::fromBytesToHex($row['user_id'])] = $row['active'] ? 'enabled' : 'reset';
        }

        return $result;
    }

    private function begin(string $id, string $username, int $now): never
    {
        $setup = $this->authenticator->create($username);
        $ticket = bin2hex(random_bytes(24));
        $this->ensureRow($id);
        $this->secrets->put($id, $setup['secret'], true);
        $this->update($id, ['setup_hash' => Hasher::hashSecretBinary($ticket), 'setup_until' => $now + 600]);

        throw ApiException::mfaChallenge('mfa_setup', ['ticket' => $ticket] + $setup);
    }

    private function verify(string $id, #[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, int $now, int $last, int $attempts): int
    {
        $step = $this->authenticator->match($secret, $code, $now, $last);
        if ($step === null) {
            $this->update($id, ['attempts' => $attempts + 1, 'retry_at' => $attempts >= 4 ? $now + 300 : 0]);

            throw ApiException::mfaChallenge('mfa_invalid');
        }
        $this->update($id, ['attempts' => 0, 'retry_at' => 0]);

        return $step;
    }

    private function validTicket(?string $hash, int $until, #[\SensitiveParameter] string $ticket, int $now): bool
    {
        return $hash !== null && $until > $now && hash_equals($hash, Hasher::hashSecretBinary($ticket));
    }

    /**
     * @return State
     */
    private function lock(string $id): array
    {
        /** @var State|false $state */
        $state = $this->connection->fetchAssociative(
            'SELECT u.username, t.* FROM user u LEFT JOIN user_totp t ON t.user_id = u.id WHERE u.id = ? FOR UPDATE',
            [Uuid::fromHexToBytes($id)]
        );
        if (!$state) {
            throw ApiException::resourceNotFound('user', ['id' => $id]);
        }

        return $state;
    }

    private function ensureRow(string $id): void
    {
        $this->connection->executeStatement('INSERT INTO user_totp (user_id) VALUES (?) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id)', [Uuid::fromHexToBytes($id)]);
    }

    /**
     * @param array<string, int|string|null> $fields
     */
    private function update(string $id, array $fields): void
    {
        $this->connection->update('user_totp', $fields, ['user_id' => Uuid::fromHexToBytes($id)]);
    }

    private function revoke(string $id): void
    {
        $this->proof->revoke($id);
        $bytes = Uuid::fromHexToBytes($id);
        $this->connection->update('user', ['last_updated_password_at' => $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT)], ['id' => $bytes]);
        $this->connection->delete('refresh_token', ['user_id' => $bytes]);
        $this->connection->delete('oauth_auth_code', ['user_id' => $bytes]);
    }
}
