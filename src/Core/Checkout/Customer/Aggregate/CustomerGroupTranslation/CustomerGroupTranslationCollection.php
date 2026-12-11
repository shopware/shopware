<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Customer\Aggregate\CustomerGroupTranslation;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<CustomerGroupTranslationEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('discovery')]
class CustomerGroupTranslationCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getCustomerGroupIds(): array
    {
        return $this->fmap(static fn (CustomerGroupTranslationEntity $customerGroupTranslation): string => $customerGroupTranslation->getCustomerGroupId());
    }

    public function filterByCustomerGroupId(string $id): self
    {
        return $this->filter(static fn (CustomerGroupTranslationEntity $customerGroupTranslation): bool => $customerGroupTranslation->getCustomerGroupId() === $id);
    }

    /**
     * @return array<string>
     */
    public function getLanguageIds(): array
    {
        return $this->fmap(static fn (CustomerGroupTranslationEntity $customerGroupTranslation): string => $customerGroupTranslation->getLanguageId());
    }

    public function filterByLanguageId(string $id): self
    {
        return $this->filter(static fn (CustomerGroupTranslationEntity $customerGroupTranslation): bool => $customerGroupTranslation->getLanguageId() === $id);
    }

    public function getApiAlias(): string
    {
        return 'customer_group_translation_collection';
    }

    protected function getExpectedClass(): string
    {
        return CustomerGroupTranslationEntity::class;
    }
}
