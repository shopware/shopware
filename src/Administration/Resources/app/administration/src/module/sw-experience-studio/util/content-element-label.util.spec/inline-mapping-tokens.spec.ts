import type { ContentElementNode } from 'src/core/service/content-element.types';
import type { ContentSystemInlineMappingToken } from 'src/core/service/api/content-system-mapping-candidate.api.service';
import {
    getContentElementLabelSegments,
    getInlineMappingPreviewText,
    PREVIEW_LABEL_MAX_LENGTH,
} from '../content-element-label.util';
import { serverTokens, validToken } from './server-tokens';

const SYSTEM_LANGUAGE_ID = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';
const GERMAN_LANGUAGE_ID = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
const MAPPABLE_TEXT = { type: 'string', translatable: false, inlineMappable: true, adminUI: null };
const RICH_TEXT = { type: 'string', translatable: false, adminUI: { component: 'text-editor' } };
const TOKEN = '{{map:product.name}}';

type ElementType = Parameters<typeof getContentElementLabelSegments>[1];

function elementType(declaration: Record<string, unknown>): ElementType {
    return { properties: { text: declaration }, previewProperty: 'text' } as unknown as ElementType;
}

function textElement(text: unknown): ContentElementNode {
    return { id: 'text', component: 'Sw:Text', properties: { text } } as ContentElementNode;
}

function resolveMappingLabel(path: string): string {
    return path === 'product.name' ? 'Product name' : path;
}

function segmentsOf(
    text: string,
    tokens: ContentSystemInlineMappingToken[] | undefined,
    declaration: Record<string, unknown> = MAPPABLE_TEXT,
) {
    return getContentElementLabelSegments(textElement(text), elementType(declaration), [SYSTEM_LANGUAGE_ID], {
        fallback: 'Text type',
        resolveMappingLabel,
        tokens,
    });
}

/**
 * The label names exactly the tokens the server expands, so the tree agrees with what the storefront renders.
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932#discussion_r4961468897
 */
