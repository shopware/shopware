import { mount } from '@vue/test-utils';
import sidebarTreeNodeComponent from './index';

const SLIDER_TYPE = {
    label: 'Product slider',
    properties: { products: { title: 'Products' } },
    slots: [{ name: 'product-card', title: 'Product card', repeat: { over: 'products', as: 'product' } }],
};

const SLOT_ROW = '.sw-experience-studio-sidebar-tree-node__slot-header';
const REPEAT_HINT = '.sw-experience-studio-sidebar-tree-node__slot-repeat';

describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree-node repeated single slot', () => {
    let getStore: jest.SpyInstance;
    let wrapper: ReturnType<typeof mountSlider> | null = null;

    beforeEach(() => {
        getStore = jest.spyOn(Shopware.Store, 'get').mockReturnValue({
            getByName: (name: string) => (name === 'Sw:Product:Slider' ? SLIDER_TYPE : null),
        } as never);
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        getStore.mockRestore();
    });

    function mountSlider() {
        return mount(sidebarTreeNodeComponent, {
            attachTo: document.body,
            props: {
                element: {
                    id: 'slider',
                    component: 'Sw:Product:Slider',
                    slots: { 'product-card': [{ id: 'card', component: 'Sw:Product:Card' }] },
                } as never,
            },
            global: {
                provide: { acl: { can: () => true } },
                mocks: {
                    $te: () => false,
                    $t: (key: string, params?: Record<string, string>) =>
                        params ? `${key} ${JSON.stringify(params)}` : key,
                },
                directives: { draggable: {}, droppable: {} },
                stubs: { 'mt-icon': true, 'sw-experience-studio-sidebar-tree-node': true },
            },
        });
    }

    it('keeps the row of its only slot while it holds a card, so the per-item hint stays visible', () => {
        wrapper = mountSlider();
        const slotRow = wrapper.get(SLOT_ROW);

        expect(slotRow.get('.sw-experience-studio-sidebar-tree-node__slot-title').text()).toBe('Product card');
        expect(slotRow.get(`${REPEAT_HINT} .visually-hidden`).text()).toBe(
            'sw-experience-studio.detail.sidebarTree.repeatedSlotHint {"over":"Products"}',
        );
        expect(wrapper.findAll(REPEAT_HINT)).toHaveLength(1);
        expect(wrapper.get('.sw-experience-studio-sidebar-tree-node__children').classes()).not.toContain('is--single-slot');
        expect(
            wrapper
                .find('.sw-experience-studio-sidebar-tree-node__element .sw-experience-studio-sidebar-tree-node__add')
                .exists(),
        ).toBe(false);
    });
});
