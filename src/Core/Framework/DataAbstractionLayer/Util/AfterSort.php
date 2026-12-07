<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Util;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;

#[Package('framework')]
class AfterSort
{
    /**
     * @template TElement of Struct
     *
     * @param array<array-key, TElement> $elements
     *
     * @return array<array-key, TElement>
     */
    public static function sort(array $elements, string $propertyName = 'afterId'): array
    {
        if (!$elements) {
            return $elements;
        }

        $roots = [];
        $linked = [];
        foreach ($elements as $element) {
            if (!method_exists($element, 'getId') || !\is_string($element->getId())) {
                return self::sortByScanning($elements, $propertyName);
            }

            // @phpstan-ignore property.dynamicName (The predecessor property is selected by the caller.)
            $after = $element->$propertyName;
            if ($after === null) {
                $roots[] = $element;
            } elseif (\is_string($after)) {
                $linked[] = $element;
            } else {
                return self::sortByScanning($elements, $propertyName);
            }
        }

        return self::sortByIndex(array_merge($roots, $linked), $propertyName);
    }

    /**
     * Index successors by predecessor ID, preserving their input order when several elements share a predecessor.
     * Follow these lists with forward-only cursors and fall back to the first remaining element when a chain breaks.
     * Each input position is consumed once, keeping traversal linear while preserving the scanning algorithm's ordering.
     * The caller places elements without a predecessor first and validates string IDs and nullable string predecessors.
     *
     * @template TElement of Struct
     *
     * @param list<TElement> $ordered
     *
     * @return array<array-key, TElement>
     */
    private static function sortByIndex(array $ordered, string $propertyName): array
    {
        $remaining = [];
        $successors = [];
        foreach ($ordered as $index => $element) {
            $remaining[$index] = true;
            // @phpstan-ignore property.dynamicName (The predecessor property is selected by the caller.)
            $after = $element->$propertyName;
            if ($after !== null) {
                $successors[$after][] = $index;
            }
        }

        $positions = [];
        $fallback = 0;
        $lastId = null;
        $sorted = [];
        while ($remaining !== []) {
            $index = null;
            if ($lastId !== null && isset($successors[$lastId])) {
                $position = $positions[$lastId] ?? 0;
                while (isset($successors[$lastId][$position])) {
                    $candidate = $successors[$lastId][$position++];
                    if (isset($remaining[$candidate])) {
                        $index = $candidate;
                        break;
                    }
                }
                $positions[$lastId] = $position;
            }

            if ($index === null) {
                while (!isset($remaining[$fallback])) {
                    ++$fallback;
                }
                $index = $fallback;
            }

            unset($remaining[$index]);
            $element = $ordered[$index];
            // @phpstan-ignore method.notFound (The caller validates that every element has a string ID.)
            $lastId = $element->getId();
            $sorted[$lastId] = $element;
        }

        return $sorted;
    }

    /**
     * @template TElement of Struct
     *
     * @param non-empty-array<array-key, TElement> $elements
     *
     * @return array<array-key, TElement>
     */
    private static function sortByScanning(array $elements, string $propertyName): array
    {
        // @codeCoverageIgnoreStart - This is covered randomly

        // pre-sort elements to pull elements without an after id parent to the front
        uasort($elements, static function (Struct $a, Struct $b) use ($propertyName) {
            // @phpstan-ignore property.dynamicName (We can use any property to sort the elements)
            $aValue = $a->$propertyName;
            // @phpstan-ignore property.dynamicName (We can use any property to sort the elements)
            $bValue = $b->$propertyName;
            if ($aValue === $bValue && $aValue === null) {
                return 0;
            }

            if ($aValue === null) {
                return -1;
            }

            if ($bValue === null) {
                return 1;
            }

            return 0;
        });
        // @codeCoverageIgnoreEnd

        // add first element to sorted list as this will be the absolute first item
        $first = array_shift($elements);
        if (!method_exists($first, 'getId')) {
            return $elements;
        }

        $sorted = [$first->getId() => $first];

        $lastId = $first->getId();

        while ($elements !== []) {
            foreach ($elements as $index => $element) {
                // @phpstan-ignore property.dynamicName
                if ($lastId !== $element->$propertyName) {
                    continue;
                }
                if (!method_exists($element, 'getId')) {
                    continue;
                }

                // find the next element in the chain and set it as the new parent
                $sorted[$element->getId()] = $element;
                $lastId = $element->getId();
                unset($elements[$index]);

                // skip the last part of the while loop which handles an invalid chain
                continue 2;
            }

            // chain is broken, continue with next element as parent
            $nextItem = array_shift($elements);
            if ($nextItem && method_exists($nextItem, 'getId')) {
                $sorted[$nextItem->getId()] = $nextItem;
                $lastId = $nextItem->getId();
            }

            if ($elements === []) {
                break;
            }
        }

        return $sorted;
    }
}
