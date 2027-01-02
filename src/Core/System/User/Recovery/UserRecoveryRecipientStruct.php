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
final class UserRecoveryRecipientStruct extends Struct
{
    public function __construct(
        protected string $email,
        protected string $firstName,
        protected string $lastName,
    ) {
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getFirstName(): string
    {
        return $this->firstName;
    }

    public function getLastName(): string
    {
        return $this->lastName;
    }

    public function getApiAlias(): string
    {
        return 'user_recovery_recipient';
    }
}
