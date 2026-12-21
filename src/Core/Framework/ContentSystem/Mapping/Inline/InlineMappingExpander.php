<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mapping\Inline;

use Shopware\Core\Framework\ContentSystem\Cache\RenderingCacheContext;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingCandidate;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingRuntimeResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\Log\Package;

/**
 * Expands authored `{{map:path}}` tokens in eligible text positions of a forest's `inlineMappable` string properties,
 * producing the forest context delivery and the mint read. Valid tokens inside HTML markup, including attributes and
 * the content of `script`, `style`, `textarea` and `title` elements, stay literal.
 *
 * WHY THIS IS A STORED-TREE REWRITE rather than a step inside `Rendering/RenderedElementFactory`. The factory mints
 * a property from four tiers in a fixed lowest-first order, and provenance is recorded per tier. An inline token
 * lives inside a DeclaredAuthored value and does not change which tier wins — the property is still authored, still
 * beaten by anything above it. Interpolating here keeps that true by construction: the factory receives an ordinary
 * authored string and needs to know nothing about mapping. Threading resolution into the factory instead would mean
 * a fifth concern in the one method whose ordering is, as its own docblock puts it, load-bearing twice.
 *
 * The mint records the expanded text as DeclaredAuthored. The editing surface reads the original stored
 * elements through the codec.
 *
 * Only top-level string properties declared `inlineMappable` are expanded; containers and other unflagged
 * properties remain authored text.
 *
 * A property whose text holds an item token `{{map:item@path}}` admitted against the item source of its element's
 * repeated slot differs per item. {@see expand()} leaves it as authored, and the context delivery expands it once per
 * item through {@see expandForItems()}, root tokens included. An item token that is not admitted, or that sits outside
 * every repeated slot, is unavailable and removed like an unavailable root token.
 *
 * @internal
 */
