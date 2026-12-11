<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Rendering;

use Shopware\Core\Framework\ContentSystem\Cache\RenderingCacheContext;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextPathResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ContextConsumer;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingExpander;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingExpansionBudget;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingMetadata;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingCandidate;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingConsumers;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingRejection;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingRuntimeResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceResolutionContext;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;

/**
 * Answers, for a whole stored forest, what context every element received. It walks the forest pre-order and
 * calls {@see ContextDistributor::distribute()} at each parent, and returns a {@see ContextDeliveryIndex};
 * it writes into no element, and the elements it walks come back untouched.
 *
 * The walk MUST run top-down, and that is a correctness requirement rather than a preference. The working
 * map a parent distributes from includes the context that parent itself received, so a container that
 * receives context and re-provides it passes on what it was given. Process a child before its parent and the
 * second hop of such a chain distributes from a map that is missing the first hop's value.
 *
 * The working map is stored values, then loader values, then received context, in
 * {@see RenderedElementFactory} precedence order — delivered context over loader-resolved over declared. It
 * is the FULL stored map, unfiltered: an undeclared stored key is a legitimate provider source, and
 * filtering to the rendered union first would make it quietly stop delivering with nothing raising.
 * Destinations omitted by mapping resolution are excluded before their providers distribute values.
 *
 * A {@see ConsumerScope::Root} consumer is filled from the ambient map argument to {@see resolve()}, not by
 * the walk, so it receives at any depth with no intermediate wiring.
 *
 * A {@see ConsumerScope::Item} mapping is resolved once per item of the closest enclosing repeated slot, at any
 * depth inside it. The items are the entries of the slot owner's working value under the slot's `over` property,
 * in the order the component template loops in: the entities of an `EntitySearchResult`, the values of an
 * array, the iteration of any other `\Traversable`. The per-item values land in
 * {@see ContextDelivery::$itemDeliveries}, never in the working map, so no provider hands them on. A text holding an
 * admitted item token is expanded once per item into the same deliveries, against the render's one expansion budget,
 * and leaves the working map as well. A repeated slot whose content carries neither an item mapping nor an item token
 * gets no items at all.
 *
 * @internal
 */
