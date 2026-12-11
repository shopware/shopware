<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Validation;

use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\Log\Package;

/**
 * Checks what a slot's `defaultContent` names against a set of element types, which {@see SlotDefaultContent} cannot
 * do on one declaration: each component is registered, declares the properties and slots the content gives it,
 * admits each value and lists it among its `enum` options, a nested slot keeps its `maxElements` and `allowList`, no
 * repeated slot is filled inside another repeated slot, which the layout write rejects, and no type reaches itself
 * through default content, which would scaffold without end.
 *
 * The registry runs it on every load, the app lifecycle on the types an app proposes.
 *
 * @internal only for use by the content-system element types
 *
 * @phpstan-import-type SlotContentNode from SlotSpecification
 */
#[Package('framework')]
final readonly class SlotDefaultContentReferenceValidator
{
    /**
     * @param array<string, ContentSystemElementTypeSpecification> $types every type the default content may name, keyed by name
     * @param list<string>|null $declaringTypeNames the types whose default content is checked, every type when null
     *
     * @return list<SlotDefaultContentViolation>
     */
    public function validate(array $types, ?array $declaringTypeNames = null): array
    {
        $violations = [];

        foreach ($types as $name => $type) {
            if ($declaringTypeNames !== null && !\in_array($name, $declaringTypeNames, true)) {
                continue;
            }

            foreach ($type->slots() as $slot) {
                $violation = $this->unresolvable($types, $type, $slot) ?? $this->cycle($types, $type, $slot);

                if ($violation !== null) {
                    $violations[] = $violation;
                }
            }
        }

        return $violations;
    }

    /**
     * @param array<string, ContentSystemElementTypeSpecification> $types
     */
    private function unresolvable(array $types, ContentSystemElementTypeSpecification $type, SlotSpecification $slot): ?SlotDefaultContentViolation
    {
        $reason = $this->firstUnresolvableNode($types, $slot->defaultContent(), $slot->repeat() !== null);

        return $reason === null ? null : new SlotDefaultContentViolation(
            $type->name(),
            $type->source(),
            $slot->name(),
            \sprintf('The default content of slot "%s" of "%s" is invalid: %s', $slot->name(), $type->name(), $reason),
        );
    }

    /**
     * @param array<string, ContentSystemElementTypeSpecification> $types
     * @param list<SlotContentNode> $nodes
     */
    private function firstUnresolvableNode(array $types, array $nodes, bool $insideRepeatedSlot): ?string
    {
        foreach ($nodes as $node) {
            $component = $node['component'];
            $type = $types[$component] ?? null;

            if ($type === null) {
                return \sprintf('component "%s" is not registered', $component);
            }

            $reason = $this->firstInvalidProperty($type, $node['properties'] ?? [])
                ?? $this->firstInvalidSlot($types, $type, $node['slots'] ?? [], $insideRepeatedSlot);

            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function firstInvalidProperty(ContentSystemElementTypeSpecification $type, array $values): ?string
    {
        $properties = $type->properties();

        foreach ($values as $key => $value) {
            $propertyType = ($properties[$key] ?? null)?->type();

            if ($propertyType === null) {
                return \sprintf('"%s" declares no property "%s"', $type->name(), $key);
            }

            if (!$propertyType->admits(StoredValue::fromDecoded($propertyType->inStoredShape($value)))) {
                return \sprintf('property "%s" of "%s" does not admit the given value', $key, $type->name());
            }

            $options = $propertyType->toSchema()['enum'];

            if ($options !== null && !\in_array($value, $options, true)) {
                return \sprintf('property "%s" of "%s" offers no option %s', $key, $type->name(), json_encode($value, \JSON_THROW_ON_ERROR));
            }
        }

        return null;
    }

    /**
     * @param array<string, ContentSystemElementTypeSpecification> $types
     * @param array<string, list<array<string, mixed>>> $slotContents
     */
    private function firstInvalidSlot(array $types, ContentSystemElementTypeSpecification $type, array $slotContents, bool $insideRepeatedSlot): ?string
    {
        $declaredSlots = [];
        foreach ($type->slots() as $declared) {
            $declaredSlots[$declared->name()] = $declared;
        }

        foreach ($slotContents as $slotName => $children) {
            $slot = $declaredSlots[$slotName] ?? null;

            if ($slot === null) {
                return \sprintf('"%s" declares no slot "%s"', $type->name(), $slotName);
            }

            if ($slot->maxElements() !== null && \count($children) > $slot->maxElements()) {
                return \sprintf('slot "%s" of "%s" takes at most %d elements', $slotName, $type->name(), $slot->maxElements());
            }

            /** @var list<SlotContentNode> $children */
            foreach ($children as $child) {
                if ($slot->allowList() !== [] && !\in_array($child['component'], $slot->allowList(), true)) {
                    return \sprintf('slot "%s" of "%s" does not allow "%s"', $slotName, $type->name(), $child['component']);
                }
            }

            if ($insideRepeatedSlot && $slot->repeat() !== null && $children !== []) {
                return \sprintf('it fills the repeated slot "%s" of "%s" inside a repeated slot', $slotName, $type->name());
            }

            $reason = $this->firstUnresolvableNode($types, $children, $insideRepeatedSlot || $slot->repeat() !== null);

            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * A slot whose default content names a type that reaches the declaring type again, itself included.
     *
     * @param array<string, ContentSystemElementTypeSpecification> $types
     */
    private function cycle(array $types, ContentSystemElementTypeSpecification $type, SlotSpecification $slot): ?SlotDefaultContentViolation
    {
        foreach ($this->namedComponents($slot->defaultContent()) as $component) {
            $path = $this->path($types, $component, $type->name());

            if ($path !== null) {
                $cycle = [$type->name(), ...$path];

                return new SlotDefaultContentViolation(
                    $type->name(),
                    $type->source(),
                    $slot->name(),
                    \sprintf('Default content scaffolds without end: %s', implode(' -> ', $cycle)),
                );
            }
        }

        return null;
    }

    /**
     * The shortest chain of types from `$from` to `$to` through default content, both ends included.
     *
     * @param array<string, ContentSystemElementTypeSpecification> $types
     *
     * @return list<string>|null
     */
    private function path(array $types, string $from, string $to): ?array
    {
        $previous = [$from => null];
        $queue = [$from];

        while ($queue !== []) {
            $current = array_shift($queue);

            if ($current === $to) {
                $path = [];
                for ($step = $current; $step !== null; $step = $previous[$step]) {
                    array_unshift($path, $step);
                }

                return $path;
            }

            foreach (($types[$current] ?? null)?->slots() ?? [] as $slot) {
                foreach ($this->namedComponents($slot->defaultContent()) as $next) {
                    if (!\array_key_exists($next, $previous)) {
                        $previous[$next] = $current;
                        $queue[] = $next;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param list<SlotContentNode> $nodes
     *
     * @return list<string> every component the nodes and their nested slots name, each once
     */
    private function namedComponents(array $nodes): array
    {
        $components = [];

        foreach ($nodes as $node) {
            $components[] = $node['component'];

            foreach ($node['slots'] ?? [] as $children) {
                /** @var list<SlotContentNode> $children */
                array_push($components, ...$this->namedComponents($children));
            }
        }

        return array_values(array_unique($components));
    }
}
