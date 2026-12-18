<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Scaffolding;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigKeyKind;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigKeySpecification;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Element\DataRequirement\DataRequirement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertyType;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingMetadata;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingToken;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingTokenParser;
use Shopware\Core\Framework\ContentSystem\Output\PartialRenderer;
use Shopware\Core\Framework\ContentSystem\PlaceholderValues;
use Shopware\Core\Framework\ContentSystem\Rendering\ElementLowering;
use Shopware\Core\Framework\ContentSystem\RenderingMode;
use Shopware\Core\Framework\ContentSystem\RenderingSpecification;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Brings a stored forest into the state the rendering steps require, and hands stored forests back. Its
 * steps are ordered and internal: a caller asks for a prepared tree, never for one of the steps.
 *
 * The order is language reduction, then authored-token capture and placeholder resolution, then the
 * virtual-root wrap, then the partial prune, and finally the scaffolding the finishing steps read. The first
 * two run in FULL mode only. The skeleton response carries a tree's structure and its style, never a property
 * value, so collapsing and resolving into values it discards is work no reader can observe.
 *
 * Language reduction is a value-level collapse inside preparation, which is why it is not named a lowering:
 * that role name belongs to the stored-to-rendered model translation, which {@see ElementLowering} runs. The
 * two passes are distinct.
 *
 * @internal
 */
#[Package('framework')]
final class StoredTreePreparer
{
    public function __construct(
        private readonly AbstractContentSystemElementTypeRegistry $typeRegistry,
        private readonly VirtualRootWrapper $virtualRootWrapper,
        private readonly PartialRenderer $partialRenderer,
        private readonly DataLoaderConfigSerializerProvider $configSerializerProvider,
        private readonly DataLoaderProvider $dataLoaderProvider,
        private readonly InlineMappingTokenParser $inlineMappingTokenParser,
    ) {
    }

    /**
     * @param list<StoredElement> $tree
     */
    public function prepare(
        array $tree,
        RenderingSpecification $specification,
        RenderingMode $mode,
        SalesChannelContext $salesChannelContext,
    ): TreePreparationResult {
        $inlineTokens = [];

        // The token parser and placeholder substitution read strings only, and a translatable value is a
        // language map until reduction selects one entry.
        if ($mode === RenderingMode::FULL) {
            $tree = $this->reduceTreeLanguage($tree, $salesChannelContext);
            $tree = $this->resolveTreePlaceholders($tree, $specification, $inlineTokens);
        }

        $virtualRootWrapped = $this->virtualRootWrapper->requiresWrapping($specification, $tree);

        if ($virtualRootWrapped) {
            $tree = [$this->virtualRootWrapper->wrap($tree, $specification)];
        }

        $prePruneForest = $tree;
        $inlineMappings = new InlineMappingMetadata($inlineTokens);

        $extractTargetId = $this->extractTargetId($specification);
        $tree = $this->pruneToTarget($tree, $extractTargetId, $inlineMappings);

        return new TreePreparationResult(
            $tree,
            $prePruneForest,
            $this->deriveScaffolding($tree, $extractTargetId, $virtualRootWrapped),
            $inlineMappings,
        );
    }

    /**
     * @param list<StoredElement> $tree
     *
     * @return list<StoredElement>
     */
    private function reduceTreeLanguage(array $tree, SalesChannelContext $salesChannelContext): array
    {
        return array_map(
            fn (StoredElement $element): StoredElement => $this->reduceLanguage($element, $salesChannelContext),
            $tree
        );
    }

    /**
     * Collapses one element's translatable properties to the request language and recurses into its slot
     * children. Each element is judged by its own component, so an unregistered parent still has its
     * registered children reduced.
     */
    private function reduceLanguage(StoredElement $element, SalesChannelContext $salesChannelContext): StoredElement
    {
        $slots = [];
        foreach ($element->slots as $slotName => $children) {
            $slots[$slotName] = array_map(
                fn (StoredElement $child): StoredElement => $this->reduceLanguage($child, $salesChannelContext),
                $children
            );
        }

        return $element
            ->withProperties($this->reduceProperties($element, $salesChannelContext))
            ->withSlots($slots);
    }

    /**
     * A component no type declares keeps every value it carries: nothing says which of its keys are
     * translatable, so collapsing one would be a guess.
     *
     * @return array<string, StoredValue>
     */
    private function reduceProperties(StoredElement $element, SalesChannelContext $salesChannelContext): array
    {
        if (!$this->typeRegistry->has($element->component)) {
            return $element->properties();
        }

        $declared = $this->typeRegistry->get($element->component)->properties();
        $chain = $salesChannelContext->getLanguageIdChain();
        $properties = [];

        foreach ($element->properties() as $key => $value) {
            $type = isset($declared[$key]) ? $declared[$key]->type() : null;

            if ($type === null || !$type->translatable()) {
                $properties[$key] = $value;

                continue;
            }

            $selected = $this->selectTranslation($element->id, $key, $type, $value, $chain);

            if ($selected !== null) {
                $properties[$key] = $selected;
            }
        }

        return $properties;
    }

