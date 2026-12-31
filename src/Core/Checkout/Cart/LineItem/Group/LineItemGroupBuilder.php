<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Cart\LineItem\Group;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItemFlatCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItemQuantitySplitter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\Service\ResetInterface;

#[Package('checkout')]
class LineItemGroupBuilder implements ResetInterface
{
    /**
     * @var array<string, LineItemGroupBuilderResult>
     */
    private array $results = [];

    /**
     * @internal
     */
    public function __construct(
        private readonly LineItemGroupServiceRegistry $registry,
        private readonly LineItemGroupRuleMatcherInterface $ruleMatcher,
        private readonly LineItemQuantitySplitter $quantitySplitter,
        private readonly AbstractProductLineItemProvider $lineItemProvider
    ) {
    }

    public function reset(): void
    {
        $this->results = [];
    }

    /**
     * Searches for all packages that can be built from the provided list of groups.
     * Every line item will be taken from the cart and only the ones that are left will
     * be checked for upcoming groups.
     *
     * @param LineItemGroupDefinition[] $groupDefinitions
     */
    public function findGroupPackages(array $groupDefinitions, Cart $cart, SalesChannelContext $context): LineItemGroupBuilderResult
    {
        // the groups share the items of the cart, so a result is only valid for the same combination of groups
        $cacheKey = implode('-', array_map(
            static fn (LineItemGroupDefinition $groupDefinition): string => $groupDefinition->getId(),
            $groupDefinitions
        ));

        if (isset($this->results[$cacheKey])) {
            return $this->results[$cacheKey];
        }

        $result = new LineItemGroupBuilderResult();

        // filter out all promotion items
        $cartProducts = $this->lineItemProvider->getProducts($cart);

        // split quantities into separate line items
        // so we have a real list of products like we would have
        // them when holding it in our actual hands.
        $restOfCart = $this->splitQuantities($cartProducts, $context);

        $itemsToConsider = [];
        foreach ($groupDefinitions as $index => $groupDefinition) {
            // we have to sort our items first
            // otherwise it would be a "random" order when
            // adjusting the rest of our cart...
            $sortedItems = $this->registry->getSorter($groupDefinition->getSorterKey())->sort($restOfCart);

            // get all items that match the current group definition
            $itemsToConsider[$index] = $this->ruleMatcher->getMatchingItems($groupDefinition, $sortedItems, $context);
        }

        // the group with the fewest matching items picks first,
        // otherwise a group without rules could take the only item that another group needs
        uasort($itemsToConsider, static fn (LineItemFlatCollection $a, LineItemFlatCollection $b): int => $a->count() <=> $b->count());

        // remember where the items are, a big cart is too slow if we search them again for every package
        $positions = array_map($this->getPositions(...), $itemsToConsider);

        // build one complete set of groups after another,
        // otherwise the first group could take the items of all sets
        do {
            $canHaveAnotherSet = $this->addSet($groupDefinitions, $itemsToConsider, $positions, $result, $context);
        } while ($canHaveAnotherSet);

        return $this->results[$cacheKey] = $result;
    }

    /**
     * Adds one package for every group and takes its items from the rest of the cart.
     *
     * @param LineItemGroupDefinition[] $groupDefinitions
     * @param array<LineItemFlatCollection> $itemsToConsider
     * @param array<array<string, list<int>>> $positions
     *
     * @return bool if there can be another set
     */
    private function addSet(array $groupDefinitions, array $itemsToConsider, array &$positions, LineItemGroupBuilderResult $result, SalesChannelContext $context): bool
    {
        foreach ($itemsToConsider as $index => $items) {
            if ($items->count() === 0) {
                return false;
            }

            $groupDefinition = $groupDefinitions[$index];

            // now build a package with our packager
            $group = $this->registry->getPackager($groupDefinition->getPackagerKey())
                ->buildGroupPackage($groupDefinition->getValue(), $items, $context);

            // if we have no found items in our group, quit
            if (!$group->hasItems()) {
                return false;
            }

            // append the currently found group of items
            // to our group definition inside our result object
            $result->addGroup($groupDefinition, $group);

            // an item can only be part of one group
            foreach ($itemsToConsider as $otherIndex => $otherItems) {
                $this->removeItems($group->getItems(), $otherItems, $positions[$otherIndex]);
            }
        }

        return $itemsToConsider !== [];
    }

    /**
     * Returns the positions of every line item, the last one first.
     *
     * @return array<string, list<int>>
     */
    private function getPositions(LineItemFlatCollection $items): array
    {
        $positions = [];
        foreach (array_reverse($items->getElements(), true) as $position => $item) {
            $positions[$item->getId()][] = $position;
        }

        return $positions;
    }

    /**
     * Removes the items of a package from the list of a group.
     * The quantities are split, so a line item with quantity 2 is in the list twice.
     *
     * @param LineItemQuantity[] $itemsToRemove
     * @param array<string, list<int>> $positions
     */
    private function removeItems(array $itemsToRemove, LineItemFlatCollection $items, array &$positions): void
    {
        foreach ($itemsToRemove as $itemToRemove) {
            $id = $itemToRemove->getLineItemId();

            // items that don't match the group aren't in its list
            for ($i = 0; $i < $itemToRemove->getQuantity() && ($positions[$id] ?? []) !== []; ++$i) {
                $items->remove(array_pop($positions[$id]));
            }
        }
    }

    /**
     * @throws CartException
     */
    private function splitQuantities(LineItemCollection $cartItems, SalesChannelContext $context): LineItemFlatCollection
    {
        $items = [];

        foreach ($cartItems as $item) {
            $isStackable = $item->isStackable();

            $item->setStackable(true);

            $tmpItem = $this->quantitySplitter->split($item, 1, $context);

            for ($i = 1; $i <= $item->getQuantity(); ++$i) {
                $items[] = $tmpItem;
            }

            $item->setStackable($isStackable);
        }

        return new LineItemFlatCollection($items);
    }
}
