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
    private const PLACEHOLDER = '/\{[^{}]+\}/';

    private const PLACEHOLDER_SAMPLE = "\0";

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
     * Whether at least one concrete URI of $template is allowed: the allowlist holds a template that covers it,
     * such as the template itself (placeholder names do not matter), a template it covers, or a concrete URI
     * that the template matches.
     *
     * @param list<string> $allowlist
     */
    public static function isTemplateReadable(string $template, array $allowlist): bool
    {
        foreach ($allowlist as $entry) {
            if (self::isTemplate($entry)) {
                if (self::coversTemplate($entry, $template) || self::coversTemplate($template, $entry)) {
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

    /**
     * Whether the allowlist holds a template that allows every concrete URI of $template.
     * Concrete URIs never do, because a template stands for URIs nobody listed.
     *
     * @param list<string> $allowlist
     */
    public static function isTemplateCovered(string $template, array $allowlist): bool
    {
        foreach ($allowlist as $entry) {
            if (self::isTemplate($entry) && self::coversTemplate($entry, $template)) {
                return true;
            }
        }

        return false;
    }

    public static function isTemplate(string $entry): bool
    {
        return preg_match(self::PLACEHOLDER, $entry) === 1;
    }

    public static function matchesTemplate(string $uri, string $template): bool
    {
        // The pattern is a valid constant, so preg_split() does not fail. The fallback only satisfies its return type.
        $parts = preg_split(self::PLACEHOLDER, $template) ?: [$template];

        $pattern = implode('[^/]+', array_map(static fn (string $part): string => preg_quote($part, '#'), $parts));

        return preg_match('#^' . $pattern . '$#D', $uri) === 1;
    }

    /**
     * Whether every concrete URI of $template is a URI of $covering. Each placeholder of $template becomes a NUL
     * character, which no URI holds, so only a placeholder of $covering can take its place, whatever the
     * placeholder names contain.
     */
    private static function coversTemplate(string $covering, string $template): bool
    {
        $sample = preg_replace(self::PLACEHOLDER, self::PLACEHOLDER_SAMPLE, $template) ?? $template;

        return self::matchesTemplate($sample, $covering);
    }
}
