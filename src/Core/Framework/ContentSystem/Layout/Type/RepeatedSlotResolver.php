<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type;

use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\Log\Package;

/**
 * Reads the `repeat` declarations of the registered element types over a stored forest: which slot of an element
 * repeats, which item source applies to an element inside a repeated slot, and which repeated slot nests inside
 * another.
 *
 * @internal
 */
#[Package('framework')]
final readonly class RepeatedSlotResolver
{
    public function __construct(
        private AbstractContentSystemElementTypeRegistry $registry,
    ) {
    }

    /**
     * Null for a slot the template renders once, a slot the type does not declare and an unregistered component.
     */
    public function repeatOf(string $component, string $slotName): ?SlotRepeatSpecification
    {
        if (!$this->registry->has($component)) {
            return null;
        }

        foreach ($this->registry->get($component)->slots() as $slot) {
            if ($slot->name() === $slotName) {
                return $slot->repeat();
            }
        }

        return null;
    }

    /**
     * The item source of the closest enclosing repeated slot wins, so the subtree of a nested repeated slot takes
     * the inner slot's items.
     *
     * @param list<StoredElement> $forest
     * @param string|null $enclosingItemSource the item source that applies to the forest's roots themselves
     *
     * @return array<string, string> element id => item source; an element outside every repeated slot has no entry
     */
    public function itemSources(array $forest, ?string $enclosingItemSource = null): array
    {
        $itemSources = [];

        foreach ($forest as $element) {
            $this->collect($element, $enclosingItemSource, $itemSources);
        }

        return $itemSources;
    }

    // SYNC-WITH: sw-experience-studio/util/element-mapping.util.ts findEnclosingItemSource() applies the same rule.
    /**
     * The item source that applies to one element, found by a descent that stops at the element.
     *
     * @param list<StoredElement> $forest
     *
     * @return string|null null when the element sits in no repeated slot or is not in the forest
     */
    public function enclosingItemSource(array $forest, string $elementId): ?string
    {
        foreach ($forest as $element) {
            $found = $this->search($element, $elementId, null);

            if ($found !== false) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Whether the slot repeats and its owner sits inside another repeated slot. `RenderedElement::forItem()` hands
     * the outer item index to the whole subtree, so such a slot cannot render its own items once filled.
     *
     * @param list<StoredElement> $forest
     */
    public function isNestedRepeatedSlot(array $forest, StoredElement $owner, string $slotName): bool
    {
        return $this->repeatOf($owner->component, $slotName) !== null
            && $this->enclosingItemSource($forest, $owner->id) !== null;
    }

    /**
     * Every filled slot {@see isNestedRepeatedSlot()} describes, at any depth, an outer slot before the slots
     * inside its content.
     *
     * @param list<StoredElement> $forest
     *
     * @return list<array{elementId: string, slot: string}> the owner of each slot and the slot name
     */
    public function filledNestedRepeatedSlots(array $forest): array
    {
        $slots = [];

        foreach ($forest as $element) {
            $this->collectFilledNestedRepeatedSlots($element, insideRepeatedSlot: false, slots: $slots);
        }

        return $slots;
    }

    /**
     * @param list<array{elementId: string, slot: string}> $slots
     */
    private function collectFilledNestedRepeatedSlots(StoredElement $element, bool $insideRepeatedSlot, array &$slots): void
    {
        foreach ($element->slots as $slotName => $children) {
            $repeated = $this->repeatOf($element->component, (string) $slotName) !== null;

            if ($repeated && $insideRepeatedSlot && $children !== []) {
                $slots[] = ['elementId' => $element->id, 'slot' => (string) $slotName];
            }

            foreach ($children as $child) {
                $this->collectFilledNestedRepeatedSlots($child, $insideRepeatedSlot || $repeated, $slots);
            }
        }
    }

    /**
     * @return string|false|null the element's item source, or false when the element is not in this subtree
     */
    private function search(StoredElement $element, string $elementId, ?string $itemSource): string|false|null
    {
        if ($element->id === $elementId) {
            return $itemSource;
        }

        foreach ($element->slots as $slotName => $children) {
            $childItemSource = $this->repeatOf($element->component, (string) $slotName)?->as() ?? $itemSource;

            foreach ($children as $child) {
                $found = $this->search($child, $elementId, $childItemSource);

                if ($found !== false) {
                    return $found;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $itemSources
     */
    private function collect(StoredElement $element, ?string $itemSource, array &$itemSources): void
    {
        if ($itemSource !== null) {
            $itemSources[$element->id] = $itemSource;
        }

        foreach ($element->slots as $slotName => $children) {
            $childItemSource = $this->repeatOf($element->component, (string) $slotName)?->as() ?? $itemSource;

            foreach ($children as $child) {
                $this->collect($child, $childItemSource, $itemSources);
            }
        }
    }
}
