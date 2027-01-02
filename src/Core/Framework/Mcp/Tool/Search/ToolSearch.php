<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool\Search;

use Mcp\Schema\Tool;
use Shopware\Core\Framework\Log\Package;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * Ranks tools by how well their name, title, description and parameter names match the words of a query.
 * Words match whole, in their singular form: "count" does not match "account", and "orders" matches "order".
 * In a description or parameter name, a verb also matches its past or progressive form: "cancel" matches "cancelled".
 * A word scores once, where it matches best:
 *
 * 1. A word of the tool name.
 * 2. A word of the title or of the first sentence of the description. Tool descriptions lead with the requests
 *    they serve, while later sentences point to other tools ("for counts, use ... instead"), which must not count
 *    as much.
 * 3. A word of a parameter name.
 * 4. A word of the rest of the description.
 *
 * An entity the query names, such as "products" or "shipping methods", matches a tool that takes any entity as a
 * parameter, see {@see ToolSearchEntities}. It does not add to the score of such a tool: the other words of the
 * query, such as "count" or "delete", decide which of these tools fits. A field of that entity, such as "price" in
 * "average price of a product", matches such a tool the same way, when the word matches nothing else. A query of
 * only an entity and its fields, such as "sales channel maintenance", names no operation; it reads as "search", so
 * the entity search finds the record.
 *
 * Filler words such as "the", "a" or "of" are ignored, and so are the words of a date range such as "last month".
 * "How many" and "number of" read as "count". An everyday verb such as "remove" also matches as the verb the tools
 * use for it, such as "delete", and scores where either matches best. On an equal score, the tool that matches more
 * words of the query comes first, then the read-only tools, then the tools by name, so the ranking does not depend on
 * the order the tools are registered in.
 *
 * A tool must match more than half of the words of a query of up to five words, and at least two words of a longer
 * one. One word in common, such as "mode" of "maintenance mode status", is a chance hit, and no result serves the
 * caller better than a wrong one.
 */
#[Package('framework')]
class ToolSearch
{
    private const DEFAULT_MAX_RESULTS = 3;
    private const MIN_SCORE = 1.0;

    /**
     * Up to this many words, not counting filler words, a tool must match more than half of a query.
     */
    private const SHORT_QUERY_WORDS = 5;

    private const NAME_WORD = 3.0;
    private const NAME_WORD_PARTIAL = 1.5;
    private const LEAD_WORD = 2.0;
    private const PARAMETER_WORD = 1.0;
    private const DESCRIPTION_WORD = 0.75;

    private const ALL_WORDS = 2.0;
    private const ALL_WORDS_IN_NAME = 3.0;
    private const NAME_IS_QUERY = 1.0;
    private const QUERY_IN_NAME = 5.0;
    private const NAME_STARTS_WITH_QUERY = 1.5;
    private const NAME_EQUALS_QUERY_WORDS = 2.5;
    private const QUERY_IN_DESCRIPTION = 2.0;
    private const QUERY_IN_PARAMETER = 1.0;
    private const UNMATCHED_NAME_WORD = 0.3;

    /**
     * The verb a query of only an entity and its fields, such as "sales channel maintenance", is read with.
     */
    private const IMPLIED_VERB = 'search';

    /**
     * The most words an entity name of a query may have. The longest of Core, `media_folder_configuration_media_thumbnail_size`,
     * has six. The bound keeps the entity recognition of a long query linear in its length.
     */
    private const MAX_ENTITY_NAME_WORDS = 8;

    /**
     * Filler words, and the words of a date range such as "last month" or "today": a tool takes the range as a
     * parameter, but is not described by it.
     */
    private const STOP_WORDS = [
        'a', 'all', 'an', 'and', 'any', 'are', 'be', 'been', 'by', 'can', 'day', 'did', 'do', 'does', 'for', 'from', 'had',
        'has', 'have', 'how', 'i', 'in', 'is', 'it', 'me', 'month', 'my', 'of', 'on', 'or', 'our', 'please', 'some',
        'that', 'the', 'their', 'there', 'these', 'this', 'to', 'today', 'tomorrow', 'was', 'we', 'week', 'were', 'what',
        'which', 'with', 'year', 'yesterday', 'you', 'your',
    ];

