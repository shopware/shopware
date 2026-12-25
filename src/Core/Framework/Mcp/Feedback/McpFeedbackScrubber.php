<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Feedback;

use Shopware\Core\Framework\Log\Package;

/**
 * Removes what a pattern can recognise as identifying a shop or a person from free text an agent wrote, before
 * the text becomes part of a feedback report. The report travels to Google in the link to the feedback form, so this
 * runs on the shop, before the link is built: a rule missing here means the text leaves the shop.
 *
 * The rules favour removing too much over removing too little, but the result is not anonymous: names of people
 * and postal addresses have no pattern, so they survive unless they are the value of an error parameter. The user
 * has to check the report for them before opening the link. The placeholders use square brackets, which read well in the form and the sheet and are
 * not mistaken for an HTML tag such as `<id>`.
 *
 * See "Feedback tool" in Mcp/Tool/AGENTS.md for the list of rules and what they leave alone.
 *
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 */
#[Package('framework')]
class McpFeedbackScrubber
{
    public const PLACEHOLDER_URL = '[url]';

    public const PLACEHOLDER_EMAIL = '[email]';

    public const PLACEHOLDER_ID = '[id]';

    public const PLACEHOLDER_IP = '[ip]';

    public const PLACEHOLDER_HOST = '[host]';

    public const PLACEHOLDER_NUMBER = '[number]';

    public const PLACEHOLDER_TOKEN = '[token]';

    public const PLACEHOLDER_MENTION = '[mention]';

    public const PLACEHOLDER_REDACTED = '[redacted]';

    public const PLACEHOLDER_VALUE = '[value]';

    /**
     * A literal shorter than this is not replaced: it would turn every "id" or "1" in the text into a
     * placeholder. The pattern rules still catch what such a short value could identify.
     */
    private const MIN_LITERAL_LENGTH = 3;

    /**
     * Stands in for a literal while the pattern rules run, and becomes {@see self::PLACEHOLDER_REDACTED}
     * afterwards. It is made of letters, so a literal inside a URL, an email address or a long token stays
     * part of that match and the rule still takes the whole of it. It has letters that are not hex digits and
     * no digit, so no rule matches it on its own.
     */
    private const LITERAL_MARKER = 'qqxredactedqqx';

    /**
     * Input longer than this many times the cap is cut before the rules run, so a megabyte of text cannot
     * make them slow.
     */
    private const RAW_LIMIT_FACTOR = 4;

    private const MIN_RAW_LIMIT = 256;

    /**
     * Top-level domains a host name has to end in to be recognised. A dotted name such as `product.name` or
     * `index.php` is a field path or a file name, not a host, so a general "word.word" rule would destroy
     * the technical context the report exists for. Two-letter domains that are also common field or word
     * endings (`id`, `to`, `in`, `is`, `it`, `no`, `at`, `me`, ...) are left out on purpose.
     */
    private const HOST_TLDS = [
        'com', 'net', 'org', 'info', 'biz', 'io', 'dev', 'app', 'shop', 'store', 'online', 'cloud', 'tech', 'site',
        'xyz', 'co', 'eu', 'local', 'localhost', 'test', 'example', 'invalid', 'internal', 'lan', 'intranet',
        'home', 'corp', 'de', 'ch', 'fr', 'nl', 'be', 'lu', 'uk', 'es', 'pt', 'pl', 'cz', 'sk', 'hu', 'ro', 'bg',
        'gr', 'se', 'dk', 'fi', 'ie', 'us', 'ca', 'au', 'nz', 'jp', 'cn', 'kr', 'br', 'mx', 'ru', 'ua', 'tr',
        'za', 'il', 'ae', 'sg', 'hk', 'tw',
    ];

    /**
     * Returns the text with identifying parts replaced, whitespace collapsed and cut to $maxLength characters.
     *
     * @param list<string> $literals strings that must not survive in any form the text takes while it is
     *                               scrubbed, such as the shop's own host name or the values of an error's
     *                               parameters
     */
    public function scrub(string $text, int $maxLength, array $literals = []): string
    {
        $text = $this->normalize($text);

        // Literals are matched before anything else changes the text, so neither the cut nor a pattern can
        // take part of a literal away and leave the rest behind.
        $text = $this->markLiterals($text, $literals);

        $text = $this->cutBeforeScrubbing($text, $maxLength);
        if ($text === '') {
            return '';
        }

        $text = $this->replacePatterns($text);
        $text = str_replace(self::LITERAL_MARKER, self::PLACEHOLDER_REDACTED, $text);
        $text = trim($text);

        if (mb_strlen($text) > $maxLength) {
            return rtrim(mb_substr($text, 0, max(0, $maxLength - 1))) . '…';
        }

        return $text;
    }

