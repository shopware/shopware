<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Rendering;

use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutDiagnostics;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ContentDataLoaderResult;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\Distribution\KeyedDistributionConfig;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertySpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertyType;
use Shopware\Core\Framework\ContentSystem\Layout\Type\StoredDefaultProvider;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingConsumers;
use Shopware\Core\Framework\ContentSystem\Output\Index\ValueOrigin;
use Shopware\Core\Framework\ContentSystem\Output\Index\ValueProvenance;
use Shopware\Core\Framework\ContentSystem\Resolution\ElementResolver;
use Shopware\Core\Framework\Log\Package;

/**
 * Mints the {@see RenderedElement} for one {@see StoredElement}, and owns the rule deciding which of that
 * element's keys survive onto the rendered side.
 *
 * A rendered element's properties are derived, not inherited. A stored element may carry any number of
 * keys; only those in the union of four members appear on the rendered element, and everything else is
 * dropped:
 *
 * - declared authored properties — every key the element's type declares except a resolvable reference,
 *   carrying the stored value under that key. A primitive, a bare `object` and any union are all authored
 * - requirement keys — the keys of the element's data requirements, carrying the resolved loader value
 * - delivered context keys — the keys context was actually delivered under, carrying the delivered value
 * - distribution-referenced keys — stored keys a parent's distribution config dereferences by name (today
 *   only {@see KeyedDistributionConfig::$keyProperty}),
 *   carrying the stored value under that key, unless that key is a resolvable reference property
 *
 * "Delivered" means delivered: a consumer key the element declares but which no ancestor fulfilled is not
 * a member, so it does not appear at all rather than appearing as null. An explicit null on a rendered
 * property can come from a loader's {@see ContentDataLoaderResult::notFound()}, an under-supplied distribution
 * strategy, an optional ordinary dotted-root consumer whose path cannot be traversed, or a mapping resolving
 * an explicit null. Neither authoring nor non-delivery is among them — an authored null and an
 * undelivered consumer key are both absent. Keeping present-null and key-absent apart is the point of the
 * distinction.
 *
 * A consumer carrying a typed source — a data mapping — replaces the target property's authored and
 * loader-resolved value when it resolves to a value, including an explicit null. A missing or empty mapping
 * may use the authored or loader-resolved value instead. Invalid mappings remain omitted; provider errors
 * propagate before minting.
 *
 * The same reading applies to a declared key with no stored value: the member carries "the stored value
 * under that key", so a declared reference property nothing filled is absent rather than null. An authored
 * null counts as no stored value for the same reason — the two stored-value members skip a null-variant
 * {@see StoredValue} rather than rendering it — which is what keeps authoring out of the producer set
 * above.
 *
 * This is also where a {@see StoredValue} is unwrapped on the way to the rendered side: a wrapped value must
 * never reach the rendered element. It is not the module's only unwrap — {@see ElementDataResolver} unwraps
 * the same map to feed the loader input resolver — but it is the one this path goes through.
 *
 * @internal
 */
