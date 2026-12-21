<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Rendering;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\LayoutReference;
use Shopware\Core\Framework\Log\Package;

/**
 * Empties every filled repeated slot inside another repeated slot in the forest a render serves, so the slot
 * renders its built-in content and the rest of the page still renders. The stored layout keeps the content, and
 * the write gate keeps rejecting it as `nested_repeated_slot`. Such a tree passes no write, but registry drift
 * produces it: a type update that adds `repeat` to a slot whose content already holds a filled repeated slot.
 *
 * @internal
 */
#[Package('framework')]
final readonly class NestedRepeatedSlotEmptier
{
    public function __construct(
        private RepeatedSlotResolver $repeatedSlots,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<StoredElement> $forest
     *
     * @return list<StoredElement>
     */
    public function emptyNestedRepeatedSlots(array $forest, LayoutReference $layout): array
    {
        $tree = new StoredTree($forest);

        foreach ($this->repeatedSlots->filledNestedRepeatedSlots($forest) as $slot) {
            $owner = $tree->find($slot['elementId']);

            // WHY: Emptying an outer slot already removed the slots nested in its content.
            if ($owner === null) {
                continue;
            }

            $tree = $tree->replace($owner->id, $owner->withSlots([...$owner->slots, $slot['slot'] => []]));

            $this->logger->warning('Content system: emptied repeated slot "{slot}" of element "{elementId}" in layout "{layoutId}" for this render, because it is filled inside another repeated slot.', [
                'slot' => $slot['slot'],
                'elementId' => $owner->id,
                'layoutId' => $layout->id,
            ]);
        }

        return $tree->roots;
    }
}
