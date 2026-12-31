<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Feedback;

use Shopware\Core\Framework\Log\Package;

/**
 * Builds the prefilled link to the MCP feedback form. The shop sends nothing: the user opens the link,
 * reviews the prefilled form and submits it, without an account. Responses land in a private sheet the
 * MCP team reads.
 *
 * Every field of the report becomes a query parameter named after the entry id of its question in the form
 * (see "Feedback tool" in Mcp/Tool/AGENTS.md). The report travels in the query string to Google, which is
 * why it is scrubbed before the link is built. A query string has a practical size limit, so the longest
 * fields are cut until the link fits; the complete report stays in the tool result.
 *
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 */
#[Package('framework')]
class McpFeedbackFormLink
{
    public const FORM_URL = 'https://docs.google.com/forms/d/e/1FAIpQLSf_Q6F3Fu1HzPl00R29s8RHhJfUusTi0XewmBnCnyM0sM8yUA/viewform';

    /**
     * The longest link that is built. Google documents no limit; prefilled links of about 7800 characters
     * opened the form in a test, links of about 11800 characters were refused with HTTP 400.
     */
    public const MAX_URL_LENGTH = 6000;

    private const MIN_FIELD_LENGTH = 40;

    /**
     * Report field => entry id of its question in the form. Changing a question of the form means updating
     * this map.
     */
    private const ENTRY_IDS = [
        'category' => 'entry.2005681824',
        'goal' => 'entry.46660091',
        'steps' => 'entry.1272657738',
        'errors' => 'entry.709509630',
        'expected' => 'entry.1010500441',
        'actual' => 'entry.1132343310',
        'environment' => 'entry.386570571',
    ];

    /**
     * @param array<string, string> $fields report field (category, goal, steps, errors, expected, actual, environment) => prefilled value; other keys are ignored
     *
     * @return array{url: string, truncated: bool}
     */
    public function build(array $fields): array
    {
        $fields = array_intersect_key($fields, self::ENTRY_IDS);
        $truncated = false;

        $url = $this->url($fields);

        while (mb_strlen($url) > self::MAX_URL_LENGTH) {
            $longest = $this->longestField($fields);

            if ($longest === null) {
                // Nothing left to shorten, so the fields are dropped rather than a link that does not open.
                // Seven fields of at most MIN_FIELD_LENGTH characters stay well below the budget, so this is a guard only.
                return ['url' => $this->url([]), 'truncated' => true];
            }

            $fields[$longest] = $this->shorten($fields[$longest]);
            $url = $this->url($fields);
            $truncated = true;
        }

        return ['url' => $url, 'truncated' => $truncated];
    }

    /**
     * @param array<string, string> $fields
     */
    private function url(array $fields): string
    {
        $query = ['usp' => 'pp_url'];
        foreach ($fields as $field => $value) {
            $query[self::ENTRY_IDS[$field]] = $value;
        }

        return self::FORM_URL . '?' . http_build_query($query, '', '&', \PHP_QUERY_RFC3986);
    }

    /**
     * @param array<string, string> $fields
     */
    private function longestField(array $fields): ?string
    {
        $longest = null;
        $longestLength = self::MIN_FIELD_LENGTH;

        foreach ($fields as $id => $value) {
            $length = mb_strlen($value);

            if ($length > $longestLength) {
                $longest = $id;
                $longestLength = $length;
            }
        }

        return $longest;
    }

    private function shorten(string $value): string
    {
        $length = mb_strlen($value);
        // Always shorter than the input, so the loop in build() ends.
        $target = min($length - 1, max(self::MIN_FIELD_LENGTH, (int) ($length * 0.75)));

        return rtrim(mb_substr($value, 0, $target - 1)) . '…';
    }
}
