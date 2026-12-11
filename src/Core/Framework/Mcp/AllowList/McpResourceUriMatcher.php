<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\AllowList;

use Shopware\Core\Framework\Log\Package;

/**
 * @experimental stableVersion:v6.8.0
 *
 * Matches a resource URI against the entries of a resource allowlist.
 *
 * An entry is either a concrete URI (`shopware://currencies`), which allows exactly that URI, or a resource
 * template (`shopware://openapi/admin/entity/{entity}`), which allows every concrete URI of that template.
 * A `{name}` placeholder matches exactly one non-empty path segment, so it never crosses a `/`.
 * The entry has to be the template itself: a template is never inferred from a prefix.
 *
 * @internal
 */
#[Package('framework')]
final class McpResourceUriMatcher
{
    /**
     * @param list<string> $allowlist
     */
    public static function isAllowed(string $uri, array $allowlist): bool
    {
        foreach ($allowlist as $entry) {
            if ($entry === $uri || (self::isTemplate($entry) && self::matchesTemplate($uri, $entry))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether at least one concrete URI of $template is allowed: the allowlist holds the template itself
     * (placeholder names do not matter) or a concrete URI that the template matches.
     *
     * @param list<string> $allowlist
     */
    public static function isTemplateReadable(string $template, array $allowlist): bool
    {
        $normalized = self::normalizeTemplate($template);

        foreach ($allowlist as $entry) {
            if (self::isTemplate($entry)) {
                if (self::normalizeTemplate($entry) === $normalized) {
                    return true;
                }

                continue;
            }

            if (self::matchesTemplate($entry, $template)) {
                return true;
            }
        }

        return false;
    }

    public static function isTemplate(string $entry): bool
    {
        return preg_match('/\{[^{}]+\}/', $entry) === 1;
    }

    public static function matchesTemplate(string $uri, string $template): bool
    {
        // The pattern is a valid constant, so preg_split() does not fail. The fallback only satisfies its return type.
        $parts = preg_split('/\{[^{}]+\}/', $template) ?: [$template];

        $pattern = implode('[^/]+', array_map(static fn (string $part): string => preg_quote($part, '#'), $parts));

        return preg_match('#^' . $pattern . '$#D', $uri) === 1;
    }

    private static function normalizeTemplate(string $template): string
    {
        return preg_replace('/\{[^{}]+\}/', '{}', $template) ?? $template;
    }
}
