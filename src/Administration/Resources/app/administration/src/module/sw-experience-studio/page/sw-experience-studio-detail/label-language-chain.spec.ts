import { shallowMount } from '@vue/test-utils';
import type { Component, ComponentPublicInstance } from 'vue';
import detailComponent from './index';
import '../../store/experience-studio-workspace.store';

const english = Shopware.Defaults.systemLanguageId;
const german = 'a'.repeat(32);
const austrian = 'b'.repeat(32);
const french = 'c'.repeat(32);

type LoadedLanguage = { id: string; name: string; parentId?: string | null; active: boolean };

async function createWrapper(activeLanguageId: string, languages: LoadedLanguage[]) {
    const layout = { id: 'layout', name: 'Product page', rootSource: 'product', layout: [] };
    const get = jest.fn().mockResolvedValue({ languageId: english, languages });
    const wrapper = shallowMount({ ...detailComponent, created() {}, mounted() {}, beforeUnmount() {} } as Component, {
        data: () => ({
            layout,
            activeFrameId: 'frame',
            previewSalesChannelId: null,
            frames: [
                {
                    id: 'frame',
                    layoutId: layout.id,
                    languageId: activeLanguageId,
                    selectedElementId: null,
                    viewport: 'desktop',
                    previewEntityId: null,
                },
            ],
            openLayouts: [
                { id: layout.id, layout, savedState: '', isNew: false, isSaving: false, saveError: null },
            ],
        }),
        global: {
            provide: {
                acl: { can: () => true },
                repositoryFactory: { create: () => ({ get }) },
                contentSystemLayoutWriteService: { write: jest.fn(), liveRevisionIds: jest.fn().mockResolvedValue({}) },
            },
            mocks: { $route: { params: {} } },
            stubs: {
                'sw-page': { template: '<div><slot name="content" /></div>' },
                'sw-experience-studio-canvas': {
                    template: '<div><slot name="structure" :back-to-layouts="() => {}" /></div>',
                    methods: { fitCanvasToFrames() {} },
                },
                'sw-experience-studio-sidebar-tree': {
                    name: 'test-sidebar-tree',
                    props: ['languageIdChain'],
                    template: '<div />',
                },
            },
        },
    });
    await wrapper.setData({ previewSalesChannelId: 'channel' });
    await flushPromises();

    return { wrapper, get };
}

/**
 * The tree labels follow the chain of the storefront: selected, parent, system language.
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932#discussion_r4961468908
 */
describe('language chain of the structure tree labels', () => {
    let view: Awaited<ReturnType<typeof createWrapper>>;

    afterEach(() => {
        view?.wrapper.unmount();
        Shopware.Store.get('experienceStudioEditor').reset();
    });

    /** @behavior */
    it.each([
        {
            case: 'a parent assigned to the sales channel',
            languages: [
                { id: austrian, name: 'Austrian', parentId: german, active: true },
                { id: german, name: 'German', parentId: null, active: true },
            ],
            chain: [austrian, german, english],
        },
        {
            case: 'an inactive parent',
            languages: [
                { id: austrian, name: 'Austrian', parentId: german, active: true },
                { id: german, name: 'German', parentId: null, active: false },
            ],
            chain: [austrian, german, english],
        },
        {
            case: 'a parent that is not assigned to the sales channel',
            languages: [{ id: austrian, name: 'Austrian', parentId: german, active: true }],
            chain: [austrian, german, english],
        },
        {
            case: 'no parent',
            languages: [{ id: austrian, name: 'Austrian', active: true }],
            chain: [austrian, english],
        },
    ])('passes the chain of a language with $case to the tree in one request', async ({ languages, chain }) => {
        view = await createWrapper(austrian, languages);

        expect(treeLanguages()).toEqual(chain);
        expect(view.get).toHaveBeenCalledTimes(1);
    });

    /** @behavior */
    it('follows the language of the active frame and reads the system language alone', async () => {
        view = await createWrapper(austrian, [
            { id: austrian, name: 'Austrian', parentId: german, active: true },
            { id: french, name: 'French', parentId: null, active: true },
            { id: english, name: 'English', parentId: null, active: true },
        ]);

        await view.wrapper.setData({ frames: [{ id: 'frame', layoutId: 'layout', languageId: french }] });
        expect(treeLanguages()).toEqual([french, english]);

        await view.wrapper.setData({ frames: [{ id: 'frame', layoutId: 'layout', languageId: english }] });
        expect(treeLanguages()).toEqual([english]);
    });

    function treeLanguages(): string[] {
        return view.wrapper
            .getComponent<ComponentPublicInstance<{ languageIdChain: string[] }>>({ name: 'test-sidebar-tree' })
            .props('languageIdChain');
    }
});
