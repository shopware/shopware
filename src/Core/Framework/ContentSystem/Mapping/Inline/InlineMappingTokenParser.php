<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mapping\Inline;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextPathResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingCandidate;
use Shopware\Core\Framework\Log\Package;

/**
 * The one definition of the inline mapping token syntax.
 *
 * THIS CLASS MUST STAY THE ONLY PLACE THAT KNOWS THE PATTERN. Three layers read it — the render-time expansion,
 * the write gate, and the diagnose routes — and a second copy is a security defect rather than a style problem: if
 * the gate's notion of a token and the expansion's notion ever diverge, a token the gate never judged reaches
 * {@see ContextPathResolver}, which traverses `Struct::getVars()` unfiltered.
 *
 * Three properties of the pattern are deliberate:
 *
 * - **The `map:` prefix** makes a mapping author-declared rather than inferred. Without it the catalogue would be
 *   the only thing separating a mapping from prose, so any dotted brace expression an author typed would be
 *   claimed — and an unknown one could not then be reported as an error, because it might be prose.
 * - **The `item@` scope marker** right after `map:` makes a token resolve against the current item of the enclosing
 *   repeated slot rather than the layout's root entity, so the scope is authored rather than inferred from the path or
 *   the element's position. `@` is outside the path grammar, so the marker can never be read as part of a valid root
 *   or typed path, and it sits behind the reserved `map:` prefix, so no ordinary placeholder can supply it.
 * - **A mapping marker is captured even when its path is malformed.** The path grammar still requires a member
 *   below its source, even though a typed {@see MappingCandidate} may expose a whole source for field mappings.
 *   Capturing malformed mapping intent lets the write gate diagnose it and the renderer remove it rather than
 *   expose the raw token.
 *
 * The valid path grammar admits neither `<`, `>`, `"` nor `'`. Malformed mapping markers are removed before
 * interpolation, so they cannot carry markup into the output either.
 *
 * @phpstan-type MarkupState array{insideTag: bool, quote: ?string, tagStart: int, rawTextElement: ?string}
 *
 * @internal
 */
#[Package('framework')]
final class InlineMappingTokenParser
{
    public const TOKEN_PREFIX = 'map:';

    public const ITEM_SCOPE_MARKER = 'item@';

    /**
     * Maximum authored text size the parser will scan when it contains a mapping token.
     */
    public const MAX_INPUT_BYTES = 262_144;

    private const TOKEN_PATTERN = '/\{\{\s*map:(?<item>item@)?(?<path>[^{}]*?)\s*\}\}/';

    private const VALID_PATH_PATTERN = '/^(?:[A-Za-z0-9_-]+:[A-Za-z0-9_-]+|[A-Za-z0-9_]+)(?:\.[A-Za-z0-9_\x7f-\xff]+)+$/D';

    /**
     * The raw text elements `script` and `style` and the escapable raw text elements `textarea` and `title`. The HTML
     * parser reads their content as text up to their end tag, never as markup.
     */
    private const RAW_TEXT_ELEMENTS = ['script', 'style', 'textarea', 'title'];

    private const TAG_NAME_CHARACTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-';

    /**
     * Cheap guard so callers can skip a string without running the full match. Every token contains the prefix,
     * so a string without it cannot hold one.
     */
    public function containsToken(string $text): bool
    {
        return str_contains($text, '{{') && str_contains($text, self::TOKEN_PREFIX);
    }

    /**
     * Placeholder names beginning with mapping syntax are reserved, even when the path is malformed.
     * This prefix-only check uses the leading whitespace accepted by TOKEN_PATTERN without parsing text
     * or applying the authored-token input limit to literal properties and loader configuration.
     */
    public static function isReservedPlaceholderKey(string $key): bool
    {
        return str_starts_with(ltrim($key, " \t\n\r\v\f"), self::TOKEN_PREFIX);
    }

    /**
     * Whether a catalogue path can be represented by a valid inline mapping token.
     */
    public static function isValidPath(string $path): bool
    {
        $result = preg_match(self::VALID_PATH_PATTERN, $path);
        if ($result === false) {
            throw ContentSystemException::inlineMappingParsingFailed('validate a path in', preg_last_error_msg());
        }

        return $result === 1;
    }

    /**
     * @return list<InlineMappingToken> in the order they occur
     */
    public function parse(string $text): array
    {
        if (!$this->containsToken($text)) {
            return [];
        }

        if (\strlen($text) > self::MAX_INPUT_BYTES) {
            throw ContentSystemException::inlineMappingInputTooLarge(self::MAX_INPUT_BYTES);
        }

        $tokens = [];
        $cursor = 0;
        $markup = ['insideTag' => false, 'quote' => null, 'tagStart' => 0, 'rawTextElement' => null];

        while (true) {
            $result = preg_match(self::TOKEN_PATTERN, $text, $matches, \PREG_OFFSET_CAPTURE, $cursor);
            if ($result === false) {
                throw ContentSystemException::inlineMappingParsingFailed('scan tokens in', preg_last_error_msg());
            }

            if ($result === 0) {
                break;
            }

            $offset = $matches[0][1];
            $markup = $this->scanMarkupState($text, $cursor, $offset, $markup);
            $path = $matches['path'][0];
            $tokens[] = new InlineMappingToken(
                path: $path,
                match: $matches[0][0],
                offset: $offset,
                insideMarkup: $markup['insideTag'] || $markup['rawTextElement'] !== null,
                malformed: !self::isValidPath($path),
                scope: $matches['item'][1] === -1 ? ConsumerScope::Root : ConsumerScope::Item,
            );
            $cursor = $offset + \strlen($matches[0][0]);
        }

        return $tokens;
    }

