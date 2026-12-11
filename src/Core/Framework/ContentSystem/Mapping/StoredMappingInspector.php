<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mapping;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutDiagnostics;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertySpecification;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingInterpolator;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingToken;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingTokenParser;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\ContentSystem\Validation\StoredMappingValidator;
use Shopware\Core\Framework\Log\Package;

/**
 * The admissibility rules for stored data mappings, in one place and reporting-agnostic: every mapping names
 * a mappable property, a catalogued path, and a value the
 * property can hold.
 *
 * {@see StoredMappingValidator} refuses the `content_layout` write, {@see LayoutDiagnostics} reports findings
 * on editor routes, and map mutations and default seeding use {@see admitProperty()} or {@see admitItemProperty()}
 * before storing a candidate.
 *
 * The rules are keyed on the ROOT SOURCE, not on the root-ambient context: a catalogue lookup needs the
 * source id, and a resolved context cannot supply one. That is the reason this is not simply another check
 * inside the analysis, and the reason both callers have to be handed the source explicitly. An item-scoped
 * mapping is keyed on the ITEM SOURCE instead, the `as` of the repeated slot enclosing its element, so it is
 * judged with or without a root source, while a root-scoped one is unjudged without a root source.
 *
 * {@see MappingConsumers} decides what counts as a mapping, shared across admission and its callers.
 *
 * Ordinary root- and parent-scoped consumers remain outside these rules.
 *
 * TWO KINDS OF MAPPING ARE JUDGED HERE, and they are found in different places. A whole-field mapping is a context
 * CONSUMER carrying a typed source, so it is declared and can be enumerated. An INLINE mapping is a `{{map:path}}`
 * token inside an `inlineMappable` string PROPERTY: nothing declares it, so {@see inspectElementInline()} scans the
 * text for it, in each language entry of a translatable property. Mapping-like text in other properties is
 * literal and is not inspected. An item token, `{{map:item@path}}`, is judged like an item-scoped mapping: against
 * the item source of the repeated slot enclosing its element, with or without a root source.
 *
 * The write gate and diagnose route share {@see inspect()}, so mappings in opted-in properties are judged by the
 * same rules. Preview reports mapping faults through diagnostics without blocking rendering.
 *
 * @internal
 */
#[Package('framework')]
final class StoredMappingInspector
{
    public function __construct(
        private readonly AbstractContentSystemElementTypeRegistry $typeRegistry,
        private readonly AbstractContentSystemMappingCandidateRegistry $candidateRegistry,
        private readonly MappingTypeCompatibility $compatibility,
        private readonly MappingConsumers $mappingConsumers,
        private readonly InlineMappingTokenParser $tokenParser,
        private readonly RepeatedSlotResolver $repeatedSlots,
    ) {
    }

