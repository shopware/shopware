<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Framework\DataAbstractionLayer;

use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\Filter\AbstractTokenFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\Tokenizer;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\TokenizerInterface;
use Shopware\Core\Framework\Log\Package;

/**
 * Tokenizer used by the Elasticsearch search path.
 *
 * Unlike {@see Tokenizer}, this implementation does
 * not strip non-alphanumeric characters or honour `shopware.search.preserved_chars`. Separator handling
 * (commas, slashes, hyphens, periods, letter↔digit boundaries) is the responsibility of the
 * Elasticsearch analyzer chain — `word_delimiter_graph`, `sw_whitespace_analyzer` and friends — so
 * preserving the term verbatim and letting the analyzer split it produces strictly better matches
 * for technical strings like `5,5`, `M8x20` or `HSS-G`.
 *
 * Only brackets at the start or end of a token (e.g. `(cap`) are stripped, as no analyzer would match the word by prefix otherwise.
 *
 * Tokens that contain no letters or digits at all (e.g. `&%$`, `---`) are still rejected here so a
 * pure-punctuation request does not reach Elasticsearch.
 */
#[Package('framework')]
final class ElasticsearchTokenizer implements TokenizerInterface
{
    private const PUNCTUATION = ';:!?*"\'“”„‘’‚«»‹›…，、。！？：；（）()\[\]{}<>\\\\';

    /**
     * Inch marks after a number stay, e.g. `24"`, `15,6''`, `3/4"` or `½"`.
     */
    private const NUMBER_WITH_INCH_MARKS = '(?<!\S)[\d\p{No}.,\/]*[\d\p{No}]["\'“”‘’]+';

    /**
     * A dot or comma before a digit stays, e.g. `.5`.
     */
    private const LEADING_PUNCTUATION = '(?<!\S)(?:[' . self::PUNCTUATION . ']|[.,](?!\d))+';

    /**
     * Punctuation after a lone digit stays, e.g. `2.` in `2. Generation`.
     */
    private const TRAILING_PUNCTUATION = '(?<!(?<!\S)\d)[.,' . self::PUNCTUATION . ']++(?:(?!\S)|(*SKIP)(*FAIL))';

    /**
     * Sentence punctuation, quotes, `*`, brackets and backslashes at the start or end of a word, e.g. `g6,`, `„g6“` or `(oled)`.
     * Symbols such as `€`, `%` or `#` stay, because the index keeps them as part of the word.
     */
    private const WORD_EDGE_PUNCTUATION = '/' . self::NUMBER_WITH_INCH_MARKS . '(*SKIP)(*FAIL)'
        . '|' . self::LEADING_PUNCTUATION
        . '|' . self::TRAILING_PUNCTUATION . '/u';

    public static function stripPunctuationAroundWords(string $term): string
    {
        return preg_replace(self::WORD_EDGE_PUNCTUATION, '', $term) ?? $term;
    }

    /**
     * @return list<string>
     */
    public function tokenize(string $string, ?int $tokenMinimumLength = null): array
    {
        $tokenMinimumLength ??= AbstractTokenFilter::DEFAULT_MIN_SEARCH_TERM_LENGTH;

        $tokens = preg_split('/\s+/u', mb_strtolower($string), -1, \PREG_SPLIT_NO_EMPTY) ?: [];

        // Only strips brackets at the start or end of each word, e.g. `(cap` -> `cap`
        $tokens = array_map(
            static fn (string $token): string => preg_replace('/^[()\[\]{}<>\\\\]+|[()\[\]{}<>\\\\]+$/uD', '', $token) ?? $token,
            $tokens,
        );

        $tokens = array_filter(
            $tokens,
            static fn (string $token): bool => mb_strlen($token) >= $tokenMinimumLength
                && preg_match('/[\p{L}\p{N}]/u', $token) === 1,
        );

        return array_values(array_unique($tokens));
    }
}
