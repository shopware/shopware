import type {
    ContentSystemElementTypeProperty,
    ContentSystemElementTypeSpecification,
} from 'src/core/service/api/content-system-element-type.api.service';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import { anchorLanguageId, getPropertyControlType } from './element-settings.util';
import type { MappingScope } from './element-mapping.util';

type LabelledElementType = Pick<ContentSystemElementTypeSpecification, 'properties' | 'previewProperty'>;

/**
 * @private
 */
export const PREVIEW_LABEL_MAX_LENGTH = 80;

/**
 * Upper bound of the text that is collected and normalised, so a huge value costs little more than a long one.
 * It counts text only, never markup, so markup at the start of a value cannot use it up.
 */
const PREVIEW_TEXT_MAX_LENGTH = 10000;

/** Elements whose text would run into the neighbouring text without a separator once the markup is gone. */
const TEXT_SEPARATING_ELEMENTS = 'address, blockquote, br, div, h1, h2, h3, h4, h5, h6, hr, li, p, pre, td, th, tr';

/**
 * A piece of an element label: author text, or an inline mapping token shown by the readable label of its path.
 *
 * @private
 */
export type ContentElementLabelSegment = { kind: 'text'; text: string } | { kind: 'mapping'; text: string };

/** Answers the readable label of a mapping path in its scope; the path when the catalogue does not describe it. */
type MappingLabelResolver = (path: string, scope: MappingScope) => string;

/**
 * Display-only copy of the server's `InlineMappingTokenParser` pattern. It decides nothing but how a label reads:
 * the server alone judges and expands tokens.
 */
const INLINE_MAPPING_TOKEN_PATTERN = /\{\{\s*map:(item@)?([^{}]*?)\s*\}\}/g;

/**
 * Names an element instance in editor UIs: the content of the type's preview property, else an authored name,
 * else `fallback`. Inline mapping tokens of an inline-mappable preview property become mapping segments named by
 * `resolveMappingLabel` from their path and scope, by their path without it. Every segment text is plain text from
 * untrusted author content, so render it as text or escape it.
 *
 * A translatable value is read like the storefront serves it, the selected language before the system language,
 * and a value in no valid stored shape counts as missing instead of failing the render.
 *
 * @private
 * @sw-package discovery
 */
export function getContentElementLabelSegments(
    element: ContentElementNode,
    elementType: LabelledElementType | null | undefined,
    languageId: string,
    {
        fallback,
        resolveMappingLabel = (path) => path,
    }: { fallback?: string; resolveMappingLabel?: MappingLabelResolver } = {},
): ContentElementLabelSegment[] {
    const properties = element.properties ?? {};
    const declaredProperties = elementType?.properties;
    const resolve = (key: string): unknown =>
        declaredProperties?.[key]?.translatable === true ? servedEntry(properties[key], languageId) : properties[key];

    if (elementType?.previewProperty) {
        const preview = resolve(elementType.previewProperty);
        const previewSegments =
            typeof preview === 'string'
                ? toPreviewSegments(preview, declaredProperties?.[elementType.previewProperty], resolveMappingLabel)
                : [];

        if (previewSegments.length > 0) {
            return previewSegments;
        }
    }

    const nameKeys = [
        'name',
        'label',
        'title',
    ];

    for (const key of nameKeys) {
        const candidate = resolve(key);

        if (typeof candidate === 'string' && candidate.trim() !== '') {
            return [{ kind: 'text', text: candidate }];
        }
    }

    return [{ kind: 'text', text: fallback ?? formatComponentName(element.component) }];
}

/**
 * The entry of a language map the storefront would serve: an entry for the selected language wins even when it is
 * empty, only a missing one falls back to the system language. The parent language in between is not known here.
 */
function servedEntry(languageMap: unknown, languageId: string): unknown {
    if (typeof languageMap !== 'object' || languageMap === null) {
        return undefined;
    }

    const entries = languageMap as Record<string, unknown>;

    return Object.hasOwn(entries, languageId) ? entries[languageId] : entries[anchorLanguageId()];
}

/** Whether the stored value of a string property is HTML: it is edited as rich text or rendered as such. */
function holdsHtml(property: ContentSystemElementTypeProperty | undefined): boolean {
    return property !== undefined && (property.inlineMappable || getPropertyControlType(property) === 'richtext');
}

