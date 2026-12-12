<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Suggestion;

use Shopware\Core\Framework\Log\Package;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * Names the entity or field a caller most likely meant when the one it passed does not exist. Entity and field
 * suggestions share this ranking, so both read a name the same way. Names are compared by their segments, which
 * snake_case and camelCase both mark, without regard to case: `taxRate`, `tax_rate` and `Tax-Rate` are one name.
 * The first rule that finds a name wins:
 *
 * 1. The same name, or the singular of a plural: "Products" for `product`.
 * 2. The shortest name whose last segments are the needle: "manufacturer" for `product_manufacturer`,
 *    "rate" for `taxRate`.
 * 3. A name followed by one of its qualifiers, such as an entity followed by one of its fields: "tax_rate" for
 *    `tax`, as a tax rate is the `taxRate` of a tax, and "product_name" for `product`. The rest of the needle names
 *    the qualifier as rule 1 or 2 would. The longest name wins.
 * 4. The closest name by edit distance, a typo: "prodcut" for `product`. A name of three letters or less allows
 *    one edit, a longer one two, or a third of its length when that is more. A larger distance is a different
 *    word, and no suggestion is better than a misleading one.
 */
#[Package('framework')]
final class McpNameSuggester
{
    /**
     * @param list<string> $names the names to choose from; on a tie the first one wins
     * @param list<string> $typoOnly names that are a guess for the same name or a typo only, and for a typo only
     *                               when no name of `$names` is as close
     * @param (\Closure(string): iterable<string>)|null $qualifiers the qualifiers of a name of `$names` for rule 3
     */
    public static function suggest(string $needle, array $names, array $typoOnly = [], ?\Closure $qualifiers = null): ?string
    {
        $key = self::key($needle);
        if ($key === '') {
            return null;
        }

        $all = [...$names, ...$typoOnly];
        $keys = array_combine($all, array_map(self::key(...), $all));
        $needles = array_values(array_unique(array_filter([$key, ...self::singulars($key)], static fn (string $candidate): bool => $candidate !== '')));

        foreach ($needles as $candidate) {
            $match = array_search($candidate, $keys, true);
            if (\is_string($match)) {
                return $match;
            }
        }

        $bySuffix = null;
        foreach ($needles as $candidate) {
            foreach ($names as $name) {
                if (str_ends_with($keys[$name], '_' . $candidate) && ($bySuffix === null || \strlen($name) < \strlen($bySuffix))) {
                    $bySuffix = $name;
                }
            }
        }

        if ($bySuffix !== null) {
            return $bySuffix;
        }

        $byQualifier = $qualifiers === null ? null : self::byQualifier($needles, $names, $keys, $qualifiers);
        if ($byQualifier !== null) {
            return $byQualifier;
        }

        return self::byTypo($needle, $all);
    }

    /**
     * The segments of a name, lowercased and joined by `_`: `taxRate`, `tax_rate` and `Tax-Rate` are `tax_rate`.
     */
    public static function key(string $name): string
    {
        $segments = preg_split('/[\s_\-]+|(?<=[a-z0-9])(?=[A-Z])/', trim($name), -1, \PREG_SPLIT_NO_EMPTY);

        return strtolower(implode('_', $segments === false ? [] : $segments));
    }

    /**
     * @param list<string> $needles
     * @param list<string> $names
     * @param array<string, string> $keys
     * @param \Closure(string): iterable<string> $qualifiers
     */
    private static function byQualifier(array $needles, array $names, array $keys, \Closure $qualifiers): ?string
    {
        $best = null;

        foreach ($names as $name) {
            if ($best !== null && \strlen($name) <= \strlen($best)) {
                continue;
            }

            $prefix = $keys[$name] . '_';
            $rests = [];
            foreach ($needles as $candidate) {
                if (str_starts_with($candidate, $prefix) && $candidate !== $prefix) {
                    $rests[] = substr($candidate, \strlen($prefix));
                }
            }

            if ($rests === []) {
                continue;
            }

            foreach ($qualifiers($name) as $qualifier) {
                $qualifierKey = self::key($qualifier);
                foreach ($rests as $rest) {
                    // The rest names the qualifier as rule 1 or 2 would: "tax_rate" is `tax` and its `taxRate`.
                    if ($qualifierKey === $rest || str_ends_with($qualifierKey, '_' . $rest)) {
                        $best = $name;

                        continue 3;
                    }
                }
            }
        }

        return $best;
    }

    /**
     * @param list<string> $names
     */
    private static function byTypo(string $needle, array $names): ?string
    {
        $needle = strtolower(str_replace(['-', ' '], '_', trim($needle)));
        $length = \strlen($needle);
        $maxDistance = $length <= 3 ? 1 : max(2, (int) floor($length / 3));

        $best = null;
        $bestDistance = $maxDistance + 1;

        foreach ($names as $name) {
            // The difference in length is the least distance, so a name that differs more is skipped unmeasured.
            if (abs(\strlen($name) - $length) >= $bestDistance) {
                continue;
            }

            $distance = levenshtein($needle, strtolower($name));
            if ($distance < $bestDistance) {
                $best = $name;
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    /**
     * @return list<string>
     */
    private static function singulars(string $name): array
    {
        $singulars = [];

        if (str_ends_with($name, 'ies')) {
            $singulars[] = substr($name, 0, -3) . 'y';
        }

        if (str_ends_with($name, 'es')) {
            $singulars[] = substr($name, 0, -2);
        }

        if (str_ends_with($name, 's')) {
            $singulars[] = substr($name, 0, -1);
        }

        return $singulars;
    }
}
