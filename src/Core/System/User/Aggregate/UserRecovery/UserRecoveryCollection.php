<?php declare(strict_types=1);

namespace Shopware\Core\System\User\Aggregate\UserRecovery;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;

/**
 * @deprecated tag:v6.8.0 - Will be removed with UserRecoveryEntity. Use the Administration password recovery actions
 *
 * @extends EntityCollection<UserRecoveryEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('fundamentals@framework')]
class UserRecoveryCollection extends EntityCollection
{
    /**
     * @param iterable<UserRecoveryEntity> $elements
     */
    public function __construct(iterable $elements = [])
    {
        Feature::throwIfActive('v6.8.0.0', Feature::deprecatedClassMessage(self::class, 'v6.8.0.0'));

        parent::__construct($elements);
    }

    public function getApiAlias(): string
    {
        return 'user_recovery_collection';
    }

    protected function getExpectedClass(): string
    {
        return UserRecoveryEntity::class;
    }
}
