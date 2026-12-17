import type { ContentElementNode } from 'src/core/service/content-element.types';
import { getContentElementLabelSegments } from '../content-element-label.util';

const SYSTEM_LANGUAGE_ID = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';
const GERMAN_LANGUAGE_ID = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

const MALFORMED_LANGUAGE_MAP_MESSAGE = /must be undefined or a non-empty language map of primitive values/;
const MALFORMED_LANGUAGE_MAPS: Array<[string, unknown]> = [
    ['a bare string', 'Hello'],
    ['an empty map', {}],
    ['null', null],
    ['a list', ['Hello']],
    ['a null entry', { [SYSTEM_LANGUAGE_ID]: null }],
    ['a null entry of another language', { [SYSTEM_LANGUAGE_ID]: 'Hello', [GERMAN_LANGUAGE_ID]: null }],
];

type ElementType = Parameters<typeof getContentElementLabelSegments>[1];

function labelTranslatable(key: string, value: unknown, previewProperty?: string) {
    const element: ContentElementNode = { id: 'element', component: 'Sw:Text', properties: { [key]: value } };
    const elementType = { properties: { [key]: { translatable: true } }, previewProperty } as unknown as ElementType;

    return getContentElementLabelSegments(element, elementType, [SYSTEM_LANGUAGE_ID], { fallback: 'Text type' });
}

/**
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932#discussion_r4961468920
 */
describe('module/sw-experience-studio/util/content-element-label.util malformed language maps', () => {
    describe.each([
        'name',
        'label',
        'title',
    ])('on the declared translatable %s', (key) => {
        /** @behavior */
        it.each(MALFORMED_LANGUAGE_MAPS)('throws for %s', (_case, value) => {
            expect(() => labelTranslatable(key, value)).toThrow(MALFORMED_LANGUAGE_MAP_MESSAGE);
        });
    });

    /** @behavior */
    it.each(MALFORMED_LANGUAGE_MAPS)('throws for %s on the preview property', (_case, value) => {
        expect(() => labelTranslatable('text', value, 'text')).toThrow(MALFORMED_LANGUAGE_MAP_MESSAGE);
    });
});
