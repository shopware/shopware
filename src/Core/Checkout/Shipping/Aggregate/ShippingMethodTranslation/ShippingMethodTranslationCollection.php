<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Shipping\Aggregate\ShippingMethodTranslation;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<ShippingMethodTranslationEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('checkout')]
class ShippingMethodTranslationCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getShippingMethodIds(): array
    {
        return $this->fmap(static fn (ShippingMethodTranslationEntity $shippingMethodTranslation): string => $shippingMethodTranslation->getShippingMethodId());
    }

    public function filterByShippingMethodId(string $id): self
    {
        return $this->filter(static fn (ShippingMethodTranslationEntity $shippingMethodTranslation): bool => $shippingMethodTranslation->getShippingMethodId() === $id);
    }

    /**
     * @return array<string>
     */
    public function getLanguageIds(): array
    {
        return $this->fmap(static fn (ShippingMethodTranslationEntity $shippingMethodTranslation): string => $shippingMethodTranslation->getLanguageId());
    }

    public function filterByLanguageId(string $id): self
    {
        return $this->filter(static fn (ShippingMethodTranslationEntity $shippingMethodTranslation): bool => $shippingMethodTranslation->getLanguageId() === $id);
    }

    public function getApiAlias(): string
    {
        return 'shipping_method_translation_collection';
    }

    protected function getExpectedClass(): string
    {
        return ShippingMethodTranslationEntity::class;
    }
}
