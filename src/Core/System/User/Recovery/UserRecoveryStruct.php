<?php declare(strict_types=1);

namespace Shopware\Core\System\User\Recovery;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;

/**
 * Must never carry the recovery token or its verifier: {@see Struct::jsonSerialize()} emits every property.
 *
 * @codeCoverageIgnore
 */
#[Package('fundamentals@framework')]
final class UserRecoveryStruct extends Struct
{
    public function __construct(
        protected string $recoveryId,
        protected string $userId,
        protected string $username,
        protected ?\DateTimeImmutable $createdAt,
        protected UserRecoveryRecipientStruct $user,
    ) {
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getRecoveryId(): string
    {
        return $this->recoveryId;
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getUser(): UserRecoveryRecipientStruct
    {
        return $this->user;
    }

    public function getApiAlias(): string
    {
        return 'user_recovery';
    }
}
