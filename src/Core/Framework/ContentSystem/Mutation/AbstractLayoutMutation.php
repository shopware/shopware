<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mutation;

use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\DefaultBindingRootSources;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Binding\Specification\BindingSpecification;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Diagnostics\ViolationCode;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\PropertyTypeConformanceValidator;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertyType;
use Shopware\Core\Framework\ContentSystem\Layout\Type\StoredDefaultProvider;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\AttachElement;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\InsertElement;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\ReplaceElement;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * The mutation-side helpers that {@see StoredTree} does not carry: the report stash, the typed view over
 * {@see StoredTree::locate()}, and the element-level primitives the ops share. The tree algebra itself —
 * find, remove, insert, replace — lives on {@see StoredTree} and is called there directly.
 *
 * @internal
 */
#[Package('framework')]
abstract class AbstractLayoutMutation implements LayoutMutation
{
    /**
     * @var list<string>
     */
    protected array $affected = [];

    /**
     * @var list<string>
     */
    protected array $created = [];

    /**
     * @var list<string>
     */
    protected array $freshlyScaffolded = [];

    /**
     * @var list<StoredElement>
     */
    protected array $orphaned = [];

    /**
     * @var list<string>
     */
    protected array $droppedWiring = [];

    /**
     * @var array<string, StoredValue>
     */
    protected array $droppedProperties = [];

    /**
     * @var list<IntroducedMapping>
     */
    protected array $introducedMappings = [];

    /**
     * @return list<string>
     */
    public function affected(): array
    {
        return $this->affected;
    }

    /**
     * @return list<string>
     */
    public function created(): array
    {
        return $this->created;
    }

    /**
     * @return list<string>
     */
    public function freshlyScaffolded(): array
    {
        return $this->freshlyScaffolded;
    }

    /**
     * @return list<StoredElement>
     */
    public function orphaned(): array
    {
        return $this->orphaned;
    }

    /**
     * @return list<string>
     */
    public function droppedWiring(): array
    {
        return $this->droppedWiring;
    }

    /**
     * @return array<string, StoredValue>
     */
    public function droppedProperties(): array
    {
        return $this->droppedProperties;
    }

    public function writePrivilege(): ?string
    {
        return null;
    }

    /**
     * @return list<string>
     */
    public function requestedRootAssociations(): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    public function removedRootAssociations(): array
    {
        return [];
    }

    /**
     * @return list<IntroducedMapping>
     */
    public function introducedMappings(): array
    {
        return $this->introducedMappings;
    }

    /**
     * The typed view of {@see StoredTree::locate()}: the same coordinates, as objects the ops can destructure
     * by name. The array the tree returns stays the single source; this adds no rule of its own.
     */
    protected function locate(StoredTree $tree, string $id): ?ElementLocation
    {
        $located = $tree->locate($id);

        if ($located === null) {
            return null;
        }

        $parentId = $located['parentId'];
        $slot = $located['slot'];

        // The tree reports both coordinates or neither: a root carries no parent and no slot.
        if ($parentId === null || $slot === null) {
            return new ElementLocation($located['element'], $located['index']);
        }

        return new ElementLocation($located['element'], $located['index'], new ParentSlot($parentId, $slot));
    }

    /**
     * The id of $node plus every descendant id. {@see StoredTree::ids()} is forest-scoped and emits a node's id
     * ahead of each slot's children depth-first, which is exactly this order, so a one-node forest reproduces
     * it. Kept as one helper rather than repeated at every call site: wrapping a node in a throwaway tree is an
     * idiom, not a rename.
     *
     * @return list<string>
     */
    protected function subtreeIds(StoredElement $node): array
    {
        return (new StoredTree([$node], null, []))->ids();
    }

    /**
     * Deep copy of $node with a freshly minted id on every node in it. The copiers carry every field the clone
     * keeps, so only the id and the rebuilt slots are named here.
     */
    protected function cloneWithNewIds(StoredElement $node): StoredElement
    {
        $slots = [];

        foreach ($node->slots as $name => $children) {
            $slots[$name] = array_values(array_map($this->cloneWithNewIds(...), $children));
        }

        return $node->withId(Uuid::randomHex())->withSlots($slots);
    }

    /**
     * @param array<string, list<StoredElement>> $slots
     */
    protected function scaffoldElement(AbstractContentSystemElementTypeRegistry $registry, string $type, array $slots = []): StoredElement
    {
        return new StoredElement(Uuid::randomHex(), $type, [], $this->storedDefaults($registry, $type), $slots);
    }

    /**
     * The type's property defaults to seed into a stored element, keyed by property key and wrapped for storage.
     * The single rule lives in {@see StoredDefaultProvider}, shared with the write-boundary seeder so a type's
     * defaults are defined once; the wrapping is applied here, at the one place a mutation puts a raw default into
     * a stored element.
     *
     * @return array<string, StoredValue>
     */
    protected function storedDefaults(AbstractContentSystemElementTypeRegistry $registry, string $type): array
    {
        $defaults = (new StoredDefaultProvider())->forType($registry, $type);

        return array_map(StoredValue::fromDecoded(...), $defaults);
    }

