import { mount } from '@vue/test-utils';
import type { Component } from 'vue';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import type { ExperienceStudioElementTypeStore } from '../../store/experience-studio-element-type.store';
import { translationProperty, translationType } from '../sw-experience-studio-translation-settings/index.spec/fixtures';
import treeComponent from './index';
import '../../store/experience-studio-element-type.store';

const english = Shopware.Defaults.systemLanguageId;
const german = 'a'.repeat(32);
const austrian = 'b'.repeat(32);

async function createWrapper(
    languageIdChain: string[] = [english],
    title: Record<string, string> = { [english]: 'Details', [german]: 'Einzelheiten' },
) {
    const type = {
        ...translationType({ title: translationProperty() }),
        name: 'Sw:Test:Tab',
        label: 'Tab',
        labelSnippet: 'element.tab',
    };
    const types = Shopware.Store.get('experienceStudioElementType' as never) as ExperienceStudioElementTypeStore;
    types.typesByName = { [type.name]: type };
    const elements: ContentElementNode[] = [
        {
            id: 'parent',
            component: type.name,
            properties: { title },
            slots: {
                content: [
                    {
                        id: 'child',
                        component: type.name,
                        properties: { title: { [english]: 'Overview', [german]: 'Übersicht' } },
                    },
                ],
            },
        },
    ];
    const layout = { id: 'layout', name: 'Layout', layout: elements };
    const draft = JSON.stringify(layout);
    const wrapper = mount(treeComponent as Component, {
        props: { layout, languageIdChain },
        global: {
            provide: { acl: { can: () => false } },
            mocks: {
                $te: (key: string) => key === 'element.tab',
                $t: (key: string) => (key === 'element.tab' ? 'Registerkarte' : key),
            },
            stubs: {
                'sw-experience-studio-sidebar-tree-node': await wrapTestComponent('sw-experience-studio-sidebar-tree-node', {
                    sync: true,
                }),
            },
        },
    });
    await flushPromises();

    return { wrapper, layout, draft };
}

describe('sidebar tree content languages', () => {
    let view: Awaited<ReturnType<typeof createWrapper>>;

    afterEach(() => {
        view?.wrapper.unmount();
        (Shopware.Store.get('experienceStudioElementType' as never) as ExperienceStudioElementTypeStore).$reset();
    });

    it('updates root and nested titles while keeping one label and an Administration type tooltip on each icon', async () => {
        const adminLanguage = Shopware.Context.api.languageId;
        view = await createWrapper();
        const labels = () =>
            view.wrapper.findAll('.sw-experience-studio-sidebar-tree-node__name').map((node) => node.text());
        const tooltips = () =>
            view.wrapper
                .findAll('.sw-experience-studio-sidebar-tree-node__type-icon-box')
                .map(
                    (icon) =>
                        document
                            .getElementById(icon.attributes('aria-describedby') ?? '')
                            ?.querySelector('.mt-tooltip__content')?.textContent,
                );

        expect(labels()).toEqual(['Details', 'Overview']);
        expect(tooltips()).toEqual(['Registerkarte', 'Registerkarte']);

        await view.wrapper.setProps({ languageIdChain: [german, english] });
        expect(labels()).toEqual(['Einzelheiten', 'Übersicht']);
        expect(tooltips()).toEqual(['Registerkarte', 'Registerkarte']);

        await view.wrapper.setProps({ languageIdChain: [english] });
        expect(labels()).toEqual(['Details', 'Overview']);
        expect(JSON.stringify(view.layout)).toBe(view.draft);
        expect(view.wrapper.emitted()).toEqual({});
        expect(Shopware.Context.api.languageId).toBe(adminLanguage);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932#discussion_r4961468908
     */
    it('shows the system-language title for a language without an entry', async () => {
        view = await createWrapper([german, english], { [english]: 'Details' });

        expect(view.wrapper.findAll('.sw-experience-studio-sidebar-tree-node__name').map((node) => node.text())).toEqual([
            'Details',
            'Übersicht',
        ]);
        expect(JSON.stringify(view.layout)).toBe(view.draft);
        expect(view.wrapper.emitted()).toEqual({});
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932#discussion_r4961468908
     */
    it('shows the parent-language title on root and nested elements for a language without an entry', async () => {
        view = await createWrapper([austrian, german, english]);

        expect(view.wrapper.findAll('.sw-experience-studio-sidebar-tree-node__name').map((node) => node.text())).toEqual([
            'Einzelheiten',
            'Übersicht',
        ]);
    });

    it.each([
        { [english]: 'Details', [german]: '' },
        { [english]: 'Details', [german]: '   ' },
    ])('uses the Administration type label when the selected title is blank: %j', async (title) => {
        view = await createWrapper([german, english], title);

        expect(view.wrapper.findAll('.sw-experience-studio-sidebar-tree-node__name').map((node) => node.text())).toEqual([
            'Registerkarte',
            'Übersicht',
        ]);
        expect(JSON.stringify(view.layout)).toBe(view.draft);
        expect(view.wrapper.emitted()).toEqual({});
    });
});
