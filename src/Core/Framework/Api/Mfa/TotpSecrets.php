<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Mfa;

use Shopware\Core\Framework\Adapter\SecretStore\SecretStore;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeletedEvent;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
final class TotpSecrets
{
    private const ACTIVE = 'administration.totp';
    private const PENDING = 'administration.totp.pending';

    /**
     * @param \Closure(): SecretStore $store
     */
    public function __construct(private readonly \Closure $store)
    {
    }

    public function put(string $id, #[\SensitiveParameter] string $secret, bool $pending): void
    {
        ($this->store)()->put($pending ? self::PENDING : self::ACTIVE, $id, $secret);
    }

    public function get(string $id, bool $pending): string
    {
        return ($this->store)()->get($pending ? self::PENDING : self::ACTIVE, $id) ?? throw ApiException::mfaChallenge('mfa_unavailable');
    }

    public function delete(string $id, bool $pending): void
    {
        ($this->store)()->delete($pending ? self::PENDING : self::ACTIVE, $id);
    }

    public function onUserDeleted(EntityDeletedEvent $event): void
    {
        foreach ($event->getIds() as $id) {
            if (\is_string($id)) {
                $this->delete($id, true);
                $this->delete($id, false);
            }
        }
    }
}