/** Reduces an authored value to one capped line of plain text, with its inline mapping tokens resolved. */
function toPreviewSegments(
    value: string,
    property: ContentSystemElementTypeProperty | undefined,
    resolveMappingLabel: MappingLabelResolver,
): ContentElementLabelSegment[] {
    const text = holdsHtml(property) ? htmlToText(value) : value.trimStart().slice(0, PREVIEW_TEXT_MAX_LENGTH);
    const line = text.replace(/\s+/g, ' ').trim();
    const segments: ContentElementLabelSegment[] =
        property?.inlineMappable === true
            ? splitMappingTokens(line, resolveMappingLabel)
            : [
                  { kind: 'text', text: line },
              ];

    return capSegments(segments.filter((segment) => segment.text !== ''));
}

function splitMappingTokens(line: string, resolveMappingLabel: MappingLabelResolver): ContentElementLabelSegment[] {
    const segments: ContentElementLabelSegment[] = [];
    let cursor = 0;

    for (const match of line.matchAll(INLINE_MAPPING_TOKEN_PATTERN)) {
        const path = match[2];

        // A token without a path maps nothing, so it stays the text the author typed.
        if (path.trim() === '') {
            continue;
        }

        segments.push({ kind: 'text', text: line.slice(cursor, match.index) });
        segments.push({ kind: 'mapping', text: resolveMappingLabel(path, match[1] === undefined ? 'root' : 'item') });
        cursor = match.index + match[0].length;
    }

    segments.push({ kind: 'text', text: line.slice(cursor) });

    return segments;
}

/** Caps the visible characters of all segments together, cutting between characters and ending in an ellipsis. */
function capSegments(segments: ContentElementLabelSegment[]): ContentElementLabelSegment[] {
    const capped: ContentElementLabelSegment[] = [];
    let remaining = PREVIEW_LABEL_MAX_LENGTH;

    for (const segment of segments) {
        const characters = Array.from(segment.text);

        if (characters.length <= remaining) {
            capped.push(segment);
            remaining -= characters.length;
            continue;
        }

        capped.push({ ...segment, text: characters.slice(0, remaining).join('') });

        return endWithEllipsis(capped);
    }

    return capped;
}

function endWithEllipsis(segments: ContentElementLabelSegment[]): ContentElementLabelSegment[] {
    const kept = segments
        .map((segment, index) => (index === segments.length - 1 ? { ...segment, text: segment.text.trimEnd() } : segment))
        .filter((segment) => segment.text !== '');
    const last = kept.at(-1);

    if (last?.kind === 'text') {
        return [
            ...kept.slice(0, -1),
            { kind: 'text', text: `${last.text.trimEnd()}…` },
        ];
    }

    return [
        ...kept,
        { kind: 'text', text: '…' },
    ];
}

/**
 * Collects the text of the markup in document order until the bound is reached.
 * `DOMParser` builds an inert document: its scripts never run and its resources never load.
 */
function htmlToText(html: string): string {
    const parsed = new DOMParser().parseFromString(html, 'text/html');
    const nodes = parsed.createNodeIterator(parsed.body, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT);
    let text = '';
    let previousTextBlock: Element | null = null;
    // Whitespace never follows whitespace, so empty blocks and line breaks cannot use up the bound either.
    const append = (piece: string): void => {
        const collapsed = piece.slice(0, PREVIEW_TEXT_MAX_LENGTH).replace(/\s+/g, ' ');

        text += text === '' || text.endsWith(' ') ? collapsed.trimStart() : collapsed;
    };

    for (let node = nodes.nextNode(); node !== null && text.length < PREVIEW_TEXT_MAX_LENGTH; node = nodes.nextNode()) {
        if (node.nodeType === Node.ELEMENT_NODE) {
            // Covers separators without text of their own, such as a line break inside a paragraph.
            append((node as Element).matches(TEXT_SEPARATING_ELEMENTS) ? ' ' : '');
            continue;
        }

        const parent = node.parentElement as Element;

        if (parent.closest('script, style') !== null) {
            continue;
        }

        const textBlock = parent.closest(TEXT_SEPARATING_ELEMENTS);
        append((textBlock === previousTextBlock ? '' : ' ') + (node as Text).data);
        previousTextBlock = textBlock;
    }

    return text;
}

/**
 * @private
 * @sw-package discovery
 */
function formatComponentName(component: string): string {
    const parts = component.split(':');

    return parts[parts.length - 1] || component;
}
