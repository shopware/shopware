<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mapping\Inline;

use Shopware\Core\Framework\ContentSystem\Cache\RenderingCacheContext;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertyType;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingCandidate;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingRejection;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingRuntimeResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceResolution;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceResolutionContext;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\HtmlSanitizer;

/**
 * Resolves one `{{map:path}}` token against its catalogued source and renders it for rich text.
 *
 * Every admitted candidate resolves through the provider that offered it, using the same route as whole-field mapping.
 *
 * An unresolved result is distinct from text:
 *
 * - **Unavailable path or value** — answers null, so the render caller removes only the token and retains
 *   surrounding authored text.
 * - **Resolved value** — answers sanitized HTML, including an empty string when that is the actual value.
 *
 * An `inlineMappable` property is rich text, so a value is inserted as HTML: the configured sanitizer keeps allowed
 * formatting and removes everything else, as `sw_sanitize` does by default. A mapped value therefore adds no
 * unfiltered markup, also for a client rendering the property without a sanitizer. With the sanitizer disabled, a
 * value is escaped and stays literal text instead. See the Rich-text rendering section of `Mapping/README.md`.
 *
 * The live catalogue lookup is the render-time access boundary. A withdrawn path returns null even when an older
 * stored layout still contains its token; the write gate and diagnostics separately report authoring faults.
 *
 * @internal
 */
#[Package('framework')]
final class InlineMappingInterpolator
{
    /**
     * The value types interpolation can write into text. A `Struct` or a `Collection` has no faithful text form, so
     * a candidate advertising one is refused by the gate and treated as unavailable here.
     *
     * PUBLIC because `Mapping\StoredMappingInspector` reads it to decide what to admit. One definition, so the set
     * the gate accepts is by construction the set this class can render — two copies could drift apart.
     *
     * A DATE is excluded on purpose, even though it is one cast away from a string. Rendering one in prose needs the
     * locale and timezone formatting to read as anything but machine output. A provider wanting to expose an
     * inline date must format it and advertise `string`.
     */
    public const STRINGIFIABLE_TYPES = PropertyType::PRIMITIVE_TYPES;

    public function __construct(
        private readonly MappingRuntimeResolver $mappingResolver,
        private readonly HtmlSanitizer $htmlSanitizer,
    ) {
    }

    /**
     * @param array<string, mixed> $ambient root-ambient values keyed by page-level data requirement key
     * @param array<string, mixed> $loaderValues resolved values for this element
     *
     * @return string|null the replacement HTML (escaped text when the sanitizer is disabled), or null when the value
     *                     is unavailable
     */
    public function interpolate(
        string $path,
        array $ambient,
        string $rootSource,
        StoredElement $element,
        RenderingCacheContext $cacheContext,
        array $loaderValues,
        InlineMappingExpansionBudget $budget,
    ): ?string {
        $text = $this->resolveText($path, $ambient, $rootSource, $element, $cacheContext, $loaderValues);

        return $text === null ? null : $this->toReplacementHtml($text, $budget);
    }

    /**
     * The value of a token as raw text, before sanitizing or escaping, without consuming any budget. A caller that writes the same value
     * more than once resolves it here once and passes it through {@see toReplacementHtml()} for every write.
     *
     * @param array<string, mixed> $ambient root-ambient values keyed by page-level data requirement key
     * @param array<string, mixed> $loaderValues resolved values for this element
     *
     * @return string|null the raw text, or null when the value is unavailable
     */
    public function resolveText(
        string $path,
        array $ambient,
        string $rootSource,
        StoredElement $element,
        RenderingCacheContext $cacheContext,
        array $loaderValues,
    ): ?string {
        return $this->stringifyResolution($this->mappingResolver->resolveInline(
            $rootSource,
            $path,
            new MappingSourceResolutionContext($element, $ambient, $loaderValues, $cacheContext),
        ));
    }

    /**
     * Like {@see interpolate()}, for a candidate {@see MappingRuntimeResolver::admitInline()} already admitted, so a
     * caller resolving one token against many values admits it once.
     *
     * @param array<string, mixed> $ambient the values the candidate's source resolves against
     * @param array<string, mixed> $loaderValues resolved values for this element
     *
     * @return string|null the replacement text, or null when the value is unavailable
     */
    public function interpolateAdmitted(
        MappingCandidate $candidate,
        array $ambient,
        string $rootSource,
        StoredElement $element,
        RenderingCacheContext $cacheContext,
        array $loaderValues,
        InlineMappingExpansionBudget $budget,
    ): ?string {
        $text = $this->stringifyResolution($this->mappingResolver->resolveAdmittedProperty(
            $rootSource,
            $candidate,
            $candidate->source,
            new MappingSourceResolutionContext($element, $ambient, $loaderValues, $cacheContext),
        ));

        return $text === null ? null : $this->toReplacementHtml($text, $budget);
    }

    /**
     * Turns a resolved text into the replacement HTML for one write, checking it against the current allowances
     * first: sanitized, or escaped when the sanitizer is disabled.
     *
     * @throws ContentSystemException when the text or its HTML form exceeds an allowance
     */
    public function toReplacementHtml(string $text, InlineMappingExpansionBudget $budget): string
    {
        // Reject a large source before sanitizing or escaping, because both do work in proportion to its size.
        // This bounds the source size: a source larger than the remaining allowance is rejected even when sanitizing
        // would shrink it. The result is checked too: escaping can grow a value up to six times, and sanitizing adds
        // entities and closing tags.
        $budget->assertFits(\strlen($text));
        $html = $this->toHtml($text);
        $budget->assertFits(\strlen($html));

        // The caller charges the replacement. Sanitizing can shrink a value, so the source bytes the replacement does
        // not cover are charged here: a render sanitizes no more than its allowance, however often tokens repeat a
        // large source.
        $budget->consume(max(0, \strlen($text) - \strlen($html)));

        return $html;
    }

    private function toHtml(string $text): string
    {
        // A disabled sanitizer returns its input unchanged, and a mapped value must not become unfiltered markup
        if (!$this->htmlSanitizer->isEnabled()) {
            return htmlspecialchars($text, \ENT_QUOTES, 'UTF-8');
        }

        return $this->htmlSanitizer->sanitize($text);
    }

    private function stringifyResolution(MappingSourceResolution|MappingRejection $resolved): ?string
    {
        if ($resolved instanceof MappingRejection || $resolved->isNoValue()) {
            return null;
        }

        return $this->stringify($resolved->value);
    }

    /**
     * Runtime admission already rejects incompatible non-null values. A resolved null reaches this method
     * but has no text representation, so it makes the token unavailable.
     *
     * True renders as `1`, matching PHP's string cast. False deliberately renders as `0` rather than an empty string.
     */
    private function stringify(mixed $value): ?string
    {
        if (\is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (\is_scalar($value)) {
            return (string) $value;
        }

        return null;
    }
}