    /**
     * The value of the first chain entry the map carries, verbatim. A key outside the chain is never
     * selected, so a dangling language id cannot reach serving. A map carrying no chain entry yields null,
     * and the caller leaves the key out, so the property serves as absent.
     *
     * Anything but a map variant, and a selected entry that does not match the declared primitive, is an
     * internal fault: every client-supplied path rejects both on a translatable property before a render can
     * reach one.
     *
     * @param non-empty-list<string> $languageIdChain
     */
    private function selectTranslation(string $elementId, string $key, PropertyType $type, StoredValue $value, array $languageIdChain): ?StoredValue
    {
        if (!$value->isMap()) {
            $raw = $value->jsonSerialize();

            throw ContentSystemException::translationShapeInvalid(
                $elementId,
                $key,
                $type->describe(),
                \is_array($raw) ? 'list' : get_debug_type($raw)
            );
        }

        $map = $value->asMap();

        foreach ($languageIdChain as $languageId) {
            if (!\array_key_exists($languageId, $map)) {
                continue;
            }

            $selected = $map[$languageId];

            // The map shape alone does not make every downstream stage see a plain value of the declared
            // primitive: the entry is what is served, so an entry of another shape is the same internal fault
            // as a non-map value.
            if (!$type->admitsMapEntry($selected)) {
                throw ContentSystemException::translationShapeInvalid(
                    $elementId,
                    $key,
                    $type->describe(),
                    'a map whose selected entry is ' . get_debug_type($selected->jsonSerialize())
                );
            }

            return $selected;
        }

        return null;
    }

    /**
     * @param list<StoredElement> $tree
     * @param array<string, array<string, list<InlineMappingToken>>> $inlineTokens
     *
     * @return list<StoredElement>
     */
    private function resolveTreePlaceholders(array $tree, RenderingSpecification $specification, array &$inlineTokens): array
    {
        $prepared = [];
        foreach ($tree as $element) {
            $prepared[] = $this->resolvePlaceholders($element, $specification->placeholderValues, $inlineTokens);
        }

        return $prepared;
    }

    /**
     * The id a partial render extracts, or null when the request addresses the whole layout.
     */
    private function extractTargetId(RenderingSpecification $specification): ?string
    {
        $targetElementId = $specification->targetElementId;

        if ($targetElementId === null || $targetElementId === '') {
            return null;
        }

        return $targetElementId;
    }

    /**
     * Prunes the layout tree to the target element and its dependencies when the `elementId` parameter is present.
     *
     * Pre-hydration tree pruning keeps context-dependent ancestors to preserve data flow; the pipeline's
     * partial extract removes those ancestors after hydration.
     *
     * It runs on the stored forest, before the lowering, so the discarded subtrees never reach the render
     * model at all.
     *
     * @param list<StoredElement> $elements
     *
     * @return list<StoredElement>
     */
    private function pruneToTarget(array $elements, ?string $extractTargetId, InlineMappingMetadata $inlineMappings): array
    {
        if ($extractTargetId === null) {
            return $elements;
        }

        return $this->partialRenderer->pruneToTarget($elements, $extractTargetId, $inlineMappings);
    }

    /**
     * Records what the finishing steps need to know about the tree these steps produced.
     *
     * `virtualRootSurvivedPrune` is read off the post-prune forest, because the wrap decision alone
     * does not answer whether the virtual root is still there: a partial render addressed at an
     * element that needs no page-level context prunes it away. Element ids are unique across roots,
     * so pruning leaves at most one surviving root whenever a target is set and the first root
     * decides. `$extractTargetId` is passed in already normalised — the prune ran on it.
     *
     * @param list<StoredElement> $elements
     */
    private function deriveScaffolding(array $elements, ?string $extractTargetId, bool $virtualRootWrapped): RenderScaffolding
    {
        $virtualRootSurvivedPrune = $virtualRootWrapped
            && $elements !== []
            && $this->virtualRootWrapper->isVirtualRoot($elements[0]);

        return new RenderScaffolding($virtualRootSurvivedPrune, $extractTargetId);
    }

