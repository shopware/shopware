import { mount, type VueWrapper } from '@vue/test-utils';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import type {
    ContentSystemInlineMappingToken,
    ContentSystemMappingCandidate,
} from 'src/core/service/api/content-system-mapping-candidate.api.service';
import { validToken } from '../../util/content-element-label.util.spec/server-tokens';
import sidebarTreeNodeComponent from './index';

const ELEMENT_TYPES: Record<string, Record<string, unknown>> = {
    'Sw:Box': { label: 'Box', slots: [{ name: 'content' }] },
    'Sw:Text': {
        label: 'Text',
        slots: [],
        properties: { text: { type: 'string', translatable: false, inlineMappable: true, adminUI: null } },
        previewProperty: 'text',
    },
    'Sw:Html': {
        label: 'Html',
        slots: [],
        properties: { text: { type: 'string', translatable: false, adminUI: { component: 'text-editor' } } },
        previewProperty: 'text',
    },
    'Sw:Translated': {
        label: 'Translated',
        slots: [],
        properties: { text: { type: 'string', translatable: true, inlineMappable: true, adminUI: null } },
        previewProperty: 'text',
    },
};

const NAME = '.sw-experience-studio-sidebar-tree-node__name';
const TOKEN = '{{map:product.name}}';
const DEBOUNCE_MS = 800;
const ENGLISH_LANGUAGE_ID = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';
const GERMAN_LANGUAGE_ID = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

type Answer = { revision: number; tokens: ContentSystemInlineMappingToken[] };
type PendingParse = { text: string; answer: (tokens?: ContentSystemInlineMappingToken[]) => void; fail: () => void };

function textElement(text: string, component = 'Sw:Text'): ContentElementNode {
    return { id: 'text', component, properties: { text } } as ContentElementNode;
}

function translatedElement(english: string, german: string): ContentElementNode {
    return {
        id: 'text',
        component: 'Sw:Translated',
        properties: { text: { [ENGLISH_LANGUAGE_ID]: english, [GERMAN_LANGUAGE_ID]: german } },
    } as unknown as ContentElementNode;
}

function boxElement(children: ContentElementNode[]): ContentElementNode {
    return { id: 'box', component: 'Sw:Box', properties: {}, slots: { content: children } } as ContentElementNode;
}

/**
 * Nodes take token spans from the server. As long as they have none, a token nothing has named yet stays as authored.
 * The results are cached per text for the whole file, so every test uses texts of its own.
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932#discussion_r4961468897
 */
describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree-node/use-preview-text-mapping-tokens', () => {
    let pendingParses: PendingParse[];
    let parseInlineMappingTokens: jest.Mock;
    let wrapper: VueWrapper | null = null;

    beforeEach(() => {
        jest.useFakeTimers();
        pendingParses = [];
        parseInlineMappingTokens = jest.fn(
            (text: string, revision: number) =>
                new Promise<Answer>((resolve, reject) => {
                    pendingParses.push({
                        text,
                        answer: (tokens = [validToken(text, TOKEN, 'product.name')]) => resolve({ revision, tokens }),
                        fail: () => reject(new Error('failed')),
                    });
                }),
        );
        jest.spyOn(Shopware, 'Service').mockReturnValue({ parseInlineMappingTokens } as never);
        jest.spyOn(Shopware.Store, 'get').mockReturnValue({
            getByName: (name: string) => ELEMENT_TYPES[name] ?? null,
            getBySource: () => [],
        } as never);
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        jest.restoreAllMocks();
        jest.useRealTimers();
    });

    function mountNode(
        element: ContentElementNode,
        languageIdChain?: string[],
        errorHandler?: (error: unknown) => void,
        mappingCandidates?: ContentSystemMappingCandidate[],
    ): VueWrapper {
        return mount(sidebarTreeNodeComponent, {
            attachTo: document.body,
            props: { element, mappingCandidates, ...(languageIdChain && { languageIdChain }) },
            global: {
                ...(errorHandler && { config: { errorHandler } }),
                provide: { acl: { can: () => true } },
                mocks: { $te: () => false, $t: (key: string) => key },
                stubs: { 'mt-icon': true },
            },
        }) as unknown as VueWrapper;
    }

    const names = () => wrapper?.findAll(NAME).map((name) => name.text());
    const requestedTexts = () => (parseInlineMappingTokens.mock.calls as [string, number][]).map(([text]) => text);

    async function settle(): Promise<void> {
        await jest.advanceTimersByTimeAsync(0);
    }

    async function answerAll(): Promise<void> {
        pendingParses.splice(0).forEach((parse) => parse.answer());
        await settle();
    }

    async function mountAnswered(text: string): Promise<VueWrapper> {
        const node = mountNode(textElement(text));
        wrapper = node;
        await answerAll();
        parseInlineMappingTokens.mockClear();

        return node;
    }

    /** @behavior */
    it('shows a token nothing has named as authored first and the mapping once the server has answered, in nested nodes too', async () => {
        wrapper = mountNode(boxElement([textElement(`Nested ${TOKEN}`)]));
        expect(names()).toEqual(['Box', `Nested ${TOKEN}`]);

        await answerAll();

        expect(names()).toEqual(['Box', 'Nested product.name']);
    });

    /** @behavior */
    it('asks once for equal texts of different elements', async () => {
        const text = `Equal ${TOKEN}`;
        wrapper = mountNode(boxElement([textElement(text), { ...textElement(text), id: 'copy' }]));
        await answerAll();

        expect(requestedTexts()).toEqual([text]);
        expect(names()).toEqual(['Box', 'Equal product.name', 'Equal product.name']);
    });

    /** @behavior */
    it('asks nothing again for unrelated changes', async () => {
        const text = `Unrelated ${TOKEN}`;
        const node = await mountAnswered(text);

        await node.setProps({ selectedElementId: 'text', element: textElement(text) });
        await jest.advanceTimersByTimeAsync(DEBOUNCE_MS);

        expect(requestedTexts()).toEqual([]);
        expect(names()).toEqual(['Unrelated product.name']);
    });

    /** @behavior */
    it('asks once per typing pause and answers a known text without waiting', async () => {
        const node = await mountAnswered(`Typed ${TOKEN}`);

        await node.setProps({ element: textElement(`Typed a ${TOKEN}`) });
        await jest.advanceTimersByTimeAsync(DEBOUNCE_MS - 1);
        await node.setProps({ element: textElement(`Typed ab ${TOKEN}`) });
        await jest.advanceTimersByTimeAsync(DEBOUNCE_MS - 1);

        expect(requestedTexts()).toEqual([]);
        expect(names()).toEqual(['Typed ab product.name']);

        await jest.advanceTimersByTimeAsync(1);
        await answerAll();

        expect(requestedTexts()).toEqual([`Typed ab ${TOKEN}`]);
        expect(names()).toEqual(['Typed ab product.name']);

        await node.setProps({ element: textElement(`Typed ${TOKEN}`) });
        await settle();

        expect(names()).toEqual(['Typed product.name']);
        expect(requestedTexts()).toHaveLength(1);
    });

    /** @behavior */
    it('asks without waiting when the preview language changes', async () => {
        const german = `Deutsch ${TOKEN}`;
        wrapper = mountNode(translatedElement(`English ${TOKEN}`, german), [ENGLISH_LANGUAGE_ID]);
        await answerAll();
        parseInlineMappingTokens.mockClear();

        await wrapper.setProps({ languageIdChain: [GERMAN_LANGUAGE_ID, ENGLISH_LANGUAGE_ID] });

        expect(requestedTexts()).toEqual([german]);

        await answerAll();

        expect(names()).toEqual(['Deutsch product.name']);
    });

    /** @behavior */
    it('asks without waiting when the node gets another element', async () => {
        const text = `Other element ${TOKEN}`;
        const node = await mountAnswered(`First element ${TOKEN}`);

        await node.setProps({ element: { ...textElement(text), id: 'other' } });

        expect(requestedTexts()).toEqual([text]);
    });

    /** @behavior */
    it('still waits for a typing pause when an equal language chain arrives as a new array', async () => {
        const typed = `Equal chain typed ${TOKEN}`;
        const german = `Gleiche Kette ${TOKEN}`;
        wrapper = mountNode(translatedElement(`Equal chain ${TOKEN}`, german), [ENGLISH_LANGUAGE_ID]);
        await answerAll();
        parseInlineMappingTokens.mockClear();

        await wrapper.setProps({ element: translatedElement(typed, german), languageIdChain: [ENGLISH_LANGUAGE_ID] });
        await jest.advanceTimersByTimeAsync(DEBOUNCE_MS - 1);
        await wrapper.setProps({ languageIdChain: [ENGLISH_LANGUAGE_ID] });

        expect(requestedTexts()).toEqual([]);

        await jest.advanceTimersByTimeAsync(1);

        expect(requestedTexts()).toEqual([typed]);
    });

    /** @behavior */
    it('does not apply the late answer for an old text', async () => {
        const malformedToken = '{{map:}}';
        const newText = `Newer ${TOKEN} ${malformedToken}`;
        wrapper = mountNode(textElement(`Old ${TOKEN}`));
        await wrapper.setProps({ element: textElement(newText) });
        await jest.advanceTimersByTimeAsync(DEBOUNCE_MS);
        const [oldParse, newParse] = pendingParses;

        newParse.answer([
            validToken(newText, TOKEN, 'product.name'),
            { ...validToken(newText, malformedToken, ''), canonicalToken: null, malformed: true },
        ]);
        await settle();
        // Only the new answer knows the malformed token, so the old one would bring it back.
        oldParse.answer();
        await settle();

        expect([oldParse.text, newParse.text]).toEqual([`Old ${TOKEN}`, newText]);
        expect(names()).toEqual(['Newer product.name']);
    });

    /** @behavior */
    it('keeps a token nothing has named as authored after a failure and asks again only for a new mount', async () => {
        const text = `Failing ${TOKEN}`;
        wrapper = mountNode(textElement(text));
        pendingParses.splice(0).forEach((parse) => parse.fail());
        await settle();
        await wrapper.setProps({ selectedElementId: 'text' });
        await jest.advanceTimersByTimeAsync(DEBOUNCE_MS * 10);

        expect(names()).toEqual([text]);
        expect(requestedTexts()).toEqual([text]);

        wrapper.unmount();
        wrapper = mountNode(textElement(text));
        await answerAll();

        expect(requestedTexts()).toEqual([text, text]);
        expect(names()).toEqual(['Failing product.name']);
    });

    /** @behavior */
    it('sends nothing for a removed node and ignores an answer that arrives after it', async () => {
        const node = await mountAnswered(`Removed ${TOKEN}`);
        await node.setProps({ element: textElement(`Removed later ${TOKEN}`) });
        node.unmount();
        await jest.advanceTimersByTimeAsync(DEBOUNCE_MS);

        expect(requestedTexts()).toEqual([]);

        wrapper = mountNode(textElement(`Removed in flight ${TOKEN}`));
        wrapper.unmount();
        wrapper = null;

        await expect(answerAll()).resolves.toBeUndefined();
    });

    /**
     * The raw token must not appear in the tree while the server answer is pending.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932
     * @seeException Decided in this pull request: the label is only a preview hint
     * that names exact token strings the server supplied, so it keeps those names after a failed request,
     * because such failures are mostly transient and the next edit or mount asks again.
     */
    describe('while the server answer is pending', () => {
        const NUMBER_TOKEN = '{{map:product.productNumber}}';
        const CATALOGUE = [
            { path: 'product', canonicalToken: null },
            { path: 'product.name', canonicalToken: TOKEN },
            { path: 'product.productNumber', canonicalToken: NUMBER_TOKEN },
        ] as ContentSystemMappingCandidate[];

        function mountWithCatalogue(element: ContentElementNode, languageIdChain?: string[]): VueWrapper {
            return mountNode(element, languageIdChain, undefined, CATALOGUE);
        }

        /** @behavior */
        it('names the mappings of the catalogue on the first load and after every edit', async () => {
            const node = mountWithCatalogue(textElement(`First ${TOKEN}`));
            wrapper = node;
            const shownAfter = async (text: string) => {
                await node.setProps({ element: textElement(text) });

                return names();
            };

            expect(names()).toEqual(['First product.name']);
            expect(await shownAfter(`First typed ${TOKEN}`)).toEqual(['First typed product.name']);
            expect(await shownAfter(`First typed ${TOKEN} ${NUMBER_TOKEN}`)).toEqual([
                'First typed product.name product.productNumber',
            ]);
            expect(await shownAfter(`First ${NUMBER_TOKEN}`)).toEqual(['First product.productNumber']);
            expect(await shownAfter(`First ${TOKEN}`)).toEqual(['First product.name']);
        });

        /** @behavior */
        it('names the mappings of another language and of another element', async () => {
            wrapper = mountWithCatalogue(translatedElement(`Pending ${TOKEN}`, `Wartend ${NUMBER_TOKEN}`), [
                ENGLISH_LANGUAGE_ID,
            ]);
            await wrapper.setProps({ languageIdChain: [GERMAN_LANGUAGE_ID] });

            expect(names()).toEqual(['Wartend product.productNumber']);

            await wrapper.setProps({ element: { ...textElement(`Pending other ${TOKEN}`), id: 'other' } });

            expect(names()).toEqual(['Pending other product.name']);
        });

        /** @behavior */
        it('names the item mappings of the item catalogue of the repeated slot the node sits in', async () => {
            const itemToken = '{{map:item@product.name}}';
            jest.spyOn(Shopware.Store, 'get').mockReturnValue({
                getByName: (name: string) => ELEMENT_TYPES[name] ?? null,
                getBySource: (source: string | null) =>
                    source === 'product' ? [{ path: 'product.name', canonicalItemToken: itemToken }] : [],
            } as never);
            wrapper = mountWithCatalogue(textElement(`Item ${itemToken}`));

            expect(names()).toEqual([`Item ${itemToken}`]);

            await wrapper.setProps({ itemSource: 'product' });

            expect(names()).toEqual(['Item sw-experience-studio.detail.elementSettings.mapping.itemLabel']);
        });

        /** @behavior */
        it('names the mappings as soon as the catalogue arrives', async () => {
            const text = `Late catalogue ${TOKEN}`;
            wrapper = mountNode(textElement(text));

            expect(names()).toEqual([text]);

            await wrapper.setProps({ mappingCandidates: CATALOGUE });

            expect(names()).toEqual(['Late catalogue product.name']);
        });

        /** @behavior */
        it('keeps the names after a failed request', async () => {
            const text = `Failing with catalogue ${TOKEN}`;
            wrapper = mountWithCatalogue(textElement(text));
            pendingParses.splice(0).forEach((parse) => parse.fail());
            await jest.advanceTimersByTimeAsync(DEBOUNCE_MS * 10);

            expect(names()).toEqual(['Failing with catalogue product.name']);
            expect(requestedTexts()).toEqual([text]);
        });

        /**
         * @behavior
         * @see https://github.com/shopware/shopware/pull/23932#discussion_r4961468897
         */
        it('replaces the provisional names by the answer of the server', async () => {
            const malformedToken = '{{map:}}';
            const text = `<textarea>${TOKEN}</textarea> Answered ${malformedToken}`;
            wrapper = mountWithCatalogue(textElement(text));

            expect(names()).toEqual([`product.name Answered ${malformedToken}`]);

            pendingParses[0].answer([
                { ...validToken(text, TOKEN, 'product.name'), insideMarkup: true },
                { ...validToken(text, malformedToken, ''), canonicalToken: null, malformed: true },
            ]);
            await settle();

            expect(names()).toEqual([`${TOKEN} Answered`]);
        });
    });

    describe('with a malformed language map', () => {
        const MALFORMED_MESSAGE = /must be undefined or a non-empty language map/;
        let handledErrors: unknown[];

        beforeEach(() => {
            handledErrors = [];
        });

        function translatedChild(id: string, text: unknown): ContentElementNode {
            return { id, component: 'Sw:Translated', properties: { text } } as ContentElementNode;
        }

        function mountBox(children: ContentElementNode[]): VueWrapper {
            return mountNode(boxElement(children), [ENGLISH_LANGUAGE_ID], (error) => handledErrors.push(error));
        }

        function expectOnlyMalformedErrors(): void {
            expect(handledErrors).not.toHaveLength(0);
            handledErrors.forEach((error) => expect((error as Error).message).toMatch(MALFORMED_MESSAGE));
        }

        /** @behavior */
        it.each([
            ['is added', []],
            ['changes', [translatedChild('middle', { [ENGLISH_LANGUAGE_ID]: 'Healthy at first' })]],
        ])('keeps the siblings up to date and recovers after a repair when a malformed node %s', async (moment, middle) => {
            const before = textElement('Before');
            const after = (text: string) => ({ ...textElement(text), id: 'after' });
            // Test utils rethrow errors of the first mount, so the malformed text arrives with an update.
            wrapper = mountBox([before, ...middle, after('After')]);
            await settle();

            await wrapper.setProps({
                element: boxElement([before, translatedChild('middle', 'broken'), after('After changed')]),
            });

            expect(names()).toEqual(['Box', 'Before', 'After changed']);
            expectOnlyMalformedErrors();

            const repaired = { [ENGLISH_LANGUAGE_ID]: `Repaired ${moment} ${TOKEN}` };
            handledErrors = [];
            await wrapper.setProps({
                element: boxElement([before, translatedChild('middle', repaired), after('After repaired')]),
            });
            await answerAll();

            expect(names()).toEqual([
                'Box',
                'Before',
                `Repaired ${moment} product.name`,
                'After repaired',
            ]);
            expect(handledErrors).toEqual([]);
        });

        /** @behavior */
        it('ignores an answer that arrives while the text is malformed', async () => {
            const text = { [ENGLISH_LANGUAGE_ID]: `Broken in flight ${TOKEN}` };
            wrapper = mountBox([translatedChild('middle', text)]);
            await settle();
            await wrapper.setProps({ element: boxElement([translatedChild('middle', 'broken')]) });
            await answerAll();

            expect(names()).toEqual(['Box']);
            expectOnlyMalformedErrors();

            await wrapper.setProps({ element: boxElement([translatedChild('middle', text)]) });
            await settle();

            expect(names()).toEqual(['Box', 'Broken in flight product.name']);
        });
    });

    /** @behavior */
    it.each([
        ['a text without a token', textElement('Plain text')],
        ['a property that does not allow inline mapping', textElement(`Html ${TOKEN}`, 'Sw:Html')],
    ])('asks nothing for %s', async (_label, element) => {
        wrapper = mountNode(element);
        await jest.advanceTimersByTimeAsync(DEBOUNCE_MS);

        expect(requestedTexts()).toEqual([]);
    });
});
