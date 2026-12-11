<?php declare(strict_types=1);

namespace Shopware\Core\System\DeliveryTime\Aggregate\DeliveryTimeTranslation;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<DeliveryTimeTranslationEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('discovery')]
class DeliveryTimeTranslationCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getDeliveryTimeIds(): array
    {
        return $this->fmap(static fn (DeliveryTimeTranslationEntity $deliveryTimeTranslation): string => $deliveryTimeTranslation->getDeliveryTimeId());
    }

    public function filterByDeliveryTimeId(string $id): self
    {
        return $this->filter(static fn (DeliveryTimeTranslationEntity $deliveryTimeTranslation): bool => $deliveryTimeTranslation->getDeliveryTimeId() === $id);
    }

    /**
     * @return array<string>
     */
    public function getLanguageIds(): array
    {
        return $this->fmap(static fn (DeliveryTimeTranslationEntity $deliveryTimeTranslation): string => $deliveryTimeTranslation->getLanguageId());
    }

    public function filterByLanguageId(string $id): self
    {
        return $this->filter(static fn (DeliveryTimeTranslationEntity $deliveryTimeTranslation): bool => $deliveryTimeTranslation->getLanguageId() === $id);
    }

    public function getApiAlias(): string
    {
        return 'delivery_time_translation_collection';
    }

    protected function getExpectedClass(): string
    {
        return DeliveryTimeTranslationEntity::class;
    }
}