    protected function requireRegistered(AbstractContentSystemElementTypeRegistry $registry, string $type): void
    {
        if ($registry->has($type)) {
            return;
        }

        throw ContentSystemException::mutationUnknownType($type);
    }

    /**
     * Every key of a translatable property's language map must be a language id in lowercase UUID hex, else
     * `mutationPropertyLanguageKeyInvalid` names the first offending one. The rule is owned by
     * {@see PropertyType::nonLanguageKeys()}, which the DAL write path asks too in
     * {@see PropertyTypeConformanceValidator}, so the draft and persisted routes answer a malformed key the same way.
     * A map key PHP holds as an integer, such as "42", is reported as the string it arrived as, and a
     * non-translatable $type or a $value that is not a map holds none and is never rejected. Whether the id names
     * an existing language stays a diagnostics warning ({@see ViolationCode::DanglingLanguage}), never a rejection.
     */
    protected function rejectNonLanguageKeys(string $elementId, string $key, PropertyType $type, StoredValue $value): void
    {
        $nonLanguageKeys = $type->nonLanguageKeys($value);

        if ($nonLanguageKeys === []) {
            return;
        }

        throw ContentSystemException::mutationPropertyLanguageKeyInvalid($elementId, $key, $nonLanguageKeys[0]);
    }

    /**
     * Wraps a client-supplied property value. A value {@see StoredValue::fromDecoded()} refuses as a client defect,
     * such as a non-finite float a JSON `1e400` decodes to, is the client's payload defect and answers
     * `mutationPropertyValueRejected` (a 400) rather than the 500 the stored-column read keeps. Any other
     * failure passes through unchanged.
     */
    protected function decodePropertyValue(string $elementId, string $key, mixed $value): StoredValue
    {
        try {
            return StoredValue::fromDecoded($value);
        } catch (ContentSystemException $exception) {
            if (!ContentSystemException::isClientDefect($exception)) {
                throw $exception;
            }

            throw ContentSystemException::mutationPropertyValueRejected($elementId, $key, get_debug_type($value));
        }
    }

    /**
     * The type's default binding specification (`byType($type)` filtered by `isDefault()`), read as zero, one, or
     * more: zero returns null (nothing to fill-apply), one is returned, more than one throws — never a first-wins
     * pick. Shared by {@see InsertElement} and {@see ReplaceElement}, which auto-apply a type's default at scaffold, and
     * by {@see AttachElement}. {@see DefaultBindingRootSources} keeps a copy of this rule.
     */
    protected function resolveDefaultSpecification(AbstractContentSystemBindingSpecificationRegistry $bindingRegistry, string $type): ?BindingSpecification
    {
        $defaults = array_values(array_filter(
            $bindingRegistry->byType($type),
            static fn (BindingSpecification $specification): bool => $specification->isDefault(),
        ));

        if ($defaults === []) {
            return null;
        }

        if (\count($defaults) === 1) {
            return $defaults[0];
        }

        throw ContentSystemException::bindingSpecificationDefaultAmbiguous(
            $type,
            array_map(static fn (BindingSpecification $specification): string => $specification->qualifiedId(), $defaults),
        );
    }

    /**
     * Fill-applies the type's default binding specification onto $element. $reportedElementId is the element id a
     * rejection names; null when the client knows no id for it (a rejection never names the insert scaffold's server-minted id).
     */
    protected function applyDefaultBinding(
        AbstractContentSystemBindingSpecificationRegistry $bindingRegistry,
        BindingApplicator $bindingApplicator,
        StoredElement $element,
        ?string $reportedElementId,
        ?string $rootSource,
    ): StoredElement {
        $default = $this->resolveDefaultSpecification($bindingRegistry, $element->component);

        if ($default === null) {
            return $element;
        }

        return $bindingApplicator->applyFillOnly($element, $default, $default->qualifiedId(), $reportedElementId, $rootSource);
    }

    /**
     * {@see self::applyDefaultBinding()} on every element of the subtree.
     */
    protected function applyDefaultBindingToSubtree(
        AbstractContentSystemBindingSpecificationRegistry $bindingRegistry,
        BindingApplicator $bindingApplicator,
        StoredElement $element,
        ?string $rootSource,
    ): StoredElement {
        $bound = $this->applyDefaultBinding($bindingRegistry, $bindingApplicator, $element, $element->id, $rootSource);

        $slots = [];
        foreach ($bound->slots as $name => $children) {
            $slots[$name] = array_values(array_map(
                fn (StoredElement $child): StoredElement => $this->applyDefaultBindingToSubtree($bindingRegistry, $bindingApplicator, $child, $rootSource),
                $children,
            ));
        }

        return $bound->withSlots($slots);
    }

    /**
     * @return list<StoredElement> every direct child of $node across all its slots, in slot order
     */
    protected function childList(StoredElement $node): array
    {
        $children = [];

        foreach ($node->slots as $slotChildren) {
            foreach ($slotChildren as $child) {
                $children[] = $child;
            }
        }

        return $children;
    }
}
