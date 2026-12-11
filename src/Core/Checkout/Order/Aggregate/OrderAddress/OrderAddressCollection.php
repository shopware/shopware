<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Order\Aggregate\OrderAddress;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Country\Aggregate\CountryState\CountryStateCollection;
use Shopware\Core\System\Country\Aggregate\CountryState\CountryStateEntity;
use Shopware\Core\System\Country\CountryCollection;
use Shopware\Core\System\Country\CountryEntity;

/**
 * @extends EntityCollection<OrderAddressEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('checkout')]
class OrderAddressCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getCountryIds(): array
    {
        return $this->fmap(static fn (OrderAddressEntity $orderAddress): string => $orderAddress->getCountryId());
    }

    public function filterByCountryId(string $id): self
    {
        return $this->filter(static fn (OrderAddressEntity $orderAddress): bool => $orderAddress->getCountryId() === $id);
    }

    /**
     * @return array<string>
     */
    public function getCountryStateIds(): array
    {
        return $this->fmap(static fn (OrderAddressEntity $orderAddress): ?string => $orderAddress->getCountryStateId());
    }

    public function filterByCountryStateId(string $id): self
    {
        return $this->filter(static fn (OrderAddressEntity $orderAddress): bool => $orderAddress->getCountryStateId() === $id);
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed
     *
     * @return array<string>
     */
    public function getVatIds(): array
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0')
        );

        return $this->fmap(static fn (OrderAddressEntity $orderAddress): ?string => $orderAddress->getVatId());
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed
     */
    public function filterByVatId(string $id): self
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0')
        );

        return $this->filter(static fn (OrderAddressEntity $orderAddress): bool => $orderAddress->getVatId() === $id);
    }

    public function getCountries(): CountryCollection
    {
        return new CountryCollection(
            $this->fmap(static fn (OrderAddressEntity $orderAddress): ?CountryEntity => $orderAddress->getCountry())
        );
    }

    public function getCountryStates(): CountryStateCollection
    {
        return new CountryStateCollection(
            $this->fmap(static fn (OrderAddressEntity $orderAddress): ?CountryStateEntity => $orderAddress->getCountryState())
        );
    }

    public function getApiAlias(): string
    {
        return 'order_address_collection';
    }

    protected function getExpectedClass(): string
    {
        return OrderAddressEntity::class;
    }
}