    /**
     * Replaces tokens using spans captured before placeholder substitution. The caller owns those spans and must
     * preserve their offsets while rewriting the surrounding literal text. A null resolver result leaves a valid
     * token verbatim; an empty string removes it.
     *
     * @param list<InlineMappingToken> $tokens
     * @param callable(InlineMappingToken): ?string $resolve receives a well-formed token outside markup, answers the replacement or null
     */
    public function replaceTokens(string $text, array $tokens, callable $resolve, InlineMappingExpansionBudget $budget): string
    {
        $result = '';
        $cursor = 0;

        foreach ($tokens as $token) {
            $literalBytes = $token->offset - $cursor;
            $budget->consume($literalBytes);
            $result .= substr($text, $cursor, $literalBytes);

            // Do not invoke another provider once the output allowance has been consumed.
            if (!$token->malformed && !$token->insideMarkup) {
                $budget->assertFits(1);
            }

            $replacement = $token->malformed
                ? ''
                : ($token->insideMarkup ? $token->match : ($resolve($token) ?? $token->match));
            $budget->consume(\strlen($replacement));
            $result .= $replacement;
            $cursor = $token->offset + \strlen($token->match);
        }

        $budget->consume(\strlen($text) - $cursor);

        return $result . substr($text, $cursor);
    }

    /**
     * The canonical spelling of a token, which is what any writer should emit. Authored text may carry inner
     * whitespace and {@see parse()} tolerates it, but nothing needs to produce it.
     *
     * @param ConsumerScope::Root|ConsumerScope::Item $scope
     */
    public function canonicalToken(string $path, ConsumerScope $scope = ConsumerScope::Root): string
    {
        $marker = $scope === ConsumerScope::Item ? self::ITEM_SCOPE_MARKER : '';

        return '{{' . self::TOKEN_PREFIX . $marker . $path . '}}';
    }

    /**
     * Tracks whether parsed spans sit inside markup. A quoted `>` does not close a tag. Tokens in attributes remain
     * literal because a replacement made safe for text content would not make attribute interpolation safe. Tokens in
     * the content of a raw text element remain literal for the same reason, as in a JavaScript string in `script`.
     *
     * @param MarkupState $state
     *
     * @return MarkupState
     */
    private function scanMarkupState(string $text, int $start, int $end, array $state): array
    {
        ['insideTag' => $insideTag, 'quote' => $quote, 'tagStart' => $tagStart, 'rawTextElement' => $rawTextElement] = $state;

        for ($i = $start; $i < $end; ++$i) {
            $character = $text[$i];

            if ($rawTextElement !== null) {
                if ($character === '<' && $this->isEndTagOf($text, $i, $rawTextElement)) {
                    $rawTextElement = null;
                    $insideTag = true;
                    $tagStart = $i;
                }

                continue;
            }

            if (!$insideTag) {
                if ($character === '<') {
                    $insideTag = true;
                    $tagStart = $i;
                }

                continue;
            }

            if ($quote !== null) {
                if ($character === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($character === '"' || $character === '\'') {
                $quote = $character;
            } elseif ($character === '>') {
                $insideTag = false;
                $rawTextElement = $this->rawTextElementOpenedAt($text, $tagStart);
            }
        }

        return ['insideTag' => $insideTag, 'quote' => $quote, 'tagStart' => $tagStart, 'rawTextElement' => $rawTextElement];
    }

    /**
     * The raw text element whose start tag begins at `$tagStart`, or null for any other tag. An end tag has no name
     * here, because its name follows the `/`.
     */
    private function rawTextElementOpenedAt(string $text, int $tagStart): ?string
    {
        $name = strtolower(substr($text, $tagStart + 1, strspn($text, self::TAG_NAME_CHARACTERS, $tagStart + 1)));

        return \in_array($name, self::RAW_TEXT_ELEMENTS, true) ? $name : null;
    }

    /**
     * Whether the end tag of `$element` begins at `$offset`, matched case-insensitively as the HTML parser does.
     */
    private function isEndTagOf(string $text, int $offset, string $element): bool
    {
        $prefix = '</' . $element;
        if (substr_compare($text, $prefix, $offset, \strlen($prefix), true) !== 0) {
            return false;
        }

        $next = $text[$offset + \strlen($prefix)] ?? '>';

        return str_contains(" \t\n\r\f/>", $next);
    }
}
