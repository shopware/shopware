import { mount, type VueWrapper } from '@vue/test-utils';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import type {
    ContentSystemInlineMappingToken,
    ContentSystemMappingCandidate,
} from 'src/core/service/api/content-system-mapping-candidate.api.service';
import { validToken } from '../../util/content-element-label.util.spec/server-tokens';
import sidebarTreeNodeComponent from './index';

const TEXT_TYPE = {
    label: 'Text',
    slots: [],
    properties: { text: { type: 'string', translatable: true, inlineMappable: true, adminUI: null } },
    previewProperty: 'text',
};
const NAME = '.sw-experience-studio-sidebar-tree-node__name';
const TOKEN = '{{map:product.name}}';
const UNOFFERED_TOKEN = '{{ map:category.name }}';
const MALFORMED_TOKEN = '{{map:}}';
const ENGLISH_LANGUAGE_ID = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';
const GERMAN_LANGUAGE_ID = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

function textElement(english: string, german = english, id = 'text'): ContentElementNode {
    return {
        id,
        component: 'Sw:Text',
        properties: { text: { [ENGLISH_LANGUAGE_ID]: english, [GERMAN_LANGUAGE_ID]: german } },
    } as unknown as ContentElementNode;
}

function malformedToken(text: string): ContentSystemInlineMappingToken {
    return { ...validToken(text, MALFORMED_TOKEN, ''), canonicalToken: null, malformed: true };
}

function insideMarkup(text: string, match: string, path: string): ContentSystemInlineMappingToken {
    return { ...validToken(text, match, path), insideMarkup: true };
}

/**
 * A label must not flicker while the author types on, so it keeps the valid and malformed tokens of the last server answer.
 * The results are cached per text for the whole file, so every test uses texts of its own.
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932
 * @seeException Decided in this pull request: the label is only a preview hint
 * that names exact token strings the server supplied, so it keeps those names after a failed request,
 * because such failures are mostly transient and the next edit or mount asks again.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree-node remembered mapping tokens', () => {
    let wrapper: VueWrapper | null = null;

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        jest.restoreAllMocks();
    });

    /** Mounts a node whose first text the server has answered; no later request is answered. */
    async function mountAnswered(
        element: ContentElementNode,
        answeredText: string,
        tokens: ContentSystemInlineMappingToken[],
    ): Promise<VueWrapper> {
        jest.spyOn(Shopware, 'Service').mockReturnValue({
            parseInlineMappingTokens: (text: string, revision: number) =>
                text === answeredText ? Promise.resolve({ revision, tokens }) : new Promise(() => {}),
        } as never);
        jest.spyOn(Shopware.Store, 'get').mockReturnValue({ getByName: () => TEXT_TYPE, getBySource: () => [] } as never);
        wrapper = mount(sidebarTreeNodeComponent, {
            attachTo: document.body,
            props: {
                element,
                languageIdChain: [ENGLISH_LANGUAGE_ID],
                mappingCandidates: [{ path: 'product.name', canonicalToken: TOKEN } as ContentSystemMappingCandidate],
            },
            global: {
                provide: { acl: { can: () => true } },
                mocks: { $te: () => false, $t: (key: string) => key },
                stubs: { 'mt-icon': true },
            },
        }) as unknown as VueWrapper;
        await flushPromises();

        return wrapper;
    }

    /** @behavior */
    it.each([
        {
            kind: 'names a valid token the catalogue does not offer',
            text: `Valid ${UNOFFERED_TOKEN}`,
            tokensOf: (text: string) => [validToken(text, UNOFFERED_TOKEN, 'category.name')],
            label: 'Valid category.name',
        },
        {
            kind: 'keeps a malformed token removed',
            text: `Malformed ${MALFORMED_TOKEN} text`,
            tokensOf: (text: string) => [malformedToken(text)],
            label: 'Malformed text',
        },
        {
            kind: 'keeps a token inside markup as authored when the catalogue does not offer it',
            text: `<textarea>${UNOFFERED_TOKEN}</textarea> inside`,
            tokensOf: (text: string) => [insideMarkup(text, UNOFFERED_TOKEN, 'category.name')],
            label: `${UNOFFERED_TOKEN} inside`,
        },
        {
            kind: 'names a token found both outside and inside markup',
            text: `${UNOFFERED_TOKEN} both <textarea>${UNOFFERED_TOKEN}</textarea>`,
            tokensOf: (text: string) => [
                validToken(text, UNOFFERED_TOKEN, 'category.name'),
                { ...insideMarkup(text, UNOFFERED_TOKEN, 'category.name'), offset: text.lastIndexOf(UNOFFERED_TOKEN) },
            ],
            label: `category.name both ${UNOFFERED_TOKEN}`,
            typedLabel: 'category.name both category.name',
        },
    ])('$kind while the author types on', async ({ text, tokensOf, label, typedLabel = label }) => {
        const node = await mountAnswered(textElement(text), text, tokensOf(text));

        expect(node.get(NAME).text()).toBe(label);

        await node.setProps({ element: textElement(`${text} typed`) });

        expect(node.get(NAME).text()).toBe(`${typedLabel} typed`);
    });

    /** @behavior */
    it('names a token of the catalogue at once in the text when the last answer found it only in an attribute', async () => {
        const text = `<a href="${TOKEN}">Link</a>`;
        const node = await mountAnswered(textElement(text), text, [insideMarkup(text, TOKEN, 'product.name')]);

        expect(node.get(NAME).text()).toBe('Link');

        await node.setProps({ element: textElement(`${text} to ${TOKEN}`) });

        expect(node.get(NAME).text()).toBe('Link to product.name');
    });

    /** @behavior */
    it.each([
        {
            change: 'element',
            propsFor: (_english: string, german: string) => ({ element: textElement(german, german, 'other') }),
        },
        {
            change: 'language',
            propsFor: () => ({ languageIdChain: [GERMAN_LANGUAGE_ID] }),
        },
    ])('counts only the catalogue after a switch to another $change', async ({ change, propsFor }) => {
        const english = `Before ${change} ${MALFORMED_TOKEN}`;
        const german = `Switched ${change} ${TOKEN} ${MALFORMED_TOKEN}`;
        const node = await mountAnswered(textElement(english, german), english, [malformedToken(english)]);

        expect(node.get(NAME).text()).toBe(`Before ${change}`);

        await node.setProps(propsFor(english, german));

        expect(node.get(NAME).text()).toBe(`Switched ${change} product.name ${MALFORMED_TOKEN}`);
    });
});