    /**
     * Names of an error's parameters. The values are never part of a report, so only the names are returned,
     * each scrubbed like any other text, without duplicates and in the order they were given. An entry without a
     * name is skipped, because it can be a value.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @return list<string>
     */
    public function parameterNames(array $parameters, int $maxNames, int $maxNameLength): array
    {
        $names = [];

        foreach (array_filter(array_keys($parameters), \is_string(...)) as $key) {
            $name = $this->scrub($key, $maxNameLength);

            if ($name === '' || \in_array($name, $names, true)) {
                continue;
            }

            $names[] = $name;

            if (\count($names) >= $maxNames) {
                break;
            }
        }

        return $names;
    }

    /**
     * Scalar values of an error's parameters, also those nested in arrays, as literals for {@see self::scrub()}.
     * They are what the error message most likely repeats.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @return list<string>
     */
    public function parameterValues(array $parameters): array
    {
        $values = [];

        array_walk_recursive($parameters, static function (mixed $value) use (&$values): void {
            if (\is_string($value) || \is_int($value) || \is_float($value)) {
                $values[] = (string) $value;
            }
        });

        return $values;
    }

    private function normalize(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }

        // Compatibility normalization folds full-width digits and letters into the ASCII forms the rules look for.
        if (\class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($text, \Normalizer::FORM_KC);
            $text = \is_string($normalized) ? $normalized : $text;
        }

        // Compatibility normalization keeps Arabic-Indic, Devanagari and other decimal digits, which the number,
        // phone and IP rules would not see, so every decimal digit becomes its ASCII form.
        $text = (string) preg_replace_callback(
            '/(?![0-9])\p{Nd}/u',
            static fn (array $match): string => (string) \IntlChar::charDigitValue($match[0]),
            $text,
        );

        // Invisible format characters (zero-width space, bidi controls) could split a token so that no rule
        // matches it, and control characters have no place in a report.
        $text = (string) preg_replace('/\p{Cf}/u', '', $text);
        $text = (string) preg_replace('/\p{Cc}/u', ' ', $text);

