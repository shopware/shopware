import type { ContentElementNode } from 'src/core/service/content-element.types';
import { getContentElementLabelSegments } from '../content-element-label.util';

const SYSTEM_LANGUAGE_ID = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';
const GERMAN_LANGUAGE_ID = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
const AUSTRIAN_LANGUAGE_ID = 'b1b2c3d4e5f60718293a4b5c6d7e8f90';
const CHAIN_WITH_PARENT = [AUSTRIAN_LANGUAGE_ID, GERMAN_LANGUAGE_ID, SYSTEM_LANGUAGE_ID];
const CHAIN_WITHOUT_PARENT = [AUSTRIAN_LANGUAGE_ID, SYSTEM_LANGUAGE_ID];

type ElementType = Parameters<typeof getContentElementLabelSegments>[1];

/**
 * The label reads a translatable value like the storefront serves it: selected, parent, system language.
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932#discussion_r4961468908
 */
describe.each([
    ['preview property', 'text', 'text'],
    ['name', 'name', undefined],
])('module/sw-experience-studio/util/content-element-label.util language chain of the %s', (_case, key, previewProperty) => {
    function labelOf(entries: Record<string, string>, languageIdChain: string[]): string {
        const element: ContentElementNode = { id: 'element', component: 'Sw:Text', properties: { [key]: entries } };
        const elementType = { properties: { [key]: { translatable: true } }, previewProperty } as unknown as ElementType;

        return getContentElementLabelSegments(element, elementType, languageIdChain, { fallback: 'Text type' })
            .map((segment) => segment.text)
            .join('');
    }

    /** @behavior */
    it('serves the selected entry before the parent and system entries', () => {
        const entries = {
            [SYSTEM_LANGUAGE_ID]: 'Hello',
            [GERMAN_LANGUAGE_ID]: 'Hallo',
            [AUSTRIAN_LANGUAGE_ID]: 'Servus',
        };

        expect(labelOf(entries, CHAIN_WITH_PARENT)).toBe('Servus');
    });

    /** @behavior */
    it('serves the parent entry before the system entry', () => {
        const entries = { [SYSTEM_LANGUAGE_ID]: 'Hello', [GERMAN_LANGUAGE_ID]: 'Hallo' };

        expect(labelOf(entries, CHAIN_WITH_PARENT)).toBe('Hallo');
    });

    /** @behavior */
    it('serves the parent entry when only the parent has one', () => {
        expect(labelOf({ [GERMAN_LANGUAGE_ID]: 'Hallo' }, CHAIN_WITH_PARENT)).toBe('Hallo');
    });

    /** @behavior */
    it('serves the system entry when neither the selected language nor its parent has one', () => {
        expect(labelOf({ [SYSTEM_LANGUAGE_ID]: 'Hello' }, CHAIN_WITH_PARENT)).toBe('Hello');
    });

    /** @behavior */
    it('serves the system entry and no unrelated one for a language without a parent', () => {
        const entries = { [GERMAN_LANGUAGE_ID]: 'Hallo', [SYSTEM_LANGUAGE_ID]: 'Hello' };

        expect(labelOf(entries, CHAIN_WITHOUT_PARENT)).toBe('Hello');
        expect(labelOf({ [GERMAN_LANGUAGE_ID]: 'Hallo' }, CHAIN_WITHOUT_PARENT)).toBe('Text type');
    });

    /** @behavior */
    it('keeps an empty parent entry instead of the system entry', () => {
        const entries = { [SYSTEM_LANGUAGE_ID]: 'Hello', [GERMAN_LANGUAGE_ID]: '' };

        expect(labelOf(entries, CHAIN_WITH_PARENT)).toBe('Text type');
    });
});