#[Package('framework')]
final readonly class ContextDeliveryResolver
{
    public function __construct(
        private ContextDistributor $distributor,
        private ContextPathResolver $pathResolver,
        private MappingRuntimeResolver $mappingResolver,
        private RepeatedSlotResolver $repeatedSlots,
        private InlineMappingExpander $inlineMappingExpander,
    ) {
    }

    /**
     * `$loaderValues` is keyed by element id, then by requirement key — the shape
     * {@see ElementDataResolver::resolve()} returns per element, collected for the forest. It arrives
     * precomputed rather than being resolved here because loading completes for the whole forest before any
     * distribution starts: a provider may hand on a loaded value, so every load must already have happened
     * by the time the first parent distributes. An element with no entry simply has no loader values, which
     * is the ordinary case and not an error.
     *
     * `$ambientContext` is the layout's root-ambient map, resolved once per render by {@see ElementLowering}
     * and passed in so root delivery never depends on tree shape. An empty map (SKELETON, no wrapper) delivers
     * nothing and is never a signal to fall back to a tree lookup.
     *
     * `$inlineMappings` are the authored token spans of the forest, whose item tokens are expanded per item here,
     * against `$expansionBudget`, the budget the forest's inline expansion already consumed from.
     *
     * @param list<StoredElement> $forest roots in order
     * @param array<string, array<string, mixed>> $loaderValues element id => requirement key => resolved value
     * @param array<string, mixed> $ambientContext root-ambient values, keyed by page-level requirement key
     *
     * @throws ContentSystemException when a required consumer's path cannot be resolved
     */
    public function resolve(
        array $forest,
        array $loaderValues,
        array $ambientContext,
        RenderingCacheContext $cacheContext,
        ?string $rootSource,
        InlineMappingMetadata $inlineMappings,
        InlineMappingExpansionBudget $expansionBudget,
    ): ContextDeliveryIndex {
        $deliveries = [];

        foreach ($forest as $root) {
            $this->walk(
                $root,
                $loaderValues,
                $ambientContext,
                new ContextDelivery($root->id),
                $deliveries,
                $cacheContext,
                $rootSource,
                null,
                [],
                $inlineMappings,
                $expansionBudget,
            );
        }

        return new ContextDeliveryIndex($deliveries);
    }

    /**
     * The root-scoped overlay runs FIRST, before the working map is read: a root-delivered value must be in
     * the working map for the element's own providers to hand it on, exactly as a parent-delivered one is.
     * Records what this element received before descending, so a parent's entry is always in place before its
     * children's.
     *
     * @param array<string, array<string, mixed>> $loaderValues
     * @param array<string, mixed> $ambientContext
     * @param array<string, ContextDelivery> $deliveries
     * @param RepeatedSlotItems|null $items the items of the closest repeated slot enclosing the element, if any
     * @param array<string, array<int, MappingCandidate>> $admittedItemTokens the element's admitted item tokens, by property and offset
     */
    private function walk(
        StoredElement $element,
        array $loaderValues,
        array $ambientContext,
        ContextDelivery $delivery,
        array &$deliveries,
        RenderingCacheContext $cacheContext,
        ?string $rootSource,
        ?RepeatedSlotItems $items,
        array $admittedItemTokens,
        InlineMappingMetadata $inlineMappings,
        InlineMappingExpansionBudget $expansionBudget,
    ): void {
        $delivery = $this->overlayRootContext(
            $element,
            $loaderValues,
            $ambientContext,
            $delivery,
            $cacheContext,
            $rootSource,
        );

        $delivery = $this->overlayItemContext(
            $element,
            $loaderValues,
            $ambientContext,
            $delivery,
            $cacheContext,
            $rootSource,
            $items,
            $admittedItemTokens,
            $inlineMappings,
            $expansionBudget,
        );

        $deliveries[$element->id] = $delivery;

        $children = $this->childrenInDeliveryOrder($element);

        if ($children === []) {
            return;
        }

        $workingValues = $this->workingValues($element, $loaderValues, $delivery);
        $childItems = $this->childItemsInDeliveryOrder($element, $workingValues, $items, $inlineMappings);
        $childAdmittedItemTokens = [];
        foreach ($children as $index => $child) {
            $childAdmittedItemTokens[$index] = $childItems[$index] === null
                ? []
                : $this->inlineMappingExpander->admittedItemTokens($child, $childItems[$index]->itemSource, $inlineMappings, $cacheContext);
        }

        $childDeliveries = $this->distributor->distribute(
            $element,
            $workingValues,
            $children,
            array_map(array_keys(...), $childAdmittedItemTokens),
        );

        foreach ($children as $index => $child) {
            $this->walk(
                $child,
                $loaderValues,
                $ambientContext,
                $childDeliveries[$index],
                $deliveries,
                $cacheContext,
                $rootSource,
                $childItems[$index],
                $childAdmittedItemTokens[$index],
                $inlineMappings,
                $expansionBudget,
            );
        }
    }

    /**
     * Admits each item-scoped mapping once against the item source, then resolves it once per item through the
     * mapping runtime, with the item standing in for the root value of the item source. The outcomes follow the
     * root mapping rules: a rejected mapping leaves the destination out, a missing or empty source permits fallback
     * for that item, and a resolved null is delivered. Outside a repeated slot an item-scoped mapping has no item
     * and resolves nothing.
     *
     * A text holding an admitted item token is expanded once per item in the same pass. Context delivered to the same
     * property outranks authored text, so such a property keeps its delivered value and is not expanded.
     *
     * @param array<string, array<string, mixed>> $loaderValues
     * @param array<string, mixed> $ambientContext
     * @param array<string, array<int, MappingCandidate>> $admittedItemTokens
     */
    private function overlayItemContext(
        StoredElement $element,
        array $loaderValues,
        array $ambientContext,
        ContextDelivery $delivery,
        RenderingCacheContext $cacheContext,
        ?string $rootSource,
        ?RepeatedSlotItems $items,
        array $admittedItemTokens,
        InlineMappingMetadata $inlineMappings,
        InlineMappingExpansionBudget $expansionBudget,
    ): ContextDelivery {
        if ($items === null) {
            return $delivery;
        }

        $mappingConsumers = new MappingConsumers();
        $admitted = [];
        foreach ($element->contextDefinitions->getAllConsumers() as $consumerKey => $consumer) {
            if (!$mappingConsumers->isItemMapping($consumer)) {
                continue;
            }

            $destinationKey = (string) $consumerKey;
            $candidate = $this->mappingResolver->admitStoredProperty(
                $items->itemSource,
                $element->component,
                $destinationKey,
                $consumer->type,
                $consumer->source,
                $cacheContext,
            );
            if ($candidate instanceof MappingCandidate) {
                $admitted[$destinationKey] = ['candidate' => $candidate, 'source' => $consumer->source];
            }
        }

        $admittedItemTokens = array_diff_key($admittedItemTokens, $delivery->context);

        if ($admitted === [] && $admittedItemTokens === []) {
            return $delivery;
        }

        $expandedProperties = $this->inlineMappingExpander->expandForItems(
            $element,
            $admittedItemTokens,
            $items->itemSource,
            $items->items,
            $ambientContext,
            $rootSource,
            $cacheContext,
            $loaderValues[$element->id] ?? [],
            $inlineMappings,
            $expansionBudget,
        );

        $itemDeliveries = [];
        foreach ($items->items as $itemIndex => $item) {
            $context = [];
            $mappingFallbackKeys = [];
            $resolutionContext = new MappingSourceResolutionContext(
                $element,
                [$items->itemSource => $item],
                $loaderValues[$element->id] ?? [],
                $cacheContext,
            );

            foreach ($admitted as $destinationKey => $mapping) {
                $resolved = $this->mappingResolver->resolveAdmittedProperty(
                    $items->itemSource,
                    $mapping['candidate'],
                    $mapping['source'],
                    $resolutionContext,
                );

                if ($resolved instanceof MappingRejection) {
                    continue;
                }

                if ($resolved->isNoValue() || ($resolved->value !== null && $this->isEmptyMappingValue($resolved->value))) {
                    $mappingFallbackKeys[] = $destinationKey;

                    continue;
                }

                $context[$destinationKey] = $resolved->value;
            }

            $itemDeliveries[] = new ItemDelivery($context, $mappingFallbackKeys, $expandedProperties[$itemIndex]);
        }

        return new ContextDelivery(
            $delivery->elementId,
            $delivery->context,
            $delivery->distributionReferencedKeys,
            $delivery->mappingFallbackKeys,
            $itemDeliveries,
            array_map('strval', array_keys($admittedItemTokens)),
        );
    }

    /**
     * Pairs each child of {@see childrenInDeliveryOrder()} with the items it renders for: a repeated slot of this
     * element starts its own items, every other slot hands on the items this element sits in. A repeated slot
     * whose content neither an item mapping nor an item token reads starts none, so its collection is never walked.
     * A filled repeated slot inside items fails, because the write gate never admits it.
     *
     * @param array<string, mixed> $workingValues
     *
     * @return list<RepeatedSlotItems|null>
     */
    private function childItemsInDeliveryOrder(StoredElement $element, array $workingValues, ?RepeatedSlotItems $items, InlineMappingMetadata $inlineMappings): array
    {
        $childItems = [];

        $mappingConsumers = new MappingConsumers();

        foreach ($element->slots as $slotName => $children) {
            $repeat = $this->repeatedSlots->repeatOf($element->component, (string) $slotName);
            $slotItems = $items;

            if ($repeat !== null && $items !== null && $children !== []) {
                // WHY: The outer RenderedElement::forItem() would merge the inner slot's per-item overlays by the
                // outer index.
                throw ContentSystemException::nestedRepeatedSlotRendered($element->id, (string) $slotName);
            }

            if ($repeat !== null) {
                $slotItems = $mappingConsumers->containItemMapping($children, $inlineMappings)
                    ? new RepeatedSlotItems($repeat->as(), $this->itemSequence($workingValues[$repeat->over()] ?? null))
                    : null;
            }

            foreach ($children as $_) {
                $childItems[] = $slotItems;
            }
        }

        return $childItems;
    }

    /**
     * The sequence a template loop over the value walks: the entities of an `EntitySearchResult`, the values of an
     * array, the iteration of any other `\Traversable`, and nothing for any other value.
     *
     * @return list<mixed>
     */
    private function itemSequence(mixed $value): array
    {
        // WHY: An EntitySearchResult is Traversable only through a deprecated iterator that throws in 6.8, and a
        // template loops over its entities.
        if ($value instanceof EntitySearchResult) {
            return array_values($value->getEntities()->getElements());
        }

        if (\is_array($value)) {
            return array_values($value);
        }

        if ($value instanceof \Traversable) {
            return iterator_to_array($value, false);
        }

        return [];
    }

    /**
     * Fills this element's root-scoped consumers from the ambient map, on top of what its parent delivered.
     *
     * Ordinary consumers match on their map key; mappings match on their typed source reference. Delivery lands
     * under `propertyAlias ?? consumerKey`, so a mapping lands on the property that keys its map entry.
     *
     * An ambient `null` delivers nothing, matching the provider null gate in
     * {@see ContextDistributor::distribute()}. An ordinary dotted path that resolves to null still delivers
     * present null. Mappings resolve through their candidate's provider and omit a destination with no value.
     *
     * Root-scoped writes run after the parent's, so they win a shared property key. Nothing can produce that
     * collision today (`WiringPlanner::validatePropertyAliases()` makes the base keys an element's consumers
     * write unique across both scopes), so the order is defensive rather than a rule anything relies on.
     *
     * @param array<string, array<string, mixed>> $loaderValues
     * @param array<string, mixed> $ambientContext
     */
    private function overlayRootContext(
        StoredElement $element,
        array $loaderValues,
        array $ambientContext,
        ContextDelivery $delivery,
        RenderingCacheContext $cacheContext,
        ?string $rootSource,
    ): ContextDelivery {
        $context = $delivery->context;
        $mappingFallbackKeys = $delivery->mappingFallbackKeys;
        $overlaid = false;

        $mappingConsumers = new MappingConsumers();
        foreach ($element->contextDefinitions->getAllConsumers() as $consumerKey => $consumer) {
            if ($consumer->scope !== ConsumerScope::Root) {
                continue;
            }

            if ($mappingConsumers->isMapping($consumer)) {
                $mappingSource = $consumer->source;
                if ($rootSource === null) {
                    continue;
                }

                $destinationKey = (string) $consumerKey;
                $resolved = $this->mappingResolver->resolveProperty(
                    $rootSource,
                    (string) $consumerKey,
                    $consumer->type,
                    $mappingSource,
                    new MappingSourceResolutionContext(
                        $element,
                        $ambientContext,
                        $loaderValues[$element->id] ?? [],
                        $cacheContext,
                    ),
                );
                if ($resolved instanceof MappingRejection) {
                    continue;
                }

                if ($resolved->isNoValue()) {
                    unset($context[$destinationKey]);
                    $mappingFallbackKeys[] = $destinationKey;

                    continue;
                }

                if ($resolved->value !== null && $this->isEmptyMappingValue($resolved->value)) {
                    unset($context[$destinationKey]);
                    $mappingFallbackKeys[] = $destinationKey;

                    continue;
                }

                $context[$destinationKey] = $resolved->value;
                $overlaid = true;

                continue;
            }

            $contextPath = (string) $consumerKey;

            foreach ($ambientContext as $ambientKey => $value) {
                if ($value === null || !$this->pathResolver->matches($ambientKey, $contextPath)) {
                    continue;
                }

                $resolved = $contextPath !== $ambientKey
                    ? $this->ambientValueFor($element, $contextPath, $consumer, $ambientKey, $value)
                    : $value;

                $context[$consumer->propertyAlias ?? $consumerKey] = $resolved;
                $overlaid = true;
            }
        }

        if (!$overlaid && $mappingFallbackKeys === $delivery->mappingFallbackKeys) {
            return $delivery;
        }

        return new ContextDelivery(
            $delivery->elementId,
            $context,
            $delivery->distributionReferencedKeys,
            array_values(array_unique($mappingFallbackKeys)),
            $delivery->itemDeliveries,
            $delivery->itemExpandedKeys,
        );
    }

    private function isEmptyMappingValue(mixed $value): bool
    {
        return $value === ''
            || $value === []
            || ($value instanceof \Countable && \count($value) === 0);
    }

    /**
     * An exact match hands on the SAME PHP instance, which is what makes the value-index instance map collapse
     * a root delivery onto the ambient loader value's ref. A dot path resolves through the value, which needs
     * a {@see Struct} to traverse: a required consumer that cannot get one fails naming this element, an
     * optional one yields null. Ordinary consumers receive that null.
     *
     * Mappings use provider dispatch above. This method only resolves ordinary root wiring.
     */
    private function ambientValueFor(
        StoredElement $element,
        string $consumerKey,
        ContextConsumer $consumer,
        string $ambientKey,
        mixed $data,
    ): mixed {
        if ($consumerKey === $ambientKey) {
            $resolved = $data;
        } elseif (!$data instanceof Struct) {
            if ($consumer->required) {
                throw ContentSystemException::contextPathNotResolvable(
                    $consumerKey,
                    $element->id,
                    'Context data is not a Struct instance'
                );
            }

            return null;
        } else {
            $path = $this->pathResolver->parseContextKey($consumerKey);
            $resolved = $this->pathResolver->resolvePath($data, $path, $consumer->required, $consumerKey, $element->id);
        }

        return $resolved;
    }

    /**
     * Slot-then-index order: every child of the first slot in declaration order, then every child of the
     * next. {@see ContextDistributor} hands indexed and sliced positions out against this sequence and
     * cannot check it, so producing it correctly is this class's job — a different order silently gives a
     * different child a different item rather than failing.
     *
     * @return list<StoredElement>
     */
    private function childrenInDeliveryOrder(StoredElement $element): array
    {
        return array_merge([], ...array_values($element->slots));
    }

    /**
     * Later writes win, which is what puts delivered context over loader-resolved over declared. Each tier
     * is written key by key rather than merged wholesale. A null loader value preserves authored content
     * only for a mapping in fallback mode; ordinary loader nulls and delivered nulls remain present values.
     * A property expanded per item has no item-independent value, so it is left out like an omitted mapping.
     *
     * @param array<string, array<string, mixed>> $loaderValues
     *
     * @return array<string, mixed>
     */
    private function workingValues(StoredElement $element, array $loaderValues, ContextDelivery $delivery): array
    {
        $values = array_map(
            static fn (StoredValue $value): mixed => $value->jsonSerialize(),
            $element->properties()
        );

        foreach ($loaderValues[$element->id] ?? [] as $key => $value) {
            if ($value === null && \in_array($key, $delivery->mappingFallbackKeys, true)) {
                continue;
            }

            $values[$key] = $value;
        }

        foreach ($delivery->context as $key => $value) {
            $values[$key] = $value;
        }

        $mappingConsumers = new MappingConsumers();
        foreach ($element->contextDefinitions->getAllConsumers() as $consumerKey => $consumer) {
            if (!$mappingConsumers->isMapping($consumer)) {
                continue;
            }

            $key = (string) $consumerKey;
            if (!\array_key_exists($key, $delivery->context) && !\in_array($key, $delivery->mappingFallbackKeys, true)) {
                unset($values[$key]);
            }
        }

        foreach ($delivery->itemExpandedKeys as $key) {
            unset($values[$key]);
        }

        return $values;
    }
}
