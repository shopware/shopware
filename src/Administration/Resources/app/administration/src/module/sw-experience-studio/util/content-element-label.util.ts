import type {
    ContentSystemElementTypeProperty,
    ContentSystemElementTypeSpecification,
} from 'src/core/service/api/content-system-element-type.api.service';
import type { ContentSystemInlineMappingToken } from 'src/core/service/api/content-system-mapping-candidate.api.service';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import { getPropertyControlType, resolveTranslatableEntry } from './element-settings.util';
import type { MappingScope } from './element-mapping.util';
import { replaceInlineMappingTokens } from './inline-mapping.util';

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
 * Names an element instance in editor UIs: the content of the type's preview property, else an authored name,
 * else `fallback`. Every segment text is plain text from untrusted author content, so render it as text or escape it.
 *
 * `tokens` are the spans in the text of `getInlineMappingPreviewText`, parsed by the server or provisional until it
 * answers; without them that text stays as authored. Like in the storefront, a valid token is replaced, here by a mapping segment named by
 * `resolveMappingLabel` from its path and scope or else by its path, a malformed token is removed, and a token inside markup stays text.
 *
 * A translatable value is read like the storefront serves it, along `languageIdChain` from the selected language on.
 * A translatable value in no valid stored shape throws, see `resolveTranslatableEntry`.
 *
 * @private
 * @sw-package discovery
 */
export function getContentElementLabelSegments(
    element: ContentElementNode,
    elementType: LabelledElementType | null | undefined,
    languageIdChain: string[],
    {
        fallback,
        resolveMappingLabel = (path) => path,
        tokens = [],
    }: {
        fallback?: string;
        resolveMappingLabel?: MappingLabelResolver;
        tokens?: ContentSystemInlineMappingToken[];
    } = {},
): ContentElementLabelSegment[] {
    if (elementType?.previewProperty) {
        const preview = servedValue(element, elementType, languageIdChain, elementType.previewProperty);
        const previewSegments =
            typeof preview === 'string'
                ? toPreviewSegments(
                      preview,
                      elementType.properties?.[elementType.previewProperty],
                      tokens,
                      resolveMappingLabel,
                  )
                : [];

        if (previewSegments.length > 0) {
            return previewSegments;
        }
    }

    const nameKeys = [
        'name',
        'label',
        'title',
    ].filter((key) => key !== elementType?.previewProperty);

    for (const key of nameKeys) {
        const candidate = servedValue(element, elementType, languageIdChain, key);

        if (typeof candidate === 'string' && candidate.trim() !== '') {
            return [{ kind: 'text', text: candidate }];
        }
    }

    return [{ kind: 'text', text: fallback ?? formatComponentName(element.component) }];
}

/**
 * The preview text whose inline mapping tokens only the server can tell, or `null` when it holds none.
 * A translatable value in no valid stored shape throws, see `resolveTranslatableEntry`.
 *
 * @private
 * @sw-package discovery
 */
export function getInlineMappingPreviewText(
    element: ContentElementNode,
    elementType: LabelledElementType | null | undefined,
    languageIdChain: string[],
): string | null {
    const previewProperty = elementType?.previewProperty;

    if (!previewProperty || !elementType.properties?.[previewProperty]?.inlineMappable) {
        return null;
    }

    const preview = servedValue(element, elementType, languageIdChain, previewProperty);

    return typeof preview === 'string' && preview.includes('{{') && preview.includes('map:') ? preview : null;
}

/** The authored value of a property as the storefront serves it, read along the languages when it is translatable. */
function servedValue(
    element: ContentElementNode,
    elementType: LabelledElementType | null | undefined,
    languageIdChain: string[],
    key: string,
): unknown {
    const value = element.properties?.[key];

    return elementType?.properties?.[key]?.translatable === true ? servedEntry(value, languageIdChain) : value;
}

/**
 * The entry of a language map the storefront would serve: the first one present along the chain.
 * A present entry wins even when it is empty.
 */
function servedEntry(value: unknown, languageIdChain: string[]): unknown {
    return languageIdChain
        .map((languageId) => resolveTranslatableEntry(value, languageId))
        .find((entry) => entry !== undefined);
}

/** Whether the stored value of a string property is HTML: it is edited as rich text or rendered as such. */
function holdsHtml(property: ContentSystemElementTypeProperty | undefined): boolean {
    return property !== undefined && (property.inlineMappable || getPropertyControlType(property) === 'richtext');
}

/** Reduces an authored value to one capped line of plain text, with its inline mapping tokens resolved. */
function toPreviewSegments(
    value: string,
    property: ContentSystemElementTypeProperty | undefined,
    tokens: ContentSystemInlineMappingToken[],
    resolveMappingLabel: MappingLabelResolver,
): ContentElementLabelSegment[] {
    const segments: ContentElementLabelSegment[] =
        property?.inlineMappable === true && tokens.length > 0
            ? toMappedSegments(value, tokens, resolveMappingLabel)
            : [
                  { kind: 'text', text: toLine(value, property) },
              ];

    return capSegments(segments.filter((segment) => segment.text !== ''));
}

function toLine(value: string, property: ContentSystemElementTypeProperty | undefined): string {
    const text = holdsHtml(property) ? htmlToText(value) : value.trimStart().slice(0, PREVIEW_TEXT_MAX_LENGTH);

    return collapseWhitespace(text);
}

function collapseWhitespace(text: string): string {
    return text.replace(/\s+/g, ' ').trim();
}

/**
 * Applies the token spans to the raw HTML, where the server reports them, and splits the resulting line at the valid
 * tokens. A text marker carries each of them through the HTML parser: unlike an element it cannot change the document
 * where the browser and the server disagree about markup, and the id created here cannot occur in the authored text.
 */
function toMappedSegments(
    html: string,
    tokens: ContentSystemInlineMappingToken[],
    resolveMappingLabel: MappingLabelResolver,
): ContentElementLabelSegment[] {
    const markerId = Shopware.Utils.createId();
    const markedHtml = replaceInlineMappingTokens(html, tokens, (token, index) => {
        if (token.malformed) {
            return '';
        }

        return token.insideMarkup ? token.match : `{{${markerId}:${index}}}`;
    });

    // Splitting at a capturing pattern puts the captured token index between the texts.
    return collapseWhitespace(htmlToText(markedHtml))
        .split(new RegExp(`\\{\\{${markerId}:(\\d+)\\}\\}`))
        .map((part, position) =>
            position % 2 === 0
                ? { kind: 'text', text: part }
                : { kind: 'mapping', text: mappingLabel(tokens[Number(part)], resolveMappingLabel) },
        );
}

/** Names a mapping by its path when its label is blank, so no mapping disappears from the line. */
function mappingLabel({ path, scope }: ContentSystemInlineMappingToken, resolveMappingLabel: MappingLabelResolver): string {
    const label = resolveMappingLabel(path, scope);

    return label.trim() === '' ? path : label;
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
        // Collapsed first, so the bound cannot cut a token marker behind a run of whitespace within the visible label.
        const collapsed = piece.replace(/\s+/g, ' ').slice(0, PREVIEW_TEXT_MAX_LENGTH);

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
