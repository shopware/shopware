<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Cart\LineItem;

use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Collection;
use function array_combine;
use function array_key_exists;
use function array_map;
use function in_array;
use function is_float;

/**
 * @extends Collection<LineItem, string>
 */
#[Package('checkout')]
class LineItemCollection extends Collection
{
    public function __construct(iterable $elements = [])
    {
        parent::__construct();

        foreach ($elements as $lineItem) {
            $this->add($lineItem);
        }
    }

    /**
     * @throws CartException
     */
    public function add($lineItem): void
    {
        $this->validateType($lineItem);

        $exists = $this->get($lineItem->getId());

        if ($exists && $exists->getType() !== $lineItem->getType()) {
            throw CartException::mixedLineItemType($lineItem->getId(), $lineItem->getType());
        }

        if ($exists) {
            $newQuantity = $lineItem->getQuantity() + $exists->getQuantity();
            if (is_float($newQuantity)) {
                // PHP int overflow automatically becomes float, obviously not a valid input
                return;
            }

            $exists->setQuantity($newQuantity);
            $exists->markModified();

            return;
        }

        $this->elements[$this->getKey($lineItem)] = $lineItem;
    }

    public function set($key, $lineItem): void
    {
        $this->validateType($lineItem);

        $this->elements[$this->getKey($lineItem)] = $lineItem;
    }

    public function removeElement(LineItem $lineItem): void
    {
        $this->remove($this->getKey($lineItem));
    }

    public function exists(LineItem $lineItem): bool
    {
        return $this->has($this->getKey($lineItem));
    }

    public function get($identifier): ?LineItem
    {
        if ($this->has($identifier)) {
            return $this->elements[$identifier];
        }

        return null;
    }

    /**
     * @return LineItem[]
     */
    public function filterFlatByType(string $type): array
    {
        $lineItems = $this->getFlat();

        $filtered = [];
        foreach ($lineItems as $lineItem) {
            if ($lineItem->getType() === $type) {
                $filtered[] = $lineItem;
            }
        }

        return $filtered;
    }

    public function filterType(string $type): LineItemCollection
    {
        return $this->filter(
            static fn (LineItem $lineItem): bool => $lineItem->getType() === $type
        );
    }

    /**
     * @deprecated tag:v6.8.0 - Use hasLineItemWithProductType() method instead.
     */
    public function hasLineItemWithState(string $state): bool
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, 'hasLineItemWithState', 'v6.8.0.0', 'hasLineItemWithProductType')
        );

        foreach ($this->buildFlat($this) as $lineItem) {
            if (in_array($state, $lineItem->getStates(), true)) {
                return true;
            }
        }

        return false;
    }

    public function hasLineItemWithProductType(string $productType): bool
    {
        foreach ($this->buildFlat($this) as $lineItem) {
            if ($lineItem->isProductType($productType)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<array<string, mixed>>
     */
    public function getPayload(): array
    {
        return $this->map(static fn (LineItem $lineItem): array => $lineItem->getPayload());
    }

    public function getPrices(): PriceCollection
    {
        return new PriceCollection(
            $this->fmap(static fn (LineItem $lineItem): ?CalculatedPrice => $lineItem->getPrice())
        );
    }

    /**
     * @return LineItem[]
     */
    public function getFlat(): array
    {
        return $this->buildFlat($this);
    }

    public function sortByPriority(): void
    {
        $lineItemsByPricePriority = [];
        foreach ($this->elements as $lineItem) {
            $priceDefinitionPriority = QuantityPriceDefinition::SORTING_PRIORITY;
            if ($lineItem->getPriceDefinition()) {
                $priceDefinitionPriority = $lineItem->getPriceDefinition()->getPriority();
            }

            if (!array_key_exists($priceDefinitionPriority, $lineItemsByPricePriority)) {
                $lineItemsByPricePriority[$priceDefinitionPriority] = [];
            }
            $lineItemsByPricePriority[$priceDefinitionPriority][] = $lineItem;
        }

        // Sort all line items by their price definition priority
        krsort($lineItemsByPricePriority);

        if ($lineItemsByPricePriority !== []) {
            $merged = array_merge(...$lineItemsByPricePriority);
            $this->elements = array_combine(
                array_map($this->getKey(...), $merged),
                $merged,
            );
        }
    }

    public function filterGoods(): self
    {
        return $this->filter(
            static fn (LineItem $lineItem): bool => $lineItem->isGood()
        );
    }

    /**
     * @return LineItem[]
     */
    public function filterGoodsFlat(): array
    {
        $lineItems = $this->getFlat();

        $filtered = [];
        foreach ($lineItems as $lineItem) {
            if ($lineItem->isGood()) {
                $filtered[] = $lineItem;
            }
        }

        return $filtered;
    }

    /**
     * @return array<string>
     */
    public function getTypes(): array
    {
        return $this->fmap(
            static fn (LineItem $lineItem): string => $lineItem->getType()
        );
    }

    /**
     * @return array<string>
     */
    public function getReferenceIds(): array
    {
        return $this->fmap(
            static fn (LineItem $lineItem): ?string => $lineItem->getReferencedId()
        );
    }

    public function getApiAlias(): string
    {
        return 'cart_line_item_collection';
    }

    public function getTotalQuantity(): int
    {
        return $this->reduce(static fn (int $result, LineItem $item): int => $result + $item->getQuantity(), 0);
    }

    protected function getKey(LineItem $element): string
    {
        return $element->getId();
    }

    protected function getExpectedClass(): ?string
    {
        return LineItem::class;
    }

    /**
     * @return list<LineItem>
     */
    private function buildFlat(LineItemCollection $lineItems): array
    {
        $flat = [];
        foreach ($lineItems as $lineItem) {
            $flat[] = $lineItem;

            foreach ($this->buildFlat($lineItem->getChildren()) as $nest) {
                $flat[] = $nest;
            }
        }

        return $flat;
    }
}