#[Package('framework')]
final readonly class RenderedElementFactory
{
    public function __construct(
        private AbstractContentSystemElementTypeRegistry $typeRegistry,
    ) {
    }

    /**
     * Members are written lowest tier first, so a higher tier overwrites what a lower one wrote. Highest
     * wins: delivered context, then loader-resolved, then declared authored, then distribution-referenced.
     * The first three reproduce the order the current pipeline writes in. The last two cannot differ in
     * practice — both copy the same stored value — so their relative order is fixed purely for
     * determinism, and carries no behavioural meaning.
     *
     * THE WRITE ORDER IS LOAD-BEARING TWICE. It decides which value a contested key carries, and — because
     * each write records its own provenance next to it — which category the resolved-value index files that
     * key under. Reordering these loops for readability would silently recategorise index entries while every
     * value stayed correct, so a provenance assertion guards the order, not only a value assertion.
     *
     * An item-mapped destination is absent from the shared property map, because no item-independent delivery
     * fills it. Each item's overlay composes the same members once more for the item-mapped destinations alone,
     * from that item's delivery: the resolved value, or the authored or loader-resolved fallback when the item's
     * source was missing or empty. A property expanded per item is absent from the shared map too, and its overlay
     * reads the text expanded for that item as its authored value.
     *
     * @param array<string, ResolvedLoaderValue> $resolvedLoaderValues keyed by requirement key
     * @param array<string, mixed> $deliveredContext keyed by the key context was delivered under
     * @param list<string> $distributionReferencedKeys stored keys a parent's distribution config names
     * @param array<string, list<RenderedElement>> $slots already-minted children
     * @param list<string> $mappingFallbackKeys mapped destinations whose missing or empty source permits fallback
     * @param list<ItemDelivery> $itemDeliveries one per item of the enclosing repeated slot, in item order
     * @param list<string> $itemExpandedKeys inline-mappable properties expanded per item
     */
    public function create(
        StoredElement $stored,
        array $resolvedLoaderValues,
        array $deliveredContext,
        array $distributionReferencedKeys,
        array $slots,
        array $mappingFallbackKeys,
        array $itemDeliveries,
        array $itemExpandedKeys,
    ): ElementMintResult {
        $declaredProperties = $this->declaredProperties($stored->component);
        $itemExpandedKeySet = array_fill_keys($itemExpandedKeys, true);

        [$properties, $provenance] = $this->compose(
            $stored,
            $declaredProperties,
            $resolvedLoaderValues,
            $deliveredContext,
            $distributionReferencedKeys,
            $mappingFallbackKeys,
            withheldKeys: $itemExpandedKeySet,
        );

        // INVARIANT: An item-expanded key carries no whole-field mapping, because `InlineMappableTypeValidator` keeps
        // `inlineMappable` and `mappable` exclusive, so an overlay needs no element-level mapping fallback keys.
        $itemKeys = $this->itemMappedKeys($stored) + $itemExpandedKeySet;
        $itemProperties = [];
        $itemProvenance = [];
        foreach ($itemDeliveries as $itemDelivery) {
            $expandedValues = array_map(StoredValue::ofString(...), $itemDelivery->expandedProperties);

            [$itemProperties[], $itemProvenance[]] = $this->compose(
                $expandedValues === [] ? $stored : $stored->withProperties(array_replace($stored->properties(), $expandedValues)),
                $declaredProperties,
                $resolvedLoaderValues,
                $itemDelivery->context,
                $distributionReferencedKeys,
                $itemDelivery->mappingFallbackKeys,
                $itemKeys,
            );
        }

        // INVARIANT: An element whose every overlay is empty carries none, so only an element with a value that
        // differs per item has item properties.
        if (array_filter($itemProperties) === []) {
            $itemProperties = [];
            $itemProvenance = [];
        }

        return new ElementMintResult(
            new RenderedElement($stored->id, $stored->component, $properties, $slots, $stored->style, $itemProperties),
            $provenance,
            $itemProvenance,
        );
    }

    /**
     * The skeleton shape: structure only, no properties at all — and therefore no provenance, because
     * provenance describes property keys and there are none.
     *
     * @param array<string, list<RenderedElement>> $slots
     */
    public function createStructural(StoredElement $stored, array $slots): ElementMintResult
    {
        return new ElementMintResult(
            new RenderedElement($stored->id, $stored->component, [], $slots, $stored->style),
            [],
        );
    }

    /**
     * @param array<string, PropertySpecification> $declaredProperties
     * @param array<string, ResolvedLoaderValue> $resolvedLoaderValues
     * @param array<string, mixed> $deliveredContext
     * @param list<string> $distributionReferencedKeys
     * @param list<string> $mappingFallbackKeys
     * @param array<string, true>|null $onlyKeys the keys an item overlay composes, null for the shared property map
     * @param array<string, true> $withheldKeys keys no stored or loader-resolved member writes, because only item overlays carry them
     *
     * @return array{array<string, mixed>, array<string, ValueProvenance>}
     */
    private function compose(
        StoredElement $stored,
        array $declaredProperties,
        array $resolvedLoaderValues,
        array $deliveredContext,
        array $distributionReferencedKeys,
        array $mappingFallbackKeys,
        ?array $onlyKeys = null,
        array $withheldKeys = [],
    ): array {
        $storedProperties = $stored->properties();
        $properties = [];
        $provenance = [];

        $mappingConsumers = new MappingConsumers();
        $mappedPropertyKeys = [];
        $omittedMappingKeys = [];
        foreach ($stored->contextDefinitions->getAllConsumers() as $consumerKey => $consumer) {
            if (!$mappingConsumers->isMapping($consumer)) {
                continue;
            }

            $key = (string) $consumerKey;
            $mappedPropertyKeys[] = $key;
            if (!\array_key_exists($key, $deliveredContext) && !\in_array($key, $mappingFallbackKeys, true)) {
                $omittedMappingKeys[$key] = true;
            }
        }

        $omittedMappingKeys += $withheldKeys;

        foreach ($this->restrictedTo($distributionReferencedKeys, $onlyKeys) as $key) {
            if (isset($omittedMappingKeys[$key]) || $this->isDeclaredReference($declaredProperties, $key)) {
                continue;
            }

            if ($this->carriesAValue($storedProperties, $key)) {
                $properties[$key] = $storedProperties[$key]->jsonSerialize();
                $provenance[$key] = new ValueProvenance(ValueOrigin::DistributionReferenced);
            }
        }

        foreach ($this->restrictedTo($this->declaredAuthoredKeys($declaredProperties), $onlyKeys) as $key) {
            if (isset($omittedMappingKeys[$key])) {
                continue;
            }

            if ($this->carriesAValue($storedProperties, $key)) {
                $properties[$key] = $storedProperties[$key]->jsonSerialize();
                $provenance[$key] = new ValueProvenance(ValueOrigin::DeclaredAuthored);
            }
        }

        foreach ($this->restrictedTo(array_keys($stored->dataRequirements), $onlyKeys) as $key) {
            if (isset($withheldKeys[$key]) || (\in_array($key, $mappedPropertyKeys, true) && !\in_array($key, $mappingFallbackKeys, true))) {
                continue;
            }

            if (\array_key_exists($key, $resolvedLoaderValues)) {
                if (\in_array($key, $mappingFallbackKeys, true) && $resolvedLoaderValues[$key]->value === null) {
                    continue;
                }

                $properties[$key] = $resolvedLoaderValues[$key]->value;
                $provenance[$key] = new ValueProvenance(
                    ValueOrigin::LoaderResolved,
                    $resolvedLoaderValues[$key]->identity,
                );
            }
        }

        foreach ($deliveredContext as $key => $value) {
            $properties[$key] = $value;
            $provenance[$key] = new ValueProvenance(ValueOrigin::DeliveredContext);
        }

        return [$properties, $provenance];
    }

    /**
     * @param list<string> $keys
     * @param array<string, true>|null $onlyKeys
     *
     * @return list<string>
     */
    private function restrictedTo(array $keys, ?array $onlyKeys): array
    {
        if ($onlyKeys === null) {
            return $keys;
        }

        return array_values(array_filter($keys, static fn (string $key): bool => isset($onlyKeys[$key])));
    }

    /**
     * @return array<string, true>
     */
    private function itemMappedKeys(StoredElement $stored): array
    {
        $mappingConsumers = new MappingConsumers();
        $keys = [];

        foreach ($stored->contextDefinitions->getAllConsumers() as $consumerKey => $consumer) {
            if ($mappingConsumers->isItemMapping($consumer)) {
                $keys[(string) $consumerKey] = true;
            }
        }

        return $keys;
    }

    /**
     * The two stored-value tiers admit a key only when the stored map holds it and the value it holds is
     * not the null variant. An authored null is no value, so it contributes no key, which is what keeps
     * authoring out of the producer set for a rendered null — that null always means some resolution ran
     * and found nothing, never that someone typed one. It is also the reading the resolvability gate
     * already takes: {@see LayoutDiagnostics} counts a
     * required property holding an authored null as unresolved, so a value the gate refuses to call
     * satisfied must not render as a satisfied one.
     *
     * @param array<string, StoredValue> $storedProperties
     */
    private function carriesAValue(array $storedProperties, string $key): bool
    {
        return isset($storedProperties[$key]) && !$storedProperties[$key]->isNull();
    }

    /**
     * The shared invariant of both stored-value tiers: a stored value under a resolvable reference property
     * never reaches the rendered element, whichever tier would otherwise have carried it. Such a property's
     * stored value is an id the pipeline resolves, and serving the raw id in the place a hydrated entity
     * belongs would hand the Twig filter chain a string where it expects the object. The two tiers express
     * the one rule differently only because their defaults about declaredness are opposite: this tier admits
     * by default and so excludes resolvable references, while the declared tier admits nothing by default and
     * so selects everything else.
     *
     * An undeclared key is not a resolvable reference and passes. That is the ordinary case for this tier: a
     * keyed distribution's `keyProperty` names a stored key that is usually declared by nothing at all.
     *
     * @param array<string, PropertySpecification> $declaredProperties
     */
    private function isDeclaredReference(array $declaredProperties, string $key): bool
    {
        return isset($declaredProperties[$key]) && $this->isResolvableReference($declaredProperties[$key]->type());
    }

    /**
     * The one thing a declaration can be that nothing authors: a single class string naming the type a loader
     * or a context delivery fills. Everything else — a primitive, a bare `object`, an `array`, and any union,
     * whether its members are all primitive or mixed — is authored, and its stored value is what serving means.
     *
     * This mirrors {@see ElementResolver::resolve()}'s own split, which files exactly these declarations under
     * `PropertyKind::Primitive`. The two must agree: a property diagnostics calls satisfied by a stored value
     * is a property serving has to render from that same value.
     */
    private function isResolvableReference(PropertyType $type): bool
    {
        return $type->referenceFqcn() !== null;
    }

    /**
     * The declared tier's half of the invariant above: it carries every authored key the type declares and
     * leaves each resolvable reference to whichever member fills it — a loader through the requirement tier,
     * or an ancestor through the delivered-context tier. The declared tier serves every property that is not a
     * resolvable reference. {@see StoredDefaultProvider} seeds only properties with a non-null primitive
     * default of their own, or nested members with such defaults. Consequently, the declared tier can serve an
     * authored value for a property the provider did not seed; that is the intended direction.
     *
     * @param array<string, PropertySpecification> $declaredProperties
     *
     * @return list<string>
     */
    private function declaredAuthoredKeys(array $declaredProperties): array
    {
        $keys = [];

        foreach ($declaredProperties as $key => $property) {
            if (!$this->isResolvableReference($property->type())) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * A component naming no registered type declares nothing rather than failing: the virtual root is
     * exactly that case, since its component has no type definition at all.
     *
     * @return array<string, PropertySpecification>
     */
    private function declaredProperties(string $component): array
    {
        if (!$this->typeRegistry->has($component)) {
            return [];
        }

        return $this->typeRegistry->get($component)->properties();
    }
}