        return (string) preg_replace('/\s+/u', ' ', $text);
    }

    private function cutBeforeScrubbing(string $text, int $maxLength): string
    {
        $limit = max($maxLength * self::RAW_LIMIT_FACTOR, self::MIN_RAW_LIMIT);

        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        // The cut must not leave half a token behind: the first half of an id or an address matches no rule
        // and would leave the shop. Cutting back to the last whitespace keeps every token whole; a text without
        // any whitespace has no safe cut and is dropped.
        $cut = mb_substr($text, 0, $limit);
        $lastSpace = mb_strrpos($cut, ' ');

        return $lastSpace === false ? '' : mb_substr($cut, 0, $lastSpace);
    }

    /**
     * The literals are normalised like the text, so a value with a line break, other whitespace or
     * compatibility characters still matches the form it has in the normalised text.
     *
     * Both are compared with full Unicode case folding, so "JÖRG MÜLLER" in the text matches the literal
     * "Jörg Müller" and "STRASSE" matches "Straße". A character can fold into more than one ("ß" into "ss"), so
     * the text is folded character by character and every match is mapped back to the characters it came from.
     * A match that starts or ends inside the folding of one character takes that whole character. Matches that
     * overlap become one, so a shorter literal cannot leave part of a longer one behind.
     *
     * @param list<string> $literals
     */
    private function markLiterals(string $text, array $literals): string
    {
        $literals = array_map(fn (string $literal): string => trim($this->normalize($literal)), $literals);
        $literals = array_filter($literals, static fn (string $literal): bool => mb_strlen($literal) >= self::MIN_LITERAL_LENGTH);
        $literals = array_unique(array_map($this->caseFold(...), $literals));
        if ($literals === []) {
            return $text;
        }

        $characters = mb_str_split($text);
        $folded = '';
        $foldStarts = [];
        foreach ($characters as $index => $character) {
            $foldStarts[$index] = \strlen($folded);
            $folded .= $this->caseFold($character);
        }

        $ranges = [];
        foreach ($literals as $literal) {
            $offset = 0;
            while (($position = strpos($folded, $literal, $offset)) !== false) {
                $ranges[] = [
                    $this->characterAt($foldStarts, $position),
                    $this->characterAt($foldStarts, $position + \strlen($literal) - 1),
                ];
                $offset = $position + 1;
            }
        }

        if ($ranges === []) {
            return $text;
        }

        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($ranges as [$first, $last]) {
            $previous = array_key_last($merged);
            if ($previous !== null && $first <= $merged[$previous][1]) {
                $merged[$previous][1] = max($merged[$previous][1], $last);

                continue;
            }

            $merged[] = [$first, $last];
        }

        $marked = '';
        $next = 0;
        foreach ($merged as [$first, $last]) {
            $marked .= implode('', \array_slice($characters, $next, $first - $next)) . self::LITERAL_MARKER;
            $next = $last + 1;
        }

        return $marked . implode('', \array_slice($characters, $next));
    }

    private function caseFold(string $text): string
    {
        return \strlen($text) === 1 ? strtolower($text) : mb_convert_case($text, \MB_CASE_FOLD, 'UTF-8');
    }

    /**
     * The index of the character whose folding holds the byte at $offset of the folded text.
     *
     * @param array<int, int> $foldStarts byte offset in the folded text at which the folding of each character starts
     */
    private function characterAt(array $foldStarts, int $offset): int
    {
        $low = 0;
        $high = \count($foldStarts) - 1;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if ($foldStarts[$middle] <= $offset) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return $low;
    }

    private function replacePatterns(string $text): string
    {
        // Order matters: a URL contains hosts and numbers, an email contains a host, an id contains digits.
        $text = (string) preg_replace('~\b(?:mailto|data|javascript|tel):\S+~iu', self::PLACEHOLDER_URL, $text);
        $text = (string) preg_replace('~(?:\b[a-z][a-z0-9+.-]*://|\bwww\.)[^\s<>"\'`)\]]+~iu', self::PLACEHOLDER_URL, $text);
        $text = (string) preg_replace('~[\p{L}\p{N}._%+\'-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.\p{L}{2,}~u', self::PLACEHOLDER_EMAIL, $text);
        $text = (string) preg_replace('~\b(?:Bearer|Basic)\s+[A-Za-z0-9._\~+/=-]+~i', self::PLACEHOLDER_TOKEN, $text);
        $text = (string) preg_replace('~\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*~', self::PLACEHOLDER_TOKEN, $text);
        // A Shopware access key (see AccessKeyHelper) can be all letters, which the general token rule below keeps.
        $text = (string) preg_replace('~\bSW(?:IA|UA|SC|PE)[A-Z0-9_-]{16,}~', self::PLACEHOLDER_TOKEN, $text);
        // The value of a header that carries credentials. It has any scheme and can hold spaces, and the text
        // has no line breaks any more, so the rest of the text goes.
        $text = $this->redactCredentialValues($text, '(?:proxy-)?authorization|(?:set-)?cookie', '.+');
        // `key=value` and `key: value` pairs whose key names a secret, such as `password=...`, `client_secret=...`
        // or `"api_key": "..."`, as an app writes them into an error message.
        $text = $this->redactCredentialValues(
            $text,
            '[\w-]*?(?:password|passwd|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|signature|credentials?)',
            '[^\s"\',;&)\]}]+',
        );
        $text = (string) preg_replace('~\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b~i', self::PLACEHOLDER_ID, $text);
        $text = (string) preg_replace('~\b[0-9a-f]{16,}\b~i', self::PLACEHOLDER_ID, $text);
        $text = $this->replaceIpv6($text);
        $text = (string) preg_replace_callback('~(?<![\w.])(?:\d{1,3}\.){3}\d{1,3}(?::\d{1,5})?(?![\w])~', static fn (array $match): string => filter_var(explode(':', $match[0])[0], \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) === false ? $match[0] : self::PLACEHOLDER_IP, $text);
        $text = $this->replaceHosts($text);
        $text = (string) preg_replace_callback('~\b[A-Za-z0-9_-]{20,}\b~', static fn (array $match): string => preg_match('/\d/', $match[0]) === 1 && preg_match('/[A-Za-z]/', $match[0]) === 1 ? self::PLACEHOLDER_TOKEN : $match[0], $text);
        $text = $this->replaceNumbers($text);

        return (string) preg_replace('~(?<![\w@])@[\p{L}\p{N}][\p{L}\p{N}\p{M}-]*~u', self::PLACEHOLDER_MENTION, $text);
    }

    /**
     * Replaces the value after `key: `, `key=` or `key => ` for every key that matches $keyPattern, also in a quoted
     * key, an escaped JSON string (`\"key\":\"value\"`) or a printed array (`[key] => value`). A quoted value is
     * replaced up to its closing quote, so spaces and commas inside it cannot leave a part of it behind; a quote that
     * is never closed, for example because the text was cut, takes the rest of the text. Only one branch of the quoted
     * value can take a backslash, so an unclosed quote cannot make the expression backtrack. A value that an earlier
     * rule already replaced by a placeholder is kept, so `Authorization: [token]` stays readable. The whitespace
     * around the separator is matched possessively, so giving back the space cannot turn ` [token]` into a value.
     */
    private function redactCredentialValues(string $text, string $keyPattern, string $unquotedValuePattern): string
    {
        $placeholders = implode('|', array_map(static fn (string $placeholder): string => preg_quote($placeholder, '~'), [
            self::PLACEHOLDER_URL,
            self::PLACEHOLDER_EMAIL,
            self::PLACEHOLDER_ID,
            self::PLACEHOLDER_IP,
            self::PLACEHOLDER_HOST,
            self::PLACEHOLDER_NUMBER,
            self::PLACEHOLDER_TOKEN,
            self::PLACEHOLDER_MENTION,
            self::PLACEHOLDER_REDACTED,
            self::PLACEHOLDER_VALUE,
        ]));

        return (string) preg_replace_callback(
            '~\\b(' . $keyPattern . ')((?:\\\\?["\'])?\\]?\\s*+(?:=>|[:=])\\s*+)(?!(?:' . $placeholders . ')(?![^\\s"\',;&)\\]}]))(?:(\\\\?["\'])(?:\\\\(?:.|\\z)|(?!\\3)[^\\\\])*?(?:\\3|\\z)|' . $unquotedValuePattern . ')~isu',
            static fn (array $match): string => $match[1] . $match[2]
                . (($match[3] ?? '') !== '' ? $match[3] . self::PLACEHOLDER_REDACTED . $match[3] : self::PLACEHOLDER_REDACTED),
            $text,
        );
    }

    private function replaceIpv6(string $text): string
    {
        return (string) preg_replace_callback(
            '~(?<![\w:])(?:[0-9a-f]{0,4}:){2,7}(?:\d{1,3}(?:\.\d{1,3}){3}|[0-9a-f]{0,4})(?:%[\w.]+)?(?![\w:])~i',
            static function (array $match): string {
                // "12:30:45" has the shape of an address but is a time, so only a valid address is replaced.
                $candidate = explode('%', $match[0])[0];

                return filter_var($candidate, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) === false ? $match[0] : self::PLACEHOLDER_IP;
            },
            $text,
        );
    }

    private function replaceHosts(string $text): string
    {
        $text = (string) preg_replace('~\blocalhost(?::\d{1,5})?\b~i', self::PLACEHOLDER_HOST, $text);

        // Labels and top-level domains can be internationalised (`müller-shop.de`, `пример.рф`). A top-level
        // domain outside ASCII is no field path or file name, so it counts as a host like a punycode one.
        return (string) preg_replace_callback(
            '~\b(?:[\p{L}\p{N}](?:[\p{L}\p{N}\p{M}-]{0,61}[\p{L}\p{N}\p{M}])?\.)+(?<tld>\p{L}[\p{L}\p{M}]{1,23}|xn--[a-z0-9-]{1,59})(?::\d{1,5})?\b~iu',
            static function (array $match): string {
                $tld = mb_strtolower($match['tld']);

                return \in_array($tld, self::HOST_TLDS, true) || str_starts_with($tld, 'xn--') || preg_match('/[^\x00-\x7F]/', $tld) === 1
                    ? self::PLACEHOLDER_HOST
                    : $match[0];
            },
            $text,
        );
    }

    private function replaceNumbers(string $text): string
    {
        // Numbers written in groups, such as phone numbers or an IBAN: nine digits or more once the
        // separators are ignored. A date has eight, so it survives. This runs before the rule for long
        // plain numbers, which would otherwise take the last group and leave the rest behind.
        $text = (string) preg_replace_callback(
            '~(?<![\w])(?:[A-Z]{2}\d{2} )?\+?\(?\d[\d ()./-]{6,}\d(?![\w])~',
            static fn (array $match): string => preg_match_all('/\d/', $match[0]) >= 9 ? self::PLACEHOLDER_NUMBER : $match[0],
            $text,
        );

        // Five digits, because the default number ranges for orders and customers start at 10000. Three technical
        // values of that length stay readable: a version (`1.0.28790`), a JSON-RPC error code (`-32602`) and an
        // SQLSTATE (`SQLSTATE[23000]`).
        return (string) preg_replace(
            '~(?:(?<![\w.])v?\d{1,5}(?:\.\d{1,5}){2,}(?!\w|\.\d)|(?<![\w-])-32\d{3}(?!\d)|\bSQLSTATE\[\d{5}\])(*SKIP)(*FAIL)|\d{5,}~',
            self::PLACEHOLDER_NUMBER,
            $text,
        );
    }
}
