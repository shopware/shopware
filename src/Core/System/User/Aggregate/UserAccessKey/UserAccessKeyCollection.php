<?php declare(strict_types=1);

namespace Shopware\Core\System\User\Aggregate\UserAccessKey;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<UserAccessKeyEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('fundamentals@framework')]
class UserAccessKeyCollection extends EntityCollection
{
    /**
     * @return array<string, string>
     */
    public function getUserIds(): array
    {
        return $this->fmap(static fn (UserAccessKeyEntity $user): string => $user->getUserId());
    }

    public function filterByUserId(string $id): self
    {
        return $this->filter(static fn (UserAccessKeyEntity $user): bool => $user->getUserId() === $id);
    }

    public function getApiAlias(): string
    {
        return 'user_access_key_collection';
    }

    protected function getExpectedClass(): string
    {
        return UserAccessKeyEntity::class;
    }
}
