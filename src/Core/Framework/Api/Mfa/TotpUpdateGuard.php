<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Update\Event\UpdatePrePrepareEvent;

/**
 * @internal
 */
#[Package('framework')]
final class TotpUpdateGuard
{
    // Keep this boundary aligned with the first 6.7 release containing the TOTP importer.
    private const FIRST_SUPPORTED_VERSION = '6.7.18.0';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function onPrepare(UpdatePrePrepareEvent $event): void
    {
        $version = ltrim($event->getNewVersion(), 'v');
        if (str_starts_with($version, '6.7.') && version_compare($version, self::FIRST_SUPPORTED_VERSION, '<') && $this->hasProtectedUsers()) {
            throw ApiException::incompatibleMfaUpdate();
        }
    }

    public function hasProtectedUsers(): bool
    {
        return (bool) $this->connection->fetchOne('SELECT 1 FROM user_totp WHERE active = 1 OR reset_hash IS NOT NULL LIMIT 1');
    }
}
