/**
 * Converts between the two representations of an inline-mapped text.
 *
 * Storage holds tokens — `<p>Buy the {{map:product.name}} today.</p>` — because the server expands them at render
 * time and a token is the only form that survives a round trip through the layout JSON. The editor holds nodes —
 * `<p>Buy the <span data-sw-map="product.name">Product name</span> today.</p>` — because a token typed as text is
 * editable one character at a time, which lets an author break it into something that silently stops resolving. A
 * token for the current item of a repeated slot, `{{map:item@product.name}}`, becomes a node that additionally carries
 * `data-sw-map-scope="item"`; the scope comes from the server's parse result, never from the token text.
 *
 * Both directions live here rather than in the component so the round-trip property is testable on its own. That
 * property is the thing most likely to break without anyone noticing: a conversion that loses a token turns a mapped
 * text into a literal one on the next keystroke.
 *
 * @private
 * @sw-package discovery
 */

import type { ContentSystemInlineMappingToken } from 'src/core/service/api/content-system-mapping-candidate.api.service';
import type { MappingScope } from './element-mapping.util';

type InlineMappingEditorValue = {
    html: string;
    addedParagraph: boolean;
};

/**
 * @private
 */
export const MAPPING_TOKEN_ATTRIBUTE = 'data-sw-map';

/**
 * Present on a chip for the current item only, so the markup of a root chip stays what it always was.
 *
 * @private
 */
export const MAPPING_TOKEN_SCOPE_ATTRIBUTE = 'data-sw-map-scope';

/**
 * @private
 */
export const MAPPING_TOKEN_NODE_NAME = 'mappingToken';

/**
 * The key a chip's canonical token text is known under. A root and an item chip may name the same path.
 *
 * @private
 */
export function getMappingTokenKey(scope: MappingScope, path: string): string {
    return `${scope}:${path}`;
}

/**
 * The elements tiptap's schema treats as blocks. Only used to decide whether a value already has a block structure,
 * so an unrecognised tag counts as inline and gets wrapped, which is the safe direction.
 *
 * @private
 */
const BLOCK_TAGS = new Set([
    'ADDRESS',
    'ARTICLE',
    'ASIDE',
    'BLOCKQUOTE',
    'DETAILS',
    'DIV',
    'DL',
    'FIELDSET',
    'FIGCAPTION',
    'FIGURE',
    'FOOTER',
    'FORM',
    'H1',
    'H2',
    'H3',
    'H4',
    'H5',
    'H6',
    'HEADER',
    'HR',
    'LI',
    'MAIN',
    'NAV',
    'OL',
    'P',
    'PRE',
    'SECTION',
    'TABLE',
    'UL',
]);

/**
 * Stored text to editor markup and the ownership of its paragraph wrapper. The caller retains that ownership
 * while editing, rather than inferring it from the HTML emitted by the editor.
 *
 * Valid server-parsed tokens outside markup become nodes. Recognition comes from the PHP parser,
 * not from the selectable candidate catalogue: a token stays editable when its label is unavailable, and the node
 * falls back to showing its path. Malformed tokens stay visible as text, with markup characters escaped so they
 * cannot create editor elements. Candidate availability controls insertion and resolution, not recognition.
 *
 * @private
 */
export function tokensToEditorHtml(text: string, tokens: ContentSystemInlineMappingToken[]): InlineMappingEditorValue {
    const substituted = replaceInlineMappingTokens(text, tokens, (token) => {
        if (token.insideMarkup) {
            return token.match;
        }

        const replacement = document.createElement('span');

        if (token.malformed) {
            replacement.textContent = token.match;

            return replacement.innerHTML;
        }

        replacement.setAttribute(MAPPING_TOKEN_ATTRIBUTE, token.path);
        if (token.scope === 'item') {
            replacement.setAttribute(MAPPING_TOKEN_SCOPE_ATTRIBUTE, token.scope);
        }

        return replacement.outerHTML;
    });

    return ensureBlockLevel(substituted);
}

/**
 * Replaces the server-parsed token spans of a stored text. `replace` receives the token and its index in `tokens`.
 * A span that does not hold its own `match` belongs to another text and leaves the text as it is.
 *
 * @private
 */
export function replaceInlineMappingTokens(
    text: string,
    tokens: ContentSystemInlineMappingToken[],
    replace: (token: ContentSystemInlineMappingToken, index: number) => string,
): string {
    let replaced = '';
    let cursor = 0;

    tokens.forEach((token, index) => {
        const start = utf8ByteOffsetToUtf16Index(text, token.offset);
        const end = start + token.match.length;

        if (start < cursor || text.slice(start, end) !== token.match) {
            return;
        }

        replaced += text.slice(cursor, start) + replace(token, index);
        cursor = end;
    });

    return replaced + text.slice(cursor);
}

/**
 * PHP reports byte offsets while JavaScript string operations use UTF-16 code units. Convert the server span before
 * slicing, preserving correct positions when authored text before a token contains non-ASCII characters.
 *
 * @private
 */
function utf8ByteOffsetToUtf16Index(text: string, byteOffset: number): number {
    let bytes = 0;
    let codeUnits = 0;

    while (codeUnits < text.length && bytes < byteOffset) {
        const codePoint = text.codePointAt(codeUnits);
        if (codePoint === undefined) {
            return -1;
        }

        bytes += codePoint <= 0x7f ? 1 : codePoint <= 0x7ff ? 2 : codePoint <= 0xffff ? 3 : 4;
        codeUnits += codePoint > 0xffff ? 2 : 1;
    }

    return bytes === byteOffset ? codeUnits : -1;
}