    /**
     * @param list<StoredElement> $roots
     *
     * @return list<MappingProblem>
     */
    public function inspect(array $roots, string $rootSource): array
    {
        $problems = [];
        $itemSources = $this->repeatedSlots->itemSources($roots);

        foreach ($this->flatten($roots) as $element) {
            $itemSource = $itemSources[$element->id] ?? null;

            foreach ($this->inspectElement($element, $rootSource, $itemSource) as $problem) {
                $problems[] = $problem;
            }

            foreach ($this->inspectElementInline($element, $rootSource, $itemSource, reportUnboundRootTokens: true) as $problem) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /**
     * Whole-field mapping findings only, for structural replacement code that reports dropped consumers and for
     * diagnostics without a root source. Inline-token diagnostics cannot represent dropped wiring because tokens
     * are authored property text.
     *
     * @param list<StoredElement> $roots
     * @param string|null $rootSource null leaves root-scoped mappings unjudged
     * @param string|null $enclosingItemSource the item source of the repeated slot the roots sit in, if any
     *
     * @return list<MappingProblem>
     */
    public function inspectWholeField(array $roots, ?string $rootSource, ?string $enclosingItemSource = null): array
    {
        $problems = [];
        $itemSources = $this->repeatedSlots->itemSources($roots, $enclosingItemSource);

        foreach ($this->flatten($roots) as $element) {
            foreach ($this->inspectElement($element, $rootSource, $itemSources[$element->id] ?? null) as $problem) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /**
     * Inline tokens are explicit mapping intent even when no root source is bound. A root token reports that missing
     * prerequisite without consulting a source-specific candidate catalogue, when `$reportUnboundRootTokens` asks for
     * it. An item token is judged against its repeated slot's item source, which needs no root source. Whole-field
     * mappings remain unjudged here.
     *
     * @param list<StoredElement> $roots
     *
     * @return list<MappingProblem>
     */
    public function inspectInlineWithoutRootSource(array $roots, bool $reportUnboundRootTokens = true): array
    {
        $problems = [];
        $itemSources = $this->repeatedSlots->itemSources($roots);

        foreach ($this->flatten($roots) as $element) {
            foreach ($this->inspectElementInline($element, null, $itemSources[$element->id] ?? null, $reportUnboundRootTokens) as $problem) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /**
     * The admission decision used when creating a mapping or seeding a declared default. A successful
     * candidate supplies the exact source and context type that must be stored together.
     *
     * @param string $rootSource the source whose catalogue is asked: the layout's root source, or the item source for an item-scoped mapping
     * @param ConsumerScope::Root|ConsumerScope::Item $scope names the kind of source in a rejection
     */
    public function admitProperty(
        string $component,
        string $propertyKey,
        MappingSourceReference $source,
        string $rootSource,
        ConsumerScope $scope = ConsumerScope::Root,
    ): MappingCandidate|ContentSystemException {
        if (!$this->typeRegistry->has($component)) {
            return ContentSystemException::propertyNotMappable($component, $propertyKey);
        }

        $property = $this->typeRegistry->get($component)->properties()[$propertyKey] ?? null;
        if ($property === null || !$property->mappable()) {
            return ContentSystemException::propertyNotMappable($component, $propertyKey);
        }

        return $this->propertyCandidate($propertyKey, $property, $source, $rootSource, $scope);
    }

    /**
     * The admission decision used when creating an item-scoped mapping: {@see admitProperty()} against the
     * catalogue of the item source of the repeated slot that encloses the element in the forest. The layout's
     * root source plays no part in it.
     *
     * @param list<StoredElement> $forest
     */
    public function admitItemProperty(
        array $forest,
        StoredElement $element,
        string $propertyKey,
        MappingSourceReference $source,
    ): MappingCandidate|ContentSystemException {
        $itemSource = $this->repeatedSlots->enclosingItemSource($forest, $element->id);
        if ($itemSource === null) {
            return ContentSystemException::itemMappingOutsideRepeatedSlot($propertyKey, $source->displayName());
        }

        return $this->admitProperty($element->component, $propertyKey, $source, $itemSource, ConsumerScope::Item);
    }

    /**
     * The complete decision for a stored whole-field mapping, including its persisted cardinality. Rendering
     * uses this same method as the write gate so a directly stored or stale layout cannot bypass admission.
     *
     * @param ConsumerScope::Root|ConsumerScope::Item $scope names the kind of source in a rejection
     */
    public function admitStoredProperty(
        string $component,
        string $propertyKey,
        ContextType $contextType,
        MappingSourceReference $source,
        string $rootSource,
        ConsumerScope $scope = ConsumerScope::Root,
    ): MappingCandidate|ContentSystemException {
        $candidate = $this->admitProperty($component, $propertyKey, $source, $rootSource, $scope);
        if ($candidate instanceof ContentSystemException) {
            return $candidate;
        }

        if ($contextType !== $candidate->contextType) {
            return ContentSystemException::mappingContextTypeMismatch($source->displayName(), $contextType->value, $candidate->contextType->value);
        }

        return $candidate;
    }

    /**
     * The shared candidate and text-type decision for an inline token. The caller separately owns token placement
     * and the property's `inlineMappable` declaration, since both depend on the parsed token and target property.
     *
     * @param string $rootSource the source whose catalogue is asked: the layout's root source, or the item source for an item token
     * @param ConsumerScope::Root|ConsumerScope::Item $scope names the kind of source in a rejection
     */
    public function admitInlinePath(string $path, string $rootSource, ConsumerScope $scope = ConsumerScope::Root): MappingCandidate|ContentSystemException
    {
        $candidate = $this->candidateRegistry->forRootSource($rootSource)[$path] ?? null;
        if ($candidate === null || $candidate->path !== $path) {
            return $scope === ConsumerScope::Item
                ? ContentSystemException::unknownInlineItemMappingPath($path, $rootSource)
                : ContentSystemException::unknownInlineMappingPath($path, $rootSource);
        }

        if (!\in_array($candidate->valueType, InlineMappingInterpolator::STRINGIFIABLE_TYPES, true)) {
            return ContentSystemException::inlineMappingValueNotStringifiable($path, $candidate->valueType);
        }

        return $candidate;
    }

    /**
     * Whether the element reads the current item of a repeated slot: through an item-scoped mapping, or through an
     * item token in an inline-mappable property, in any language entry. A malformed item token counts too, because
     * the author still meant the current item.
     */
    public function readsCurrentItem(StoredElement $element): bool
    {
        foreach ($element->contextDefinitions->getAllConsumers() as $consumer) {
            if ($this->mappingConsumers->isItemMapping($consumer)) {
                return true;
            }
        }

        if (!$this->typeRegistry->has($element->component)) {
            return false;
        }

        $declared = $this->typeRegistry->get($element->component)->properties();

        foreach ($element->properties() as $key => $value) {
            $property = $declared[(string) $key] ?? null;

            if ($property === null || !$property->inlineMappable()) {
                continue;
            }

            foreach ($property->type()->texts($value) as ['text' => $text]) {
                foreach ($this->tokenParser->parse($text) as $token) {
                    if ($token->scope === ConsumerScope::Item) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    public function isInlineMappable(string $component, string $propertyKey): bool
    {
        if (!$this->typeRegistry->has($component)) {
            return false;
        }

        $property = $this->typeRegistry->get($component)->properties()[$propertyKey] ?? null;

        return $property?->inlineMappable() ?? false;
    }

    /**
     * A non-null provider value is checked by the same compatibility owner used when its candidate is admitted.
     * Present null is valid resolved data; the provider result, rather than this type check, distinguishes it from no value.
     */
    public function acceptsResolvedValue(MappingCandidate $candidate, mixed $value): bool
    {
        return $value === null || $this->compatibility->admits($candidate->valueType, $value);
    }

    /**
     * @param string|null $itemSource the item source of the repeated slot enclosing the element, if any
     *
     * @return list<MappingProblem>
     */
    private function inspectElement(StoredElement $element, ?string $rootSource, ?string $itemSource): array
    {
        if (!$this->typeRegistry->has($element->component)) {
            // An unregistered component is already an intrinsic well-formedness violation; this rule set does
            // not report it a second time under a mapping code.
            return [];
        }

        $declared = $this->typeRegistry->get($element->component)->properties();
        $problems = [];

        foreach ($element->contextDefinitions->getAllConsumers() as $consumerKey => $consumer) {
            if (!$this->mappingConsumers->isMapping($consumer)) {
                continue;
            }

            $source = $consumer->source;
            $propertyKey = (string) $consumerKey;

            $catalogueSource = $rootSource;
            $scope = ConsumerScope::Root;
            if ($this->mappingConsumers->isItemMapping($consumer)) {
                if ($itemSource === null) {
                    $exception = ContentSystemException::itemMappingOutsideRepeatedSlot($propertyKey, $source->displayName());
                    $problems[] = new MappingProblem($element->id, $propertyKey, $source->displayName(), $exception);

                    continue;
                }

                $catalogueSource = $itemSource;
                $scope = ConsumerScope::Item;
            }

            if ($catalogueSource === null) {
                continue;
            }

            if (!isset($declared[$propertyKey])) {
                $exception = ContentSystemException::propertyNotMappable($element->component, $propertyKey);
                $problems[] = new MappingProblem($element->id, $propertyKey, $source->displayName(), $exception);

                continue;
            }

            $decision = $this->admitStoredProperty(
                $element->component,
                $propertyKey,
                $consumer->type,
                $source,
                $catalogueSource,
                $scope,
            );
            $exception = $decision instanceof ContentSystemException ? $decision : null;
            if ($exception === null) {
                continue;
            }

            $problems[] = new MappingProblem($element->id, $propertyKey, $source->displayName(), $exception);
        }

        return $problems;
    }

    /**
     * The inline counterpart of {@see inspectElement()}: scans opted-in string properties for `{{map:path}}` tokens.
     *
     * The shape rule matches what the render path expands: top-level string properties only, containers untouched,
     * because the gate and the expansion must agree on where a token counts. See
     * `Mapping\Inline\InlineMappingExpander` for why that boundary is where it is. A translatable property is
     * judged in every language entry, because language reduction runs before expansion and may select any of them.
     *
     * @param string|null $rootSource null leaves root tokens unjudged, or reports their missing source with `$reportUnboundRootTokens`
     * @param string|null $itemSource the item source of the repeated slot enclosing the element, if any
     *
     * @return list<MappingProblem>
     */
    private function inspectElementInline(StoredElement $element, ?string $rootSource, ?string $itemSource, bool $reportUnboundRootTokens): array
    {
        if (!$this->typeRegistry->has($element->component)) {
            return [];
        }

        $declared = $this->typeRegistry->get($element->component)->properties();
        $problems = [];

        foreach ($element->properties() as $key => $value) {
            $propertyKey = (string) $key;
            $property = $declared[$propertyKey] ?? null;

            if ($property === null || !$property->inlineMappable()) {
                continue;
            }

            foreach ($property->type()->texts($value) as ['languageId' => $languageId, 'text' => $text]) {
                foreach ($this->tokenParser->parse($text) as $token) {
                    $exception = $this->inlineFault(
                        $propertyKey,
                        $token,
                        $rootSource,
                        $itemSource,
                        $reportUnboundRootTokens,
                    );

                    if ($exception === null) {
                        continue;
                    }

                    $problems[] = $this->inlineProblem($element, $propertyKey, $token, $exception, $languageId);
                }
            }
        }

        return $problems;
    }

    /**
     * A fault in a language-map entry names that entry's language, so the write rejection and the diagnose
     * violation, which both read the exception message, tell the author which text to fix.
     */
    private function inlineProblem(
        StoredElement $element,
        string $propertyKey,
        InlineMappingToken $token,
        ContentSystemException $exception,
        ?string $languageId,
    ): MappingProblem {
        if ($languageId !== null) {
            $exception = ContentSystemException::inlineMappingFaultInLanguageEntry($exception, $languageId);
        }

        return new MappingProblem($element->id, $propertyKey, $token->path, $exception);
    }

    /**
     * The inline rules for opted-in text: placement, catalogue membership, then the value's shape. A root token
     * without a root source is judged only for its missing prerequisite. An item token is judged against the
     * enclosing repeated slot's item source like an item-scoped mapping, and outside every repeated slot it has none.
     */
    private function inlineFault(
        string $propertyKey,
        InlineMappingToken $token,
        ?string $rootSource,
        ?string $itemSource,
        bool $reportUnboundRootTokens,
    ): ?ContentSystemException {
        $catalogueSource = $token->scope === ConsumerScope::Item ? $itemSource : $rootSource;

        if ($catalogueSource === null && $token->scope === ConsumerScope::Root) {
            if (!$reportUnboundRootTokens) {
                return null;
            }

            return $token->malformed
                ? ContentSystemException::malformedInlineMappingToken($token->path, $propertyKey)
                : ContentSystemException::inlineMappingRequiresRootSource($token->path, $propertyKey);
        }

        if ($token->malformed) {
            return ContentSystemException::malformedInlineMappingToken($token->path, $propertyKey);
        }

        if ($token->insideMarkup) {
            return ContentSystemException::inlineMappingTokenInMarkup($token->path, $propertyKey);
        }

        if ($catalogueSource === null) {
            return ContentSystemException::itemMappingOutsideRepeatedSlot($propertyKey, $token->path);
        }

        $decision = $this->admitInlinePath($token->path, $catalogueSource, $token->scope);

        return $decision instanceof ContentSystemException ? $decision : null;
    }

    private function propertyCandidate(
        string $propertyKey,
        PropertySpecification $property,
        MappingSourceReference $source,
        string $rootSource,
        ConsumerScope $scope,
    ): MappingCandidate|ContentSystemException {
        $sourceName = $source->displayName();
        $candidate = $this->candidateForSource($source, $rootSource, $this->candidateRegistry->forRootSource($rootSource));
        if ($candidate instanceof ContentSystemException) {
            return $scope === ConsumerScope::Item
                ? ContentSystemException::unknownItemMappingPath($sourceName, $rootSource)
                : ContentSystemException::unknownMappingPath($sourceName, $rootSource);
        }

        $declaredType = $property->type()->type();

        if (
            !$this->compatibility->permits($declaredType, $candidate->valueType)
            || !\in_array($candidate->contextType->value, $property->type()->contextTypes(), true)
        ) {
            return ContentSystemException::mappingTypeMismatch(
                $propertyKey,
                \is_array($declaredType) ? implode('|', $declaredType) : $declaredType,
                $candidate->valueType,
            );
        }

        return $candidate;
    }

    /**
     * @param array<string, MappingCandidate> $candidates
     */
    private function candidateForSource(
        MappingSourceReference $source,
        string $rootSource,
        array $candidates,
    ): MappingCandidate|ContentSystemException {
        $candidate = $candidates[$source->displayName()] ?? null;

        return $candidate !== null && $candidate->source->isSameAs($source)
            ? $candidate
            : ContentSystemException::unknownMappingPath($source->displayName(), $rootSource);
    }

    /**
     * @param list<StoredElement> $roots
     *
     * @return list<StoredElement>
     */
    private function flatten(array $roots): array
    {
        $flat = [];

        foreach ($roots as $root) {
            $flat[] = $root;

            foreach ($root->slots as $children) {
                foreach ($this->flatten($children) as $descendant) {
                    $flat[] = $descendant;
                }
            }
        }

        return $flat;
    }
}
