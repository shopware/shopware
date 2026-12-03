<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Feedback;

use Shopware\Core\Framework\Log\Package;

/**
 * Builds the "new issue" link to the feedback repository. The shop sends nothing: the user opens the link,
 * reads the prefilled form and submits it with their own GitHub account.
 *
 * Every field of the report is a query parameter named after the field id of the issue form of the repository
 * (see "Feedback tool" in Mcp/Tool/AGENTS.md). A query string has a practical size limit, so the longest
 * fields are cut until the link fits; the complete report stays in the tool result.
 *
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 */
#[Package('framework')]
class McpFeedbackIssueLink
{
    public const REPOSITORY_URL = 'https://github.com/shopware/shopware-mcp-feedback';

    public const ISSUE_FORM = 'mcp-feedback.yml';

    public const LABEL_PREFIX = 'feedback:';

    /**
     * The longest link that is built. A budget chosen well below the 8 KB request line many servers and
     * proxies accept, not a limit GitHub documents.
     */
    public const MAX_URL_LENGTH = 6000;

    private const MIN_FIELD_LENGTH = 40;

    /**
     * @param array<string, string> $fields issue form field id => prefilled value
     *
     * @return array{url: string, truncated: bool}
     */
    public function build(string $title, string $category, array $fields): array
    {
        $truncated = false;

        $url = $this->url($title, $category, $fields);

        while (mb_strlen($url) > self::MAX_URL_LENGTH) {
            $longest = $this->longestField($fields);

            if ($longest === null) {
                // Nothing left to shorten, so the fields are dropped rather than a link that does not open.
                return ['url' => $this->url($title, $category, []), 'truncated' => true];
            }

            $fields[$longest] = $this->shorten($fields[$longest]);
            $url = $this->url($title, $category, $fields);
            $truncated = true;
        }

        return ['url' => $url, 'truncated' => $truncated];
    }

    /**
     * @param array<string, string> $fields
     */
    private function url(string $title, string $category, array $fields): string
    {
        return self::REPOSITORY_URL . '/issues/new?' . http_build_query([
            'template' => self::ISSUE_FORM,
            'title' => $title,
            'labels' => self::LABEL_PREFIX . $category,
            ...$fields,
        ], '', '&', \PHP_QUERY_RFC3986);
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