/**
 * Wraps a value that has no block structure in a paragraph.
 *
 * tiptap's document schema is `block+`, so it puts top-level inline content into a paragraph when it parses. That
 * makes an unwrapped value fail the round trip `mt-text-editor` checks on mount, and the editor answers a failed
 * round trip by locking itself behind a "review these changes" gate. The beautified diff renders the added `<p>` as
 * an empty line before the content, which reads as a stray empty paragraph.
 *
 * A text consisting of one inline mapping token may be stored as a bare token with nothing around it. An empty
 * value has the same problem, since `''` parses to one empty paragraph.
 *
 * This only normalises on the way *into* the editor. Storage is left alone until the author actually edits, because
 * rewriting a value on mere page load would mark the layout dirty for anyone who merely looked at it — and when they
 * do edit, the recorded wrapper ownership lets `bareStoredValue()` remove only an editor-added token wrapper.
 *
 * A value that mixes bare text with block elements is left untouched. tiptap may still restructure it, but that is
 * true of any markup this editor is given and is not specific to mapping; guessing at a correct block split would
 * risk changing the author's meaning.
 *
 * @private
 */
function ensureBlockLevel(html: string): InlineMappingEditorValue {
    if (html.trim() === '') {
        return { html: '<p></p>', addedParagraph: true };
    }

    const document = new DOMParser().parseFromString(`<body>${html}</body>`, 'text/html');
    const hasBlock = Array.from(document.body.children).some((child) => BLOCK_TAGS.has(child.tagName));

    return { html: hasBlock ? html : `<p>${html}</p>`, addedParagraph: !hasBlock };
}

/**
 * Editor markup to stored text.
 *
 * The walk goes through `DOMParser` rather than a regex over the string. The input is browser-produced markup with
 * arbitrary attribute order and nesting, and a regex over it works right up until an author pastes from Word.
 *
 * `canonicalTokens` is keyed by `getMappingTokenKey()`. A node whose key is absent is unwrapped to its text rather
 * than dropped, because losing the author's words is a worse outcome than losing the mapping.
 *
 * @private
 */
export function editorHtmlToTokens(
    html: string,
    canonicalTokens: ReadonlyMap<string, string>,
    addedParagraph = false,
): string {
    const document = new DOMParser().parseFromString(`<body>${html}</body>`, 'text/html');
    const nodes = Array.from(document.body.querySelectorAll(`span[${MAPPING_TOKEN_ATTRIBUTE}]`));

    for (const node of nodes) {
        const path = node.getAttribute(MAPPING_TOKEN_ATTRIBUTE) ?? '';
        const scope = node.getAttribute(MAPPING_TOKEN_SCOPE_ATTRIBUTE) === 'item' ? 'item' : 'root';
        const replacement = canonicalTokens.get(getMappingTokenKey(scope, path)) ?? node.textContent ?? '';

        node.replaceWith(document.createTextNode(replacement));
    }

    return bareStoredValue(document.body, canonicalTokens, addedParagraph) ?? document.body.innerHTML;
}

/**
 * Removes an empty document's paragraph or a recorded editor-added wrapper around a single token.
 *
 * tiptap cannot represent either shape without a block, and storing the block it invents changes what renders:
 *
 * - **Nothing but one mapping token.** A mapped value carries the markup it was authored with — a category
 *   description is a heading and several paragraphs — and the renderer puts it where the token stood. Inside a `<p>`
 *   that nests blocks in a paragraph, which no browser accepts: the parser closes the paragraph before the first
 *   block and leaves an empty one behind, visible as a blank gap above the mapped content. The bare token renders
 *   without an additional paragraph wrapper.
 * - **Nothing at all.** An empty document serializes to `<p></p>`, so storing it verbatim leaves a paragraph in the
 *   rendered page that an author has no way to remove — erasing the text is the one gesture available, and it is
 *   already the gesture that produced this. Emptying the editor must empty the property.
 *
 * A token-only paragraph is unwrapped only when its caller recorded that `ensureBlockLevel()` added the wrapper
 * on load. Without that information, preserve the paragraph. Emptying the editor still clears the value regardless
 * of wrapper ownership.
 *
 * Deliberately narrow. Anything the author added — a second block (two empty paragraphs are spacing they typed),
 * text beside the token, a mark on the chip, an alignment on the paragraph — means the paragraph is theirs and is
 * kept, and a mapped value with block markup inside such a text is a shape only they can resolve.
 *
 * @private
 */
function bareStoredValue(
    body: HTMLElement,
    canonicalTokens: ReadonlyMap<string, string>,
    addedParagraph: boolean,
): string | null {
    const paragraph = loneBareParagraph(body);

    if (paragraph === null) {
        return null;
    }

    const text = (paragraph.textContent ?? '').trim();

    // A trailing `<br>` is how ProseMirror keeps an empty paragraph selectable, not content the author put there.
    if (text === '' && Array.from(paragraph.children).every((child) => child.tagName === 'BR')) {
        return '';
    }

    if (!addedParagraph || !Array.from(paragraph.childNodes).every((node) => node.nodeType === Node.TEXT_NODE)) {
        return null;
    }

    return Array.from(canonicalTokens.values()).find((canonicalToken) => canonicalToken === text) ?? null;
}

/**
 * The document's whole content as a single unadorned paragraph, or null when it is anything else.
 *
 * @private
 */
function loneBareParagraph(body: HTMLElement): HTMLElement | null {
    const content = Array.from(body.childNodes).filter(
        (node) => node.nodeType !== Node.TEXT_NODE || (node.textContent ?? '').trim() !== '',
    );

    if (content.length !== 1) {
        return null;
    }

    const [only] = content;

    if (!(only instanceof HTMLElement) || only.tagName !== 'P' || only.attributes.length > 0) {
        return null;
    }

    return only;
}