describe('module/sw-experience-studio/util/content-element-label.util inline mapping tokens', () => {
    /** @behavior */
    it.each([
        [
            'two tokens',
            '<p>Buy the {{map:product.name}} and {{ map:product.price }}</p>',
            [
                { kind: 'text', text: 'Buy the ' },
                { kind: 'mapping', text: 'Product name' },
                { kind: 'text', text: ' and ' },
                { kind: 'mapping', text: 'product.price' },
            ],
        ],
        [
            'a token inside inline markup',
            '<p>Buy <strong>{{map:product.name}}</strong> now</p>',
            [
                { kind: 'text', text: 'Buy ' },
                { kind: 'mapping', text: 'Product name' },
                { kind: 'text', text: ' now' },
            ],
        ],
        [
            'tokens behind multibyte characters',
            '<p>Größe 🙂 {{map:product.name}} für {{map:product.price}}</p>',
            [
                { kind: 'text', text: 'Größe 🙂 ' },
                { kind: 'mapping', text: 'Product name' },
                { kind: 'text', text: ' für ' },
                { kind: 'mapping', text: 'product.price' },
            ],
        ],
    ])('splits %s into mappings named by the resolver', (_label, text, segments) => {
        expect(segmentsOf(text, serverTokens(text))).toEqual(segments);
    });

    /** @characterization */
    it('names a token by its path without a resolver', () => {
        expect(
            getContentElementLabelSegments(textElement(TOKEN), elementType(MAPPABLE_TEXT), [SYSTEM_LANGUAGE_ID], {
                tokens: serverTokens(TOKEN),
            }),
        ).toEqual([{ kind: 'mapping', text: 'product.name' }]);
    });

    /** @behavior */
    it('passes the scope of each token to the resolver', () => {
        const text = '{{ map:item@product.name }} in {{map:category.name}}';
        const resolve = jest.fn((path: string, scope: string) => `${scope}:${path}`);

        expect(
            getContentElementLabelSegments(textElement(text), elementType(MAPPABLE_TEXT), [SYSTEM_LANGUAGE_ID], {
                resolveMappingLabel: resolve,
                tokens: [
                    validToken(text, '{{ map:item@product.name }}', 'product.name', 'item'),
                    validToken(text, '{{map:category.name}}', 'category.name'),
                ],
            }),
        ).toEqual([
            { kind: 'mapping', text: 'item:product.name' },
            { kind: 'text', text: ' in ' },
            { kind: 'mapping', text: 'root:category.name' },
        ]);
    });

    /** @behavior */
    it.each(['', ' '])('names a token by its path when the resolved label is %j', (label) => {
        expect(
            getContentElementLabelSegments(textElement(TOKEN), elementType(MAPPABLE_TEXT), [SYSTEM_LANGUAGE_ID], {
                resolveMappingLabel: () => label,
                tokens: serverTokens(TOKEN),
            }),
        ).toEqual([{ kind: 'mapping', text: 'product.name' }]);
    });

    /** @behavior */
    it.each([
        '<p>Before {{ map:product }} after</p>',
        '<p>Before {{ map:not valid!! }} after</p>',
        '<textarea>Before {{map:product}} after</textarea>',
    ])('removes the malformed token of %j', (text) => {
        expect(segmentsOf(text, serverTokens(text))).toEqual([{ kind: 'text', text: 'Before after' }]);
    });

    /** @behavior */
    it('falls back to the type label for a value that holds only a malformed token', () => {
        const text = '<p>{{map:}}</p>';

        expect(segmentsOf(text, serverTokens(text))).toEqual([{ kind: 'text', text: 'Text type' }]);
    });

    /** @behavior */
    it.each([
        ['the type label', {}, 'Text type'],
        ['another authored name', { label: 'Authored label' }, 'Authored label'],
    ])(
        'shows %s instead of the raw title when the title is the preview and holds only a malformed token',
        (_case, names, label) => {
            const title = '<p>{{map:}}</p>';
            const element = { id: 'text', component: 'Sw:Text', properties: { title, ...names } } as ContentElementNode;
            const type = { properties: { title: MAPPABLE_TEXT }, previewProperty: 'title' } as unknown as ElementType;

            expect(
                getContentElementLabelSegments(element, type, [SYSTEM_LANGUAGE_ID], {
                    fallback: 'Text type',
                    tokens: serverTokens(title),
                }),
            ).toEqual([{ kind: 'text', text: label }]);
        },
    );

    /** @behavior */
    it.each([
        ['a token in a textarea', '<textarea>{{map:product.name}}</textarea>', TOKEN],
        ['a token after a stray angle bracket', '3 < 5 {{map:product.name}}', `3 < 5 ${TOKEN}`],
        ['entity-encoded braces', '<p>&#123;&#123;map:product.name&#125;&#125;</p>', TOKEN],
    ])('keeps %s as text', (_label, text, label) => {
        expect(segmentsOf(text, serverTokens(text))).toEqual([{ kind: 'text', text: label }]);
    });

    /** @behavior */
    it('keeps partly entity-encoded braces as text next to a token', () => {
        const text = '<p>&#123;&#123;map:product.name}} and {{map:product.price}}</p>';

        expect(segmentsOf(text, serverTokens(text))).toEqual([
            { kind: 'text', text: `${TOKEN} and ` },
            { kind: 'mapping', text: 'product.price' },
        ]);
    });

    /** @behavior */
    it('does not read the text left by a removed token as a token', () => {
        const text = '<p>{{ma{{map:}}p:product.name}}</p>';

        expect(segmentsOf(text, serverTokens(text))).toEqual([{ kind: 'text', text: TOKEN }]);
    });

    /** @behavior */
    it.each([
        ['an attribute', '<a title="{{map:product.name}}">Link</a>', 'Link'],
        // The server ends the comment at the first `>`, the browser does not.
        ['a comment', '<!-- > {{map:product.name}} --> Visible', 'Visible'],
    ])('shows nothing of a token in %s', (_label, text, label) => {
        expect(segmentsOf(text, serverTokens(text))).toEqual([{ kind: 'text', text: label }]);
    });

    /** @behavior */
    it('keeps authored text that resembles the internal token markers', () => {
        const text = '<p>{{0}} {{abc:0}} {{map:product.name}}</p>';

        expect(segmentsOf(text, serverTokens(text))).toEqual([
            { kind: 'text', text: '{{0}} {{abc:0}} ' },
            { kind: 'mapping', text: 'Product name' },
        ]);
    });

    /** @behavior */
    it.each([
        ['without tokens', undefined],
        ['with an empty server answer', []],
    ])('shows the text as authored %s', (_label, tokens) => {
        expect(segmentsOf(`<p>Buy ${TOKEN}</p>`, tokens)).toEqual([{ kind: 'text', text: `Buy ${TOKEN}` }]);
    });

    /** @characterization */
    it('keeps tokens as text in a property that does not allow inline mapping', () => {
        expect(segmentsOf(TOKEN, serverTokens(TOKEN), RICH_TEXT)).toEqual([{ kind: 'text', text: TOKEN }]);
    });

    /** @characterization */
    it('falls back to the type label for a value without text', () => {
        expect(segmentsOf('<p> </p>', [])).toEqual([{ kind: 'text', text: 'Text type' }]);
    });

    /** @characterization */
    it('counts the resolved names against the maximum length and cuts inside a name', () => {
        const start = 'a'.repeat(PREVIEW_LABEL_MAX_LENGTH - 5);
        const text = `${start}${TOKEN}`;

        expect(segmentsOf(text, [validToken(text, TOKEN, 'product.name')])).toEqual([
            { kind: 'text', text: start },
            { kind: 'mapping', text: 'Produ' },
            { kind: 'text', text: '…' },
        ]);
    });

    /** @characterization */
    it('leaves no space before the ellipsis when the cut falls right before a name', () => {
        const start = 'a'.repeat(PREVIEW_LABEL_MAX_LENGTH - 1);
        const text = `${start} ${TOKEN}`;

        expect(segmentsOf(text, [validToken(text, TOKEN, 'product.name')])).toEqual([{ kind: 'text', text: `${start}…` }]);
    });

    /** @characterization */
    it('keeps a name that fits exactly and cuts the text after it', () => {
        const start = 'a'.repeat(PREVIEW_LABEL_MAX_LENGTH - 'Product name'.length);
        const text = `${start}${TOKEN} more`;

        expect(segmentsOf(text, [validToken(text, TOKEN, 'product.name')])).toEqual([
            { kind: 'text', text: start },
            { kind: 'mapping', text: 'Product name' },
            { kind: 'text', text: '…' },
        ]);
    });

    /** @behavior */
    it('shows no cut marker for a token behind a long run of whitespace', () => {
        // The marker would start just before the bound of the collected text.
        const text = `a${' '.repeat(9990)}${TOKEN}`;

        expect(segmentsOf(text, [validToken(text, TOKEN, 'product.name')])).toEqual([
            { kind: 'text', text: 'a ' },
            { kind: 'mapping', text: 'Product name' },
        ]);
    });
});