    private const PHRASES = [
        'how many' => 'count',
        'number of' => 'count',
        // "last" of "last month", but not of "last name"
        '(last|next|current) (day|week|month|quarter|year)s?' => '',
    ];

    /**
     * Everyday verbs of a request => the verbs the tools use for it. "show" is "search" for the Admin API tools and
     * "get" for the Store API ones, such as `get_cart`. Each entry fixes a query of the evals' tool-search corpus or of
     * the Store API evals; add one only when it fixes a query there without making another one miss.
     *
     * @var array<string, list<string>>
     */
    private const VERB_SYNONYMS = [
        'activate' => ['update'],
        'add' => ['create'],
        'deactivate' => ['update'],
        'disable' => ['update'],
        'enable' => ['update'],
        'fetch' => ['read'],
        'find' => ['search'],
        'get' => ['read'],
        'new' => ['create'],
        'remove' => ['delete'],
        'rename' => ['update'],
        'show' => ['search', 'get'],
        'switch' => ['update'],
    ];

    /**
     * @param list<Tool> $tools
     *
     * @return list<ToolSearchResult>
     */
    public function search(array $tools, string $query, int $maxResults = self::DEFAULT_MAX_RESULTS, ?ToolSearchEntities $entities = null): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $maxResults = max(1, $maxResults);
        $queryLower = mb_strtolower($query);
        [$words, $writtenWords, $runEnds] = $this->queryWords($queryLower);
        $queryEntities = $entities === null ? [] : $this->recognizeEntities($words, $writtenWords, $runEnds, $entities);
        $queryFields = $entities === null ? [] : $this->recognizeFields($words, $runEnds, $queryEntities, $entities);

        $ranked = [];
        foreach ($tools as $tool) {
            [$score, $matchedIn, $entity, $matchedWords] = $this->scoreTool($tool, $queryLower, $words, $queryEntities, $queryFields, $entities);
            if ($score <= self::MIN_SCORE) {
                continue;
            }

            $ranked[] = [new ToolSearchResult($tool, $score, $matchedIn, $entity), $matchedWords];
        }

        // On an equal score, the tool that matches more words of the query fits it better: "find orders of a customer"
        // finds the entity search, which matches all three words, before a tool that matches "search" and "customer".
        // A query that names no operation, such as "taxes", finds the tools that only read before those that write.
        // The name decides the rest, so the ranking does not depend on the order the tools are registered in.
        usort($ranked, static fn (array $a, array $b): int => [$b[0]->score, $b[1], $b[0]->tool->annotations?->readOnlyHint === true, $a[0]->tool->name]
            <=> [$a[0]->score, $a[1], $a[0]->tool->annotations?->readOnlyHint === true, $b[0]->tool->name]);