    /**
     * Rewrites the string values of an element's own property map and the string values of the Literal-kind
     * config keys of its data requirements, then recurses into its slot children.
     *
     * A list or map property value is handed on untouched, string leaves inside it included: a placeholder is
     * a property of the authored value, and reaching into a container would resolve tokens the authoring
     * surface never offered to resolve.
     *
     * A property value that is entirely one unresolved `{{token}}` stays verbatim, like any other unresolved
     * token. A Literal config value of that shape is removed before the config is decoded instead: an optional
     * key then decodes as absent (its declared default, or null when it declares none), and a required key
     * fails in the loader config serializer's decode. A lone `{{map:...}}` is mapping syntax, not a
     * placeholder, so it is neither substituted nor removed.
     *
     * @param array<string, array<string, list<InlineMappingToken>>> $inlineTokens
     */
    private function resolvePlaceholders(StoredElement $element, PlaceholderValues $values, array &$inlineTokens): StoredElement
    {
        $declaredProperties = null;
        $properties = [];
        foreach ($element->properties() as $key => $value) {
            if ($value->isString()) {
                $declaredProperties ??= $this->typeRegistry->has($element->component)
                    ? $this->typeRegistry->get($element->component)->properties()
                    : [];
                $authored = $value->asString();
                $tokens = ($declaredProperties[(string) $key] ?? null)?->inlineMappable()
                    ? $this->inlineMappingTokenParser->parse($authored)
                    : [];
                [$substituted, $adjustedTokens] = $this->substituteAuthoredText($authored, $values, $tokens);
                if ($adjustedTokens !== []) {
                    $inlineTokens[$element->id][(string) $key] = $adjustedTokens;
                }

                $value = StoredValue::ofString($substituted);
            }

            $properties[$key] = $value;
        }

        $dataRequirements = [];
        foreach ($element->dataRequirements as $key => $requirement) {
            $dataRequirements[$key] = $this->resolveRequirementPlaceholders($requirement, $values);
        }

        $slots = [];
        foreach ($element->slots as $slotName => $children) {
            $slots[$slotName] = [];
            foreach ($children as $child) {
                $slots[$slotName][] = $this->resolvePlaceholders($child, $values, $inlineTokens);
            }
        }

        return $element->withProperties($properties)->withDataRequirements($dataRequirements)->withSlots($slots);
    }

    private function resolveRequirementPlaceholders(DataRequirement $requirement, PlaceholderValues $values): DataRequirement
    {
        $literalKeys = $this->literalConfigKeys($requirement->source);

        if ($literalKeys === []) {
            return $requirement;
        }

        $config = $this->configSerializerProvider->encode($requirement->source, $requirement->config);
        $changed = false;
        foreach ($config as $key => $value) {
            if (!\in_array($key, $literalKeys, true) || !\is_string($value)) {
                continue;
            }

            if ($this->isLoneUnresolvedToken($value, $values)) {
                unset($config[$key]);
                $changed = true;

                continue;
            }

            $newValue = $this->substitute($value, $values);

            if ($newValue === $value) {
                continue;
            }

            $config[$key] = $newValue;
            $changed = true;
        }

        if (!$changed) {
            return $requirement;
        }

        $newConfig = $this->configSerializerProvider->decode($requirement->source, $config);

        return new DataRequirement($requirement->key, $requirement->source, $newConfig);
    }

    /**
     * @return list<string>
     */
    private function literalConfigKeys(string $source): array
    {
        $specification = $this->dataLoaderProvider->get($source)->configSpecification();

        return array_map(
            static fn (ConfigKeySpecification $key): string => $key->name,
            $specification->keysOfKind(ConfigKeyKind::Literal)
        );
    }

    /**
     * One pass over the declared keys, no recursion into what a substitution produced: a declared value that
     * itself reads as a `{{token}}` is inserted verbatim. An unresolved token stays verbatim. A key beginning
     * with mapping syntax is never replaced, so a request value cannot overwrite a `{{map:...}}` token, even in
     * a property that bypasses the mapping parser.
     */
    private function substitute(string $input, PlaceholderValues $values): string
    {
        $replacements = [];
        foreach ($values->all() as $key => $value) {
            if (InlineMappingTokenParser::isReservedPlaceholderKey((string) $key)) {
                continue;
            }

            $replacements['{{' . $key . '}}'] = (string) $value;
        }

        return strtr($input, $replacements);
    }

    /**
     * Substitutes the text around the authored tokens and records each token at its offset in the result.
     * Tokens supplied by placeholder values are never added to this metadata.
     *
     * @param list<InlineMappingToken> $tokens
     *
     * @return array{string, list<InlineMappingToken>}
     */
    private function substituteAuthoredText(string $input, PlaceholderValues $values, array $tokens): array
    {
        if ($tokens === []) {
            return [$this->substitute($input, $values), []];
        }

        $rewritten = '';
        $cursor = 0;
        $adjustedTokens = [];

        foreach ($tokens as $token) {
            $rewritten .= $this->substitute(substr($input, $cursor, $token->offset - $cursor), $values);
            $adjustedTokens[] = new InlineMappingToken(
                $token->path,
                $token->match,
                \strlen($rewritten),
                $token->insideMarkup,
                $token->malformed,
                $token->scope,
            );
            $rewritten .= $token->match;
            $cursor = $token->offset + \strlen($token->match);
        }

        $rewritten .= $this->substitute(substr($input, $cursor), $values);

        return [$rewritten, $adjustedTokens];
    }

    /**
     * Whether the input is entirely one ordinary `{{token}}` whose key carries no value. Judged on the input,
     * never on a substitution output: a declared value that is itself a token is a resolved value. A reserved
     * mapping key is never a placeholder, so it never counts as unresolved.
     */
    private function isLoneUnresolvedToken(string $input, PlaceholderValues $values): bool
    {
        return preg_match('/^\{\{([^{}]+)\}\}$/D', $input, $match) === 1
            && !InlineMappingTokenParser::isReservedPlaceholderKey($match[1])
            && !\array_key_exists($match[1], $values->all());
    }
}
