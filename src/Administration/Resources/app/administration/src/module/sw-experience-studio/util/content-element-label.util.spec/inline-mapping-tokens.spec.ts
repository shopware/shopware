import type { ContentElementNode } from 'src/core/service/content-element.types';
import { getContentElementLabelSegments, PREVIEW_LABEL_MAX_LENGTH } from '../content-element-label.util';

const SYSTEM_LANGUAGE_ID = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';
const MAPPABLE_TEXT = { type: 'string', translatable: false, inlineMappable: true, adminUI: null };
const RICH_TEXT = { type: 'string', translatable: false, adminUI: { component: 'text-editor' } };

type ElementType = Parameters<typeof getContentElementLabelSegments>[1];

function elementType(declaration: Record<string, unknown>): ElementType {
    return { properties: { text: declaration }, previewProperty: 'text' } as unknown as ElementType;
}

function textElement(text: string): ContentElementNode {
    return { id: 'text', component: 'Sw:Text', properties: { text } };
}

function resolveMappingLabel(path: string): string {
    return path === 'product.name' ? 'Product name' : path;
}

function segmentsOf(text: string, declaration: Record<string, unknown> = MAPPABLE_TEXT) {
    return getContentElementLabelSegments(textElement(text), elementType(declaration), SYSTEM_LANGUAGE_ID, {
        fallback: 'Text type',
        resolveMappingLabel,
    });
}

describe('module/sw-experience-studio/util/content-element-label.util inline mapping tokens', () => {
    it('splits the tokens of an inline-mappable property into mappings named by the resolver', () => {
        expect(segmentsOf('<p>Buy the {{map:product.name}} and {{ map:product.price }}</p>')).toEqual([
            { kind: 'text', text: 'Buy the ' },
            { kind: 'mapping', text: 'Product name' },
            { kind: 'text', text: ' and ' },
            { kind: 'mapping', text: 'product.price' },
        ]);
    });

    it('names a token by its path without a resolver', () => {
        expect(
            getContentElementLabelSegments(
                textElement('{{map:product.name}}'),
                elementType(MAPPABLE_TEXT),
                SYSTEM_LANGUAGE_ID,
            ),
        ).toEqual([{ kind: 'mapping', text: 'product.name' }]);
    });

    it('passes the scope of each token to the resolver, with the path after the item marker', () => {
        const resolve = jest.fn((path: string, scope: string) => `${scope}:${path}`);

        expect(
            getContentElementLabelSegments(
                textElement('{{ map:item@product.name }} in {{map:category.name}}'),
                elementType(MAPPABLE_TEXT),
                SYSTEM_LANGUAGE_ID,
                { resolveMappingLabel: resolve },
            ),
        ).toEqual([
            { kind: 'mapping', text: 'item:product.name' },
            { kind: 'text', text: ' in ' },
            { kind: 'mapping', text: 'root:category.name' },
        ]);
    });

    it.each(['{{map:}}', '{{ map: }}'])('keeps the token %j without a path as text', (token) => {
        expect(segmentsOf(`Before ${token} after`)).toEqual([{ kind: 'text', text: `Before ${token} after` }]);
    });

    it('keeps tokens as text in a property that does not allow inline mapping', () => {
        expect(segmentsOf('<p>{{map:product.name}}</p>', RICH_TEXT)).toEqual([
            { kind: 'text', text: '{{map:product.name}}' },
        ]);
    });

    it('falls back to the type label for a value without text', () => {
        expect(segmentsOf('<p> </p>')).toEqual([{ kind: 'text', text: 'Text type' }]);
    });

    it('counts the resolved names against the maximum length and cuts inside a name', () => {
        const text = 'a'.repeat(PREVIEW_LABEL_MAX_LENGTH - 5);

        expect(segmentsOf(`${text}{{map:product.name}}`)).toEqual([
            { kind: 'text', text },
            { kind: 'mapping', text: 'Produ' },
            { kind: 'text', text: '…' },
        ]);
    });

    it('leaves no space before the ellipsis when the cut falls right before a name', () => {
        const text = 'a'.repeat(PREVIEW_LABEL_MAX_LENGTH - 1);

        expect(segmentsOf(`${text} {{map:product.name}}`)).toEqual([{ kind: 'text', text: `${text}…` }]);
    });

    it('keeps a name that fits exactly and cuts the text after it', () => {
        const text = 'a'.repeat(PREVIEW_LABEL_MAX_LENGTH - 'Product name'.length);

        expect(segmentsOf(`${text}{{map:product.name}} more`)).toEqual([
            { kind: 'text', text },
            { kind: 'mapping', text: 'Product name' },
            { kind: 'text', text: '…' },
        ]);
    });
});
