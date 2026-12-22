<?php declare(strict_types=1);

namespace Shopware\Core\System\SalesChannel\Maintenance;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelException;

/**
 * Owns the rules of the sales channel maintenance password: setting it, verifying it, and the access grants
 * stored in the session (Storefront) or on the context token (Store API).
 * A grant is an HMAC of the sales channel and its password generation, so neither the password nor its hash
 * leaves the database. Rotating the generation, on every maintenance or password change, revokes all grants.
 *
 * @internal
 */
#[Package('discovery')]
class MaintenancePasswordService
{
    final public const MIN_PASSWORD_LENGTH = 12;

    /**
     * bcrypt ignores everything after the first 72 bytes
     */
    final public const MAX_PASSWORD_BYTES = 72;

    final public const CONTEXT_PAYLOAD_KEY = 'maintenanceAccess';

    private const SESSION_KEY_PREFIX = 'maintenance_access_';

    /**
     * @param EntityRepository<SalesChannelCollection> $salesChannelRepository
     */
    public function __construct(
        private readonly EntityRepository $salesChannelRepository,
        #[\SensitiveParameter]
        private readonly string $secret,
    ) {
    }

    public function isPasswordSet(string $salesChannelId, Context $context): bool
    {
        $this->ensureSalesChannelExists($salesChannelId, $context);

        $criteria = new Criteria([$salesChannelId]);
        $criteria->addFilter(new NotFilter(NotFilter::CONNECTION_AND, [
            new EqualsFilter('maintenancePassword', null),
        ]));

        return $this->salesChannelRepository->searchIds($criteria, $context)->getTotal() > 0;
    }

    /**
     * An empty password removes the password protection.
     */
    public function setPassword(string $salesChannelId, #[\SensitiveParameter] string $password, Context $context): void
    {
        if ($password !== '' && !self::isValidPasswordLength($password)) {
            throw SalesChannelException::maintenancePasswordInvalidLength();
        }

        $this->ensureSalesChannelExists($salesChannelId, $context);

        // the password field is write protected, so generic API writes cannot bypass the rules above.
        // The PasswordField hashes the plain text password.
        $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($salesChannelId, $password): void {
            $this->salesChannelRepository->update(
                [['id' => $salesChannelId, 'maintenancePassword' => $password === '' ? null : $password]],
                $context
            );
        });
    }

    public static function isValidPasswordLength(#[\SensitiveParameter] string $password): bool
    {
        return mb_strlen($password) >= self::MIN_PASSWORD_LENGTH && \strlen($password) <= self::MAX_PASSWORD_BYTES;
    }

    public function verifyPassword(#[\SensitiveParameter] string $password, string $passwordHash): bool
    {
        return $passwordHash !== ''
            && \strlen($password) <= self::MAX_PASSWORD_BYTES
            && password_verify($password, $passwordHash);
    }

    public static function getSessionKey(string $salesChannelId): string
    {
        return self::SESSION_KEY_PREFIX . $salesChannelId;
    }

    public function createGrant(string $salesChannelId, string $passwordGeneration): string
    {
        return hash_hmac('sha256', $salesChannelId . ':' . $passwordGeneration, $this->secret);
    }

    public function isGrantValid(mixed $grant, string $salesChannelId, string $passwordGeneration): bool
    {
        return $passwordGeneration !== ''
            && \is_string($grant)
            && hash_equals($this->createGrant($salesChannelId, $passwordGeneration), $grant);
    }

    private function ensureSalesChannelExists(string $salesChannelId, Context $context): void
    {
        if (!Uuid::isValid($salesChannelId)
            || $this->salesChannelRepository->searchIds(new Criteria([$salesChannelId]), $context)->getTotal() === 0
        ) {
            throw SalesChannelException::salesChannelNotFound($salesChannelId);
        }
    }
}
