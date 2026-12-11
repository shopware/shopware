<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mutation;

use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\StoredDefaultProvider;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\AttachElements;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Seeds a slot's declared `defaultContent` into each explicitly reported fresh scaffold whose slot holds no
 * element, so a freshly inserted, replaced or preset-inserted product listing brings its product card. The seeded
 * elements are fresh scaffolds themselves: they receive their own default content and, through the runner, their
 * default mappings and mirrored consumers. Only an operation's fresh scaffolds are seeded, so a slot an author
 * emptied is refilled only when a replace carries it over by name onto the replacement, which counts as fresh.
 *
 * A repeated slot of an element that sits inside another repeated slot is not seeded from its type's own default
 * content, because the write gate rejects a filled one there (`nested_repeated_slot`); default content that
 * declares that slot filled explicitly is scaffolded as declared and the write gate rejects it.
 *
 * @phpstan-import-type SlotContentNode from SlotSpecification
 *
 * @internal
 */
#[Package('framework')]
final readonly class SlotDefaultContentSeeder
{
    public function __construct(
        private AbstractContentSystemElementTypeRegistry $types,
        private AbstractContentSystemBindingSpecificationRegistry $bindingRegistry,
        private BindingApplicator $bindingApplicator,
        private RepeatedSlotResolver $repeatedSlots,
    ) {
    }

    /**
     * @param list<string> $elementIds the fresh scaffolds the operation reported
     *
     * @return array{tree: StoredTree, seededIds: list<string>} the seeded tree and the ids of every seeded element
     */
    public function seed(StoredTree $tree, array $elementIds): array
    {
        $seededIds = [];
        $pending = $elementIds;

        while ($pending !== []) {
            $element = $tree->find(array_shift($pending));

            if ($element === null || !$this->types->has($element->component)) {
                continue;
            }

            foreach ($this->types->get($element->component)->slots() as $slot) {
                if (!$this->receivesDefaultContent($tree, $element, $slot)) {
                    continue;
                }

                $attach = new AttachElements(
                    $this->types,
                    array_map($this->scaffold(...), $slot->defaultContent()),
                    $this->bindingRegistry,
                    $this->bindingApplicator,
                    parentElementId: $element->id,
                    slot: $slot->name(),
                    isNewScaffold: true,
                );
                $tree = $attach->apply($tree);

                array_push($seededIds, ...$attach->freshlyScaffolded());
                array_push($pending, ...$attach->freshlyScaffolded());
            }
        }

        return ['tree' => $tree, 'seededIds' => $seededIds];
    }

    private function receivesDefaultContent(StoredTree $tree, StoredElement $element, SlotSpecification $slot): bool
    {
        if ($slot->defaultContent() === [] || ($element->slots[$slot->name()] ?? []) !== []) {
            return false;
        }

        return $slot->repeat() === null || $this->repeatedSlots->enclosingItemSource($tree->roots, $element->id) === null;
    }

    /**
     * The element an insert of the node's component would scaffold, its stored defaults overlaid by the declared
     * properties. The attachment fill-applies the default binding and mints the final ids.
     *
     * @param SlotContentNode $node
     */
    private function scaffold(array $node): StoredElement
    {
        $component = $node['component'];
        $properties = $this->types->get($component)->properties();
        $values = (new StoredDefaultProvider())->forType($this->types, $component);

        foreach ($node['properties'] ?? [] as $key => $value) {
            $values[$key] = $properties[$key]->type()->inStoredShape($value);
        }

        $slots = [];
        foreach ($node['slots'] ?? [] as $slot => $children) {
            /** @var list<SlotContentNode> $children */
            $slots[$slot] = array_map($this->scaffold(...), $children);
        }

        return new StoredElement(
            Uuid::randomHex(),
            $component,
            properties: array_map(StoredValue::fromDecoded(...), $values),
            slots: $slots,
        );
    }
}
