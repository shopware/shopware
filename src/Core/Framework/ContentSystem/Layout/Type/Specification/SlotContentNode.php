<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Specification;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\Log\Package;

/**
 * One element of a slot's {@see SlotSpecification::defaultContent()}: the component to scaffold, the property values
 * that overlay its defaults and the elements its own slots receive, in the shape a preset's `layout` nodes take.
 */
#[Package('framework')]
final readonly class SlotContentNode
{
    /**
     * @param array<string, mixed> $properties declared property values in decoded form, keyed by property name
     * @param array<string, list<SlotContentNode>> $slots keyed by slot name
     */
    public function __construct(
        public string $component,
        public array $properties = [],
        public array $slots = [],
    ) {
        if (trim($component) === '') {
            throw ContentSystemException::invalidFieldValueType('Slot content component', 'non-empty string', 'blank string');
        }

        $this->rejectNumericPropertyKeys($properties);
        $this->rejectMalformedSlots($slots);
    }

    /**
     * PHP casts a numeric-string array key to an integer, so rejecting integer keys rejects both `12` and `'12'`.
     *
     * @param array<array-key, mixed> $properties
     */
    private function rejectNumericPropertyKeys(array $properties): void
    {
        foreach (array_keys($properties) as $key) {
            if (\is_int($key)) {
                throw ContentSystemException::invalidMapKey('Slot content property map', 'int');
            }
        }
    }

    /**
     * The YAML and app declarations reach this constructor only after `SlotDefaultContent` checked their shape, so
     * this guard serves a type loader that builds the nodes itself.
     *
     * @param array<array-key, mixed> $slots
     */
    private function rejectMalformedSlots(array $slots): void
    {
        foreach ($slots as $name => $children) {
            if (\is_int($name)) {
                throw ContentSystemException::invalidMapKey('Slot content slot map', 'int');
            }

            if (!\is_array($children) || !array_is_list($children)) {
                throw ContentSystemException::invalidMapValue('Slot content slot map', $name, 'list', get_debug_type($children));
            }

            foreach ($children as $child) {
                if (!$child instanceof self) {
                    throw ContentSystemException::invalidMapValue('Slot content child list', $name, self::class, get_debug_type($child));
                }
            }
        }
    }
}