        return array_map(static fn (array $entry): ToolSearchResult => $entry[0], \array_slice($ranked, 0, $maxResults));
    }

    /**
     * @param list<string> $words
     * @param array<int, string> $queryEntities word position => entity name
     * @param array<int, string> $queryFields word position => name of the entity the word is a field of
     *
     * @return array{float, list<string>, ?string, int} the score, where it matched, the entity, and how many words of the query matched
     */
    private function scoreTool(Tool $tool, string $queryLower, array $words, array $queryEntities, array $queryFields, ?ToolSearchEntities $entities): array
    {
        // A query of only filler words and numbers, such as "the", names nothing a tool could match. Without this, the
        // whole-query checks below would match it as a raw substring, "the" in "shopware-theme-config".
        if ($words === []) {
            return [0.0, [], null, 0];
        }

        $nameLower = mb_strtolower($tool->name);
        $nameWords = $this->words($tool->name, splitCamelCase: true);
        $description = $tool->description ?? '';
        $descriptionLower = mb_strtolower($description);
        [$lead, $rest] = $this->splitLead($description);
        $leadWords = array_flip([...$this->words($tool->title ?? ''), ...$this->words($lead)]);
        $restWords = array_flip($this->words($rest));
        $propertyNames = $this->inputPropertyNames($tool->inputSchema);
        $propertyWords = array_flip($this->words(implode(' ', $propertyNames), splitCamelCase: true));

        $score = 0.0;
        $matches = [];
        $matchedWords = 0;
        $scoredWords = 0;
        $matchedNameWords = [];
        $entity = null;

        foreach ($words as $position => $word) {
            $wordEntity = $queryEntities[$position] ?? null;
            if ($wordEntity !== null && $entities?->allows($tool->name, $wordEntity)) {
                // The tool runs on any entity, so the entity matches but does not rank it: the other words decide
                // which of the generic entity tools fits.
                $entity ??= $wordEntity;
                $matches[] = 'entity';
                ++$matchedWords;

                continue;
            }

            [$wordScore, $match, $wordNameMatches] = $this->scoreWord($word, $nameWords, $leadWords, $propertyWords, $restWords);
            array_push($matchedNameWords, ...$wordNameMatches);

            if ($match === null) {
                // A field of the entity, such as "price" of a product, matches the tool that runs on the entity, but
                // does not rank it either.
                $fieldEntity = $queryFields[$position] ?? null;
                if ($fieldEntity !== null && $entities?->allows($tool->name, $fieldEntity)) {
                    $matches[] = 'field';
                    ++$matchedWords;
                }

                continue;
            }

            $score += $wordScore;
            $matches[] = $match;
            ++$matchedWords;
            ++$scoredWords;
        }

        // A query of only an entity and its fields, such as "sales channel maintenance", names no operation. It asks
        // for the record, so it matches as if it said "search": the verb ranks the tools that run on the entity.
        if ($scoredWords === 0 && $matchedWords === \count($words) && \in_array('field', $matches, true)) {
            [$impliedScore, $impliedMatch] = $this->scoreWord(self::IMPLIED_VERB, $nameWords, $leadWords, $propertyWords, $restWords);
            if ($impliedMatch !== null) {
                $score += $impliedScore;
                $matches[] = $impliedMatch;
                ++$scoredWords;
            }
        }

        // A tool that matches only some of the words, such as "mode" of "maintenance mode status", is a chance hit.
        // An empty result sends the caller to the toolsets list instead, which serves it better than a wrong tool.
        // A short query names one request, so the right tool matches most of its words. Of a longer query, a share of
        // the words says little: agents write long, keyword-heavy queries such as "retrieve get order details by order
        // id Store API order detail", and the right tool matches several of their words but rarely more than half.
        // There, two words in common are enough.
        $requiredWords = \count($words) <= self::SHORT_QUERY_WORDS ? intdiv(\count($words), 2) + 1 : 2;
        if (\count($words) > 1 && $matchedWords < $requiredWords) {
            return [0.0, [], null, 0];
        }

        // An entity alone, such as "shipping methods", says nothing about which tool to run on it.
        if (\count($words) > 1 && $scoredWords > 0 && $matchedWords === \count($words)) {
            $score += self::ALL_WORDS;
        }

        if (\count(array_unique($matchedNameWords)) >= \count(array_unique($words))) {
            $score += self::ALL_WORDS_IN_NAME;
            if (\count($nameWords) === \count($words)) {
                $score += self::NAME_IS_QUERY;
            }
        }

        // A shorter name that matches as well is the more specific tool. The first word of a name is its vendor
        // prefix, such as "shopware", and does not make a name less specific.
        if ($matchedNameWords !== []) {
            $unmatched = \count(array_diff(\array_slice($nameWords, 1), $matchedNameWords));
            $score -= $unmatched * self::UNMATCHED_NAME_WORD;
        }

        $score += $this->scoreWholeQuery($nameLower, $descriptionLower, $propertyNames, $queryLower, $words, $matches);

        return [$score, array_values(array_unique($matches)), $entity, $matchedWords];
    }

    /**
     * The best score of a word of the query on a tool, in its own form or as the verb the tools use for it.
     *
     * @param list<string> $nameWords
     * @param array<string, int> $leadWords
     * @param array<string, int> $propertyWords
     * @param array<string, int> $restWords
     *
     * @return array{float, ?string, list<string>} the score, where it matched, and the words of the name it matched
     */
    private function scoreWord(string $word, array $nameWords, array $leadWords, array $propertyWords, array $restWords): array
    {
        [$wordScore, $match, $wordNameMatches] = [0.0, null, []];
        // A verb also matches as the verb the tools use for it: "remove" as "delete".
        foreach (array_unique([$word, ...self::VERB_SYNONYMS[$word] ?? []]) as $form) {
            $formNameMatches = [];
            [$formScore, $formMatch] = $this->scoreNameWord($form, $nameWords, $formNameMatches);

            foreach ([
                [$leadWords, self::LEAD_WORD, 'description:token'],
                [$propertyWords, self::PARAMETER_WORD, 'parameter:token'],
                [$restWords, self::DESCRIPTION_WORD, 'description:token'],
            ] as [$fieldWords, $fieldScore, $fieldMatch]) {
                if ($fieldScore > $formScore && $this->containsWord($fieldWords, $form)) {
                    [$formScore, $formMatch] = [$fieldScore, $fieldMatch];
                }
            }

            if ($formScore > $wordScore) {
                [$wordScore, $match, $wordNameMatches] = [$formScore, $formMatch, $formNameMatches];
            }
        }

        return [$wordScore, $match, $wordNameMatches];
    }

    /**
     * @param list<string> $nameWords
     * @param list<string> $matchedNameWords
     *
     * @return array{float, ?string}
     */
    private function scoreNameWord(string $word, array $nameWords, array &$matchedNameWords): array
    {
        if (\in_array($word, $nameWords, true)) {
            $matchedNameWords[] = $word;

            return [self::NAME_WORD, 'name:token'];
        }

        foreach ($nameWords as $nameWord) {
            // "config" for "configuration", or a typo such as "prodcut" for "product"
            $partial = min(\strlen($word), \strlen($nameWord)) >= 4
                && (str_starts_with($nameWord, $word) || str_starts_with($word, $nameWord));
            $typo = \strlen($word) >= 5 && levenshtein($word, $nameWord) <= (\strlen($word) >= 7 ? 2 : 1);

            if ($partial || $typo) {
                $matchedNameWords[] = $nameWord;

                return [self::NAME_WORD_PARTIAL, 'name:token'];
            }
        }

        return [0.0, null];
    }

    /**
     * @param list<string> $propertyNames
     * @param list<string> $words
     * @param list<string> $matches
     */
    private function scoreWholeQuery(string $nameLower, string $descriptionLower, array $propertyNames, string $queryLower, array $words, array &$matches): float
    {
        $score = 0.0;

        // Whole words only, like the word matching above: "count" is not in "acme-account-read".
        if ($this->containsWholeWords($nameLower, $queryLower)) {
            $score += self::QUERY_IN_NAME;
            $matches[] = 'name:substring';
        }

        if (str_starts_with($nameLower, $queryLower)) {
            $score += self::NAME_STARTS_WITH_QUERY;
            $matches[] = 'name:prefix';
        }

        $compact = static fn (string $value): string => str_replace([' ', '_', '-'], '', $value);
        if (\count($words) > 1 && $compact($nameLower) === $compact($queryLower)) {
            $score += self::NAME_EQUALS_QUERY_WORDS;
            $matches[] = 'name:exact-tokens';
        }

        if (\count($words) > 1 && str_contains($descriptionLower, $queryLower)) {
            $score += self::QUERY_IN_DESCRIPTION;
            $matches[] = 'description';
        }

        foreach ($propertyNames as $propertyName) {
            if ($this->containsWholeWords($propertyName, $queryLower, splitCamelCase: true)) {
                $score += self::QUERY_IN_PARAMETER;
                $matches[] = 'parameter';
            }
        }

        return $score;
    }

    /**
     * Whether the words of the query appear, in that order and as whole words, in the words of the text.
     */
    private function containsWholeWords(string $text, string $queryLower, bool $splitCamelCase = false): bool
    {
        $queryWords = $this->words($queryLower, singular: false);
        if ($queryWords === []) {
            return false;
        }

        $textWords = $this->words($text, $splitCamelCase, singular: false);

        return str_contains(' ' . implode(' ', $textWords) . ' ', ' ' . implode(' ', $queryWords) . ' ');
    }

    /**
     * Whether the words contain the word or a past or progressive form of it: "cancel" matches "cancelled", "ship"
     * matches "shipped", and "created" matches "create".
     *
     * @param array<string, int> $words word => position
     */
    private function containsWord(array $words, string $word): bool
    {
        if (isset($words[$word])) {
            return true;
        }

        $stem = $this->verbStem($word);
        if (\strlen($stem) < 4) {
            return false;
        }

        foreach ($words as $candidate => $_) {
            if ($this->verbStem((string) $candidate) === $stem) {
                return true;
            }
        }

        return false;
    }

    /**
     * "cancelled", "cancelling" and "cancel" give "cancel"; "created", "creating" and "create" give "creat".
     */
    private function verbStem(string $word): string
    {
        $stem = preg_replace('/(ed|ing)\z/', '', $word) ?? $word;
        if ($stem !== $word && \strlen($stem) >= 3 && $stem[-1] === $stem[-2]) {
            // The doubled consonant of "cancelled" or "shipped"
            return substr($stem, 0, -1);
        }

        return $stem === $word ? rtrim($word, 'e') : $stem;
    }

    /**
     * The longest runs of query words that name an entity, such as "tax rules" for `tax_rule`. Only the last word of
     * an entity name is singular: "sales channels" names `sales_channel`, not `sale_channel`. A run has up to
     * MAX_ENTITY_NAME_WORDS words: "order line item downloads" names `order_line_item_download`, not `order_line_item`. A run does not
     * span a filler word: "orders of a customer" names `order` and `customer`, not `order_customer`.
     *
     * @param list<string> $words singular
     * @param list<string> $writtenWords the same words as written in the query
     * @param list<int> $runEnds word position => the position after the last word of its run, see queryWords()
     *
     * @return array<int, string> word position => entity name
     */
    private function recognizeEntities(array $words, array $writtenWords, array $runEnds, ToolSearchEntities $known): array
    {
        $entities = [];
        $count = \count($words);

        for ($start = 0; $start < $count; ++$start) {
            for ($length = min(self::MAX_ENTITY_NAME_WORDS, $runEnds[$start] - $start); $length > 0; --$length) {
                $name = $this->entityName(
                    $known,
                    [...\array_slice($writtenWords, $start, $length - 1), $words[$start + $length - 1]],
                    \array_slice($words, $start, $length),
                );
                if ($name === null) {
                    continue;
                }

                for ($position = $start; $position < $start + $length; ++$position) {
                    $entities[$position] = $name;
                }

                // Continue after the matched words.
                $start += $length - 1;

                break;
            }
        }

        return $entities;
    }

    /**
     * @param list<string> ...$candidates the words of the name, each list in the order to try
     */
    private function entityName(ToolSearchEntities $known, array ...$candidates): ?string
    {
        foreach ($candidates as $candidate) {
            $name = implode('_', $candidate);
            if ($known->exists($name)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The longest runs of the other query words that name a field of an entity of the query, such as "price" or
     * "product number" for `productNumber`.
     *
     * @param list<string> $words
     * @param list<int> $runEnds word position => the position after the last word of its run, see queryWords()
     * @param array<int, string> $queryEntities word position => entity name
     *
     * @return array<int, string> word position => name of the entity the word is a field of
     */
    private function recognizeFields(array $words, array $runEnds, array $queryEntities, ToolSearchEntities $known): array
    {
        $fieldsByEntity = [];
        foreach (array_unique($queryEntities) as $entity) {
            foreach ($known->fields($entity) as $field) {
                $fieldsByEntity[$entity][implode(' ', $this->words($field, splitCamelCase: true))] = true;
            }
        }

        $fields = [];
        $count = \count($words);

        for ($start = 0; $start < $count; ++$start) {
            for ($length = min(3, $runEnds[$start] - $start); $length > 0; --$length) {
                $run = \array_slice($words, $start, $length, true);
                if (array_intersect_key($run, $queryEntities) !== []) {
                    continue;
                }

                $entity = $this->entityWithField($fieldsByEntity, implode(' ', $run));
                if ($entity === null) {
                    continue;
                }

                foreach (array_keys($run) as $position) {
                    $fields[$position] = $entity;
                }

                $start += $length - 1;

                break;
            }
        }

        return $fields;
    }

    /**
     * @param array<string, array<string, true>> $fieldsByEntity
     */
    private function entityWithField(array $fieldsByEntity, string $field): ?string
    {
        foreach ($fieldsByEntity as $entity => $fields) {
            if (isset($fields[$field])) {
                return $entity;
            }
        }

        return null;
    }

    /**
     * The words of the query without filler words and numbers. A run of words that were adjacent in the query ends
     * where such a word was dropped: "orders of a customer" gives the runs "orders" and "customer".
     *
     * @return array{list<string>, list<string>, list<int>} the words, singular, the same words as written in the
     *                                                      query, and for each word the position after the last word of its run
     */
    private function queryWords(string $queryLower): array
    {
        foreach (self::PHRASES as $phrase => $replacement) {
            $queryLower = preg_replace('/\\b' . $phrase . '\\b/u', $replacement, $queryLower) ?? $queryLower;
        }

        $words = [];
        $writtenWords = [];
        $runStarts = [];
        $dropped = false;
        foreach ($this->words($queryLower, singular: false) as $writtenWord) {
            $word = $this->singular($writtenWord);
            // The written word too: the singular of "does" is "doe".
            // A number, such as "100" of "import 100 products", is an amount or an id, not a word a tool is described by.
            if (\in_array($writtenWord, self::STOP_WORDS, true) || \in_array($word, self::STOP_WORDS, true) || ctype_digit($word)) {
                $dropped = true;

                continue;
            }

            if ($dropped) {
                $runStarts[\count($words)] = true;
                $dropped = false;
            }

            $words[] = $word;
            $writtenWords[] = $writtenWord;
        }

        $runEnds = [];
        $end = \count($words);
        for ($position = $end - 1; $position >= 0; --$position) {
            $runEnds[] = $end;
            if (isset($runStarts[$position])) {
                $end = $position;
            }
        }

        return [$words, $writtenWords, array_reverse($runEnds)];
    }

    /**
     * The words of a text, lowercased and, unless `$singular` is false, singular. A camelCase name is split into its
     * words with `$splitCamelCase`; in a description it is a field name, such as `orderCount` of a result, and not a
     * word of the text.
     *
     * @return list<string>
     */
    private function words(string $text, bool $splitCamelCase = false, bool $singular = true): array
    {
        if ($splitCamelCase) {
            $text = preg_replace('/(?<=\p{Ll}|\d)(?=\p{Lu})/u', ' ', $text) ?? $text;
        }

        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, \PREG_SPLIT_NO_EMPTY) ?: [];

        return $singular ? array_map($this->singular(...), $words) : $words;
    }

    private function singular(string $word): string
    {
        if (\strlen($word) <= 3) {
            return $word;
        }

        if (str_ends_with($word, 'ies')) {
            return substr($word, 0, -3) . 'y';
        }

        if (preg_match('/(ss|x|ch|sh)es\\z/', $word)) {
            return substr($word, 0, -2);
        }

        if (str_ends_with($word, 's') && !preg_match('/(ss|us|is)\\z/', $word)) {
            return substr($word, 0, -1);
        }

        return $word;
    }

    /**
     * @return array{string, string} the first sentence and the rest
     */
    private function splitLead(string $description): array
    {
        $parts = preg_split('/(?<=[.!?])\s+/', trim($description), 2) ?: [];

        return [$parts[0] ?? '', $parts[1] ?? ''];
    }

    /**
     * @param array<string, mixed> $inputSchema
     *
     * @return list<string>
     */
    private function inputPropertyNames(array $inputSchema): array
    {
        if (!\is_array($inputSchema['properties'] ?? null)) {
            return [];
        }

        return array_map(static fn (string|int $propertyName): string => (string) $propertyName, array_keys($inputSchema['properties']));
    }
}
