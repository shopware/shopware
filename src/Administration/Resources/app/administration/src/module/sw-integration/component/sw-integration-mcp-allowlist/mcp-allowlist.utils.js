/**
 * @sw-package fundamentals@framework
 *
 * Pure utility functions for the mcp-allowlist component.
 * No Vue dependency — safe to unit-test in isolation.
 */

/**
 * Groups an array of items by a key derived from each item.
 *
 * @param {Array} items
 * @param {function} getGroupKey - receives an item, returns the group key string
 * @returns {Object} map of groupKey => items[]
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export function buildGroups(items, getGroupKey) {
    const groups = {};
    items.forEach((item) => {
        const key = getGroupKey(item) ?? 'other';
        if (!groups[key]) groups[key] = [];
        groups[key].push(item);
    });
    return groups;
}

/**
 * Capitalizes each hyphen/underscore-separated word in a string.
 *
 * @param {string} str
 * @returns {string}
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export function humanizeLabel(str) {
    return str
        .split(/[-_]/)
        .map((w) => w.charAt(0).toUpperCase() + w.slice(1))
        .join(' ');
}

/**
 * Returns a human-readable label for the longest common hyphenated prefix shared by all names.
 *
 * @param {string[]} names
 * @returns {string}
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export function humanizeCommonPrefix(names) {
    if (!names.length) return '';
    const firstSegs = names[0].split('-');
    const firstSegsLower = firstSegs.map((s) => s.toLowerCase());
    const otherSegsLower = names.slice(1).map((n) => n.toLowerCase().split('-'));
    let len = 0;
    for (let i = 0; i < firstSegs.length; i++) {
        if (otherSegsLower.every((s) => s[i] === firstSegsLower[i])) {
            len = i + 1;
        } else {
            break;
        }
    }
    return firstSegs
        .slice(0, len)
        .map((w) => {
            if (w === w.toLowerCase()) return w.charAt(0).toUpperCase() + w.slice(1);
            return w;
        })
        .join(' ');
}

const RESOURCE_TEMPLATE_PLACEHOLDER = /\{[^{}]+\}/;

/**
 * Whether a resource allowlist entry still maps to an advertised resource, that is, it grants at least one
 * advertised URI or resource template (see `isResourceGranted`).
 * A `{name}` placeholder matches one non-empty path segment without `/` (mirrors the backend URI matcher).
 *
 * @param {string} entry
 * @param {string[]} availableUris - advertised resource URIs and resource templates
 * @returns {boolean}
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- internal helper of the allowlist component
export function isResourceUriAvailable(entry, availableUris) {
    return availableUris.some((uri) => isResourceGranted(uri, [entry]));
}

/**
 * Whether a resource allowlist grants an advertised resource URI or resource template (mirrors the backend
 * capability catalog). A concrete URI is granted by itself or by a template entry that matches it.
 * A template is granted by a template that covers it or that it covers, regardless of placeholder names,
 * or by a concrete URI of it, because the backend then lists the template as readable.
 *
 * @param {string} advertisedUri
 * @param {string[]} allowlist
 * @returns {boolean}
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- internal helper of the allowlist component
export function isResourceGranted(advertisedUri, allowlist) {
    if (!isResourceTemplate(advertisedUri)) {
        return allowlist.some(
            (entry) =>
                entry === advertisedUri || (isResourceTemplate(entry) && matchesResourceTemplate(advertisedUri, entry)),
        );
    }

    return allowlist.some((entry) =>
        isResourceTemplate(entry)
            ? coversResourceTemplate(entry, advertisedUri) || coversResourceTemplate(advertisedUri, entry)
            : matchesResourceTemplate(entry, advertisedUri),
    );
}

function isResourceTemplate(uri) {
    return RESOURCE_TEMPLATE_PLACEHOLDER.test(uri);
}

/**
 * Whether every concrete URI of `template` is a URI of `covering`. Each placeholder of `template` becomes a NUL
 * character, which no URI holds, so only a placeholder of `covering` can take its place.
 */
function coversResourceTemplate(covering, template) {
    return matchesResourceTemplate(template.replace(new RegExp(RESOURCE_TEMPLATE_PLACEHOLDER, 'g'), '\0'), covering);
}

function matchesResourceTemplate(uri, template) {
    const pattern = template
        .split(RESOURCE_TEMPLATE_PLACEHOLDER)
        .map((part) => part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))
        .join('[^/]+');

    return new RegExp(`^${pattern}$`).test(uri);
}
