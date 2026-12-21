import { mount } from '@vue/test-utils';
import type { Component } from 'vue';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import type { ExperienceStudioElementTypeStore } from '../../store/experience-studio-element-type.store';
import { translationType } from '../sw-experience-studio-translation-settings/index.spec/fixtures';
import treeComponent from './index';
import '../../store/experience-studio-element-type.store';

const cardSlotNames = [
    'header-top',
    'media',
    'badges',
    'header-bottom',
    'body-top',
    'title',
    'rating',
    'variants',
    'body-bottom',
    'footer-top',
    'price',
    'actions',
    'footer-bottom',
];

async function createWrapper() {
    const types = Shopware.Store.get('experienceStudioElementType' as never) as ExperienceStudioElementTypeStore;
    types.typesByName = {
        'Sw:Product:Listing': {
            ...translationType({}),
            name: 'Sw:Product:Listing',
            label: 'Product listing',
            slots: [
                {
                    name: 'product-card',
                    maxElements: null,
                    allowList: [],
                    description: '',
                    repeat: { over: 'listing', as: 'product' },
                },
                { name: 'pagination', maxElements: null, allowList: [], description: '', repeat: null },
            ],
        },
        'Sw:Product:Card': {
            ...translationType({}),
            name: 'Sw:Product:Card',
            label: 'Product card',
            slots: cardSlotNames.map((name) => ({ name, maxElements: null, allowList: [], description: '', repeat: null })),
        },
    };
    const layout: { id: string; name: string; layout: ContentElementNode[] } = {
        id: 'layout',
        name: 'Listing',
        layout: [
            {
                id: 'listing',
                component: 'Sw:Product:Listing',
                slots: { 'product-card': [{ id: 'card', component: 'Sw:Product:Card', properties: { layout: 'listing' } }] },
            },
        ],
    };
    const wrapper = mount(treeComponent as Component, {
        props: { layout },
        global: {
            provide: { acl: { can: () => true } },
            directives: { draggable: {}, droppable: {}, tooltip: {} },
            stubs: {
                'mt-icon': true,
                'mt-badge': { template: '<span><slot /></span>' },
                'sw-experience-studio-sidebar-tree-node': await wrapTestComponent('sw-experience-studio-sidebar-tree-node', {
                    sync: true,
                }),
            },
        },
    });
    await flushPromises();

    return wrapper;
}

/** The card sits below the root and declares more slots than the tree keeps open by default. */
async function expandCard(wrapper: Awaited<ReturnType<typeof createWrapper>>) {
    await wrapper.findAll('.sw-experience-studio-sidebar-tree-node__toggle')[1].trigger('click');
}

describe('sidebar tree of a listing with its product card', () => {
    let wrapper: Awaited<ReturnType<typeof createWrapper>>;

    afterEach(() => {
        wrapper?.unmount();
        (Shopware.Store.get('experienceStudioElementType' as never) as ExperienceStudioElementTypeStore).$reset();
    });

    it('shows the card inside the repeated slot with all of its declared slots', async () => {
        wrapper = await createWrapper();
        await expandCard(wrapper);

        const slotTitles = wrapper.findAll('.sw-experience-studio-sidebar-tree-node__slot-title').map((slot) => slot.text());
        expect(slotTitles).toEqual([
            'product-card',
            ...cardSlotNames,
            'pagination',
        ]);
        expect(wrapper.findAll('.sw-experience-studio-sidebar-tree-node__slot-repeat')).toHaveLength(1);
        expect(wrapper.findAll('.sw-experience-studio-sidebar-tree-node__name').map((node) => node.text())).toEqual([
            'Product listing',
            'Product card',
        ]);
    });

    it('emits the card id when the card is selected or deleted', async () => {
        wrapper = await createWrapper();
        const cardElement = wrapper.findAll('.sw-experience-studio-sidebar-tree-node__element')[1];

        await cardElement.trigger('click');
        await cardElement.findAll('.sw-experience-studio-sidebar-tree-node__action')[1].trigger('click');

        expect(wrapper.emitted('select-element')).toEqual([['card']]);
        expect(wrapper.emitted('delete-element')).toEqual([['card']]);
    });

    it('emits an add into an empty slot of the card with the slot header button as anchor', async () => {
        wrapper = await createWrapper();
        await expandCard(wrapper);
        const bodyTop = wrapper
            .findAll('.sw-experience-studio-sidebar-tree-node__slot-header')
            .find((header) => header.get('.sw-experience-studio-sidebar-tree-node__slot-title').text() === 'body-top');
        const button = bodyTop!.get('.sw-experience-studio-sidebar-tree-node__add');

        await button.trigger('click');

        expect(wrapper.emitted('add-element')).toEqual([
            [{ parentElementId: 'card', slotName: 'body-top', anchorElement: button.element }],
        ]);
    });
});