/**
 * Only a text that can hold tokens is sent to the server.
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932#discussion_r4961468897
 */
describe('module/sw-experience-studio/util/content-element-label.util getInlineMappingPreviewText', () => {
    const previewTextOf = (text: unknown, declaration: Record<string, unknown> = MAPPABLE_TEXT) =>
        getInlineMappingPreviewText(textElement(text), elementType(declaration), [
            GERMAN_LANGUAGE_ID,
            SYSTEM_LANGUAGE_ID,
        ]);

    /** @behavior */
    it('returns the raw text of an inline-mappable preview property', () => {
        expect(previewTextOf(`<p>${TOKEN}</p>`)).toBe(`<p>${TOKEN}</p>`);
    });

    /** @behavior */
    it('returns the entry the label shows for a translatable property', () => {
        const declaration = { ...MAPPABLE_TEXT, translatable: true };

        expect(previewTextOf({ [GERMAN_LANGUAGE_ID]: `Kauf ${TOKEN}`, [SYSTEM_LANGUAGE_ID]: TOKEN }, declaration)).toBe(
            `Kauf ${TOKEN}`,
        );
        expect(previewTextOf({ [SYSTEM_LANGUAGE_ID]: TOKEN }, declaration)).toBe(TOKEN);
    });

    /** @behavior */
    it('throws on a malformed language map instead of hiding it', () => {
        expect(() => previewTextOf(TOKEN, { ...MAPPABLE_TEXT, translatable: true })).toThrow();
    });

    /** @behavior */
    it.each([
        ['a text without braces', 'map:product.name'],
        ['a text without the mapping prefix', '{{product.name}}'],
        ['a missing value', undefined],
        ['a value that is no text', 42],
    ])('returns nothing for %s', (_label, text) => {
        expect(previewTextOf(text)).toBeNull();
    });

    /** @behavior */
    it('returns nothing for a property that does not allow inline mapping', () => {
        expect(previewTextOf(TOKEN, RICH_TEXT)).toBeNull();
    });

    /** @behavior */
    it.each([
        ['an unknown type', null],
        ['a type without preview property', { properties: { text: MAPPABLE_TEXT } } as unknown as ElementType],
        ['an undeclared preview property', { previewProperty: 'text' } as unknown as ElementType],
    ])('returns nothing for %s', (_label, type) => {
        expect(getInlineMappingPreviewText(textElement(TOKEN), type, [SYSTEM_LANGUAGE_ID])).toBeNull();
    });
});