#[Package('framework')]
final readonly class InlineMappingExpander
{
    public function __construct(
        private StoredMappingInspector $mappingInspector,
        private InlineMappingTokenParser $parser,
        private InlineMappingInterpolator $interpolator,
        private MappingRuntimeResolver $mappingResolver,
        private RepeatedSlotResolver $repeatedSlots,
    ) {
    }

    /**
     * @param list<StoredElement> $forest
     * @param array<string, mixed> $ambient root-ambient values keyed by page-level data requirement key
     * @param array<string, array<string, mixed>> $loaderValues values keyed by element id, then requirement key
     * @param string|null $rootSource the layout's root source, from `RenderingSpecification::$rootSource`
     * @param InlineMappingExpansionBudget $budget the render's one budget, which the per-item expansions consume as well
     *
     * @return list<StoredElement> the same forest when nothing held a token
     */
    public function expand(
        array $forest,
        array $ambient,
        ?string $rootSource,
        RenderingCacheContext $cacheContext,
        array $loaderValues,
        InlineMappingMetadata $inlineMappings,
        InlineMappingExpansionBudget $budget,
    ): array {
        $itemSources = $this->repeatedSlots->itemSources($forest);

        return array_map(
            fn (StoredElement $element): StoredElement => $this->expandElement($element, $ambient, $rootSource, $cacheContext, $loaderValues, $inlineMappings, $budget, $itemSources),
            $forest
        );
    }

    /**
     * The root paths referenced by inline mapping tokens on this element, if its declared string properties opt in.
     * An item token resolves against the current item, never against a page-level requirement, so its path is not
     * among them.
     *
     * @return list<string>
     */
    public function mappingPaths(StoredElement $element, InlineMappingMetadata $inlineMappings): array
    {
        $paths = [];

        foreach ($element->properties() as $key => $value) {
            if (!$value->isString()) {
                continue;
            }

            $propertyKey = (string) $key;
            if (!$this->mappingInspector->isInlineMappable($element->component, $propertyKey)) {
                continue;
            }

            foreach ($inlineMappings->tokensFor($element->id, $propertyKey) as $token) {
                if ($token->scope === ConsumerScope::Root && !$token->insideMarkup && !$token->malformed) {
                    $paths[] = $token->path;
                }
            }
        }

        return $paths;
    }

    /**
     * The item tokens of the element's inline-mappable properties that the item source of its repeated slot admits,
     * for the properties holding at least one. Those properties are expanded per item and nowhere else. A caller
     * expanding many items passes the result on, so an item token is admitted once per stage, never per item.
     *
     * @param string|null $itemSource the item source of the repeated slot enclosing the element, null outside every one
     *
     * @return array<string, array<int, MappingCandidate>> property key => token offset => admitted candidate
     */
    public function admittedItemTokens(
        StoredElement $element,
        ?string $itemSource,
        InlineMappingMetadata $inlineMappings,
        RenderingCacheContext $cacheContext,
    ): array {
        if ($itemSource === null) {
            return [];
        }

        $admitted = [];

        foreach ($element->properties() as $key => $value) {
            $propertyKey = (string) $key;

            if (!$value->isString() || !$this->mappingInspector->isInlineMappable($element->component, $propertyKey)) {
                continue;
            }

            foreach ($inlineMappings->tokensFor($element->id, $propertyKey) as $token) {
                if ($token->scope !== ConsumerScope::Item || $token->malformed || $token->insideMarkup) {
                    continue;
                }

                $candidate = $this->mappingResolver->admitInline($itemSource, $token->path, $cacheContext);
                if ($candidate instanceof MappingCandidate) {
                    $admitted[$propertyKey][$token->offset] = $candidate;
                }
            }
        }

        return $admitted;
    }

    /**
     * Expands the given properties once per item: item tokens resolve against the item through their admitted
     * candidate, root tokens against the root source. A root token does not depend on the item, so it is resolved
     * once per element and only written per item. Every per-item result starts a property allowance in the render's
     * budget and is counted in full, as if it had been expanded on its own.
     *
     * @param array<string, array<int, MappingCandidate>> $admittedItemTokens what {@see admittedItemTokens()} returned for the element, restricted to the properties to expand
     * @param list<mixed> $items
     * @param array<string, mixed> $ambient root-ambient values keyed by page-level data requirement key
     * @param array<string, mixed> $loaderValues resolved values for this element
     *
     * @return list<array<string, string>> per item, in item order: property key => text expanded for that item
     */
    public function expandForItems(
        StoredElement $element,
        array $admittedItemTokens,
        string $itemSource,
        array $items,
        array $ambient,
        ?string $rootSource,
        RenderingCacheContext $cacheContext,
        array $loaderValues,
        InlineMappingMetadata $inlineMappings,
        InlineMappingExpansionBudget $budget,
    ): array {
        if ($admittedItemTokens === [] || $items === []) {
            return array_fill(0, \count($items), []);
        }

        $properties = $element->properties();
        $rootTexts = [];

        $expanded = [];
        foreach ($items as $item) {
            $itemProperties = [];

            foreach ($admittedItemTokens as $propertyKey => $candidates) {
                $budget->beginProperty();
                $itemProperties[$propertyKey] = $this->parser->replaceTokens(
                    $properties[$propertyKey]->asString(),
                    $inlineMappings->tokensFor($element->id, $propertyKey),
                    function (InlineMappingToken $token) use ($element, $candidates, $itemSource, $item, &$rootTexts, $propertyKey, $ambient, $rootSource, $cacheContext, $loaderValues, $budget): string {
                        if ($token->scope === ConsumerScope::Item) {
                            $candidate = $candidates[$token->offset] ?? null;

                            return $candidate === null ? '' : ($this->interpolator->interpolateAdmitted(
                                $candidate,
                                [$itemSource => $item],
                                $itemSource,
                                $element,
                                $cacheContext,
                                $loaderValues,
                                $budget,
                            ) ?? '');
                        }

                        if ($rootSource === null) {
                            return '';
                        }

                        // WHY: Resolved at its first write rather than before the loop, so no provider runs before
                        // the budget has admitted that write.
                        if (!\array_key_exists($token->offset, $rootTexts[$propertyKey] ?? [])) {
                            $rootTexts[$propertyKey][$token->offset] = $this->interpolator->resolveText($token->path, $ambient, $rootSource, $element, $cacheContext, $loaderValues);
                        }

                        $text = $rootTexts[$propertyKey][$token->offset];

                        return $text === null ? '' : $this->interpolator->toReplacementHtml($text, $budget);
                    },
                    $budget,
                );
            }

            $expanded[] = $itemProperties;
        }

        return $expanded;
    }

    /**
     * @param array<string, mixed> $ambient
     * @param array<string, array<string, mixed>> $loaderValues
     * @param array<string, string> $itemSources element id => item source of its enclosing repeated slot
     */
    private function expandElement(
        StoredElement $element,
        array $ambient,
        ?string $rootSource,
        RenderingCacheContext $cacheContext,
        array $loaderValues,
        InlineMappingMetadata $inlineMappings,
        InlineMappingExpansionBudget $budget,
        array $itemSources,
    ): StoredElement {
        $properties = $element->properties();
        $rewritten = $properties;
        $itemExpanded = $this->admittedItemTokens($element, $itemSources[$element->id] ?? null, $inlineMappings, $cacheContext);

        foreach ($properties as $key => $value) {
            if (!$value->isString()) {
                continue;
            }

            $propertyKey = (string) $key;
            $tokens = $inlineMappings->tokensFor($element->id, $propertyKey);

            if (
                $tokens === []
                || isset($itemExpanded[$propertyKey])
                || !$this->mappingInspector->isInlineMappable($element->component, $propertyKey)
            ) {
                continue;
            }

            $rewritten[$key] = StoredValue::ofString($this->expandProperty(
                $element,
                $value->asString(),
                $tokens,
                $ambient,
                $rootSource,
                $cacheContext,
                $loaderValues[$element->id] ?? [],
                $budget,
            ));
        }

        $slots = [];
        foreach ($element->slots as $slotName => $children) {
            $slots[$slotName] = array_map(
                fn (StoredElement $child): StoredElement => $this->expandElement($child, $ambient, $rootSource, $cacheContext, $loaderValues, $inlineMappings, $budget, $itemSources),
                $children
            );
        }

        return $element->withProperties($rewritten)->withSlots($slots);
    }

    /**
     * Expands a property that holds no admitted item token, so every item token in it is removed.
     *
     * @param list<InlineMappingToken> $tokens
     * @param array<string, mixed> $ambient
     * @param array<string, mixed> $loaderValues
     */
    private function expandProperty(
        StoredElement $element,
        string $text,
        array $tokens,
        array $ambient,
        ?string $rootSource,
        RenderingCacheContext $cacheContext,
        array $loaderValues,
        InlineMappingExpansionBudget $budget,
    ): string {
        $budget->beginProperty();

        return $this->parser->replaceTokens(
            $text,
            $tokens,
            fn (InlineMappingToken $token): string => $token->scope === ConsumerScope::Item || $rootSource === null
                ? ''
                : ($this->interpolator->interpolate(
                    $token->path,
                    $ambient,
                    $rootSource,
                    $element,
                    $cacheContext,
                    $loaderValues,
                    $budget,
                ) ?? ''),
            $budget,
        );
    }
}
