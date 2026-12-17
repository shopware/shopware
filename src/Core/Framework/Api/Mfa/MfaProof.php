<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('framework')]
final class MfaProof
{
    public const RESPONSE_COOKIE = 'shopware.mfa.response_cookie';
    private const COOKIE = '__Host-sw-admin-mfa';

    public function __construct(
        private readonly Connection $connection,
        private readonly RequestStack $requests,
        private readonly ClockInterface $clock,
    ) {
    }

    public function remembered(string $id, ?int $minutes): ?int
    {
        $request = $this->requests->getCurrentRequest();
        if (!$minutes || !$request?->isSecure()) {
            return null;
        }
        $token = $request->cookies->getString(self::COOKIE);
        if ($token === '') {
            return null;
        }

        return $this->lookup($id, 'device:' . $token, $minutes);
    }

    public function remember(string $id, ?int $minutes, int $verifiedAt): void
    {
        $request = $this->requests->getCurrentRequest();
        if (!$minutes || !$request?->isSecure()) {
            return;
        }

        $token = bin2hex(random_bytes(32));
        $expires = $verifiedAt + $minutes * 60;
        $this->store($id, 'device:' . $token, $verifiedAt, $expires, true);
        $cookie = Cookie::create(self::COOKIE, $token, $expires, '/', null, true, true, false, Cookie::SAMESITE_STRICT);
        $request->attributes->set(self::RESPONSE_COOKIE, $cookie);
    }

    public function bindSso(string $id, string $token, int $expires): void
    {
        $this->store($id, 'sso:' . $token, 0, $expires, false);
    }

    public function origin(string $id, string $token): ?string
    {
        $local = Hasher::hashSecretBinary('refresh:' . $token);
        $hash = $this->connection->fetchOne(
            'SELECT token_hash FROM mfa_proof WHERE user_id = ? AND token_hash IN (?, ?) FOR UPDATE',
            [Uuid::fromHexToBytes($id), $local, Hasher::hashSecretBinary('sso:' . $token)]
        );
        if ($hash === false) {
            return null;
        }

        return $hash === $local ? 'password' : 'sso';
    }

    public function bindRefresh(string $id, string $token, int $verifiedAt, int $expires): void
    {
        $this->store($id, 'refresh:' . $token, $verifiedAt, $expires, false);
    }

    public function refresh(string $id, string $token, ?int $minutes): ?int
    {
        $time = $this->lookup($id, 'refresh:' . $token, $minutes);
        if ($time === null && $minutes !== null) {
            throw ApiException::expiredMfaProof();
        }

        return $time;
    }

    public function revoke(string $id): void
    {
        $this->connection->delete('mfa_proof', ['user_id' => Uuid::fromHexToBytes($id)]);
    }

    private function lookup(string $id, #[\SensitiveParameter] string $key, ?int $minutes): ?int
    {
        $now = $this->clock->now()->getTimestamp();
        $proof = $this->connection->fetchAssociative(
            'SELECT p.verified_at, u.last_updated_password_at FROM mfa_proof p JOIN user u ON u.id = p.user_id
             WHERE p.user_id = ? AND p.token_hash = ? AND p.expires_at > ? FOR UPDATE',
            [Uuid::fromHexToBytes($id), Hasher::hashSecretBinary($key), $now]
        );
        if (!$proof) {
            return null;
        }
        $time = (int) $proof['verified_at'];
        if ($time === 0 || $time > $now || ($minutes && $time + $minutes * 60 <= $now)) {
            return null;
        }
        if ($proof['last_updated_password_at'] && (new \DateTimeImmutable($proof['last_updated_password_at']))->getTimestamp() > $time) {
            return null;
        }

        return $time;
    }

    private function store(string $id, #[\SensitiveParameter] string $key, int $verifiedAt, int $expires, bool $device): void
    {
        $this->connection->executeStatement('DELETE FROM mfa_proof WHERE expires_at <= ? LIMIT 100', [$this->clock->now()->getTimestamp()]);
        $this->connection->insert('mfa_proof', [
            'user_id' => Uuid::fromHexToBytes($id),
            'token_hash' => Hasher::hashSecretBinary($key),
            'verified_at' => $verifiedAt,
            'expires_at' => $expires,
            'device' => (int) $device,
        ]);
    }
}
