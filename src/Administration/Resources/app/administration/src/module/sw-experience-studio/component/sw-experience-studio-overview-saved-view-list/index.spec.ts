/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import type { ContentSystemLayoutOverviewSavedView } from 'src/core/service/api/content-system-layout-overview-view.api.service';

const slotStub = { template: '<div><slot /></div>' };

const modal = (element: string) => `.sw-experience-studio-overview-confirm-delete-modal__${element}`;

function savedView(
    name: string,
    { shared = false, isOwner = false }: { shared?: boolean; isOwner?: boolean } = {},
): ContentSystemLayoutOverviewSavedView {
    return {
        id: name.toLowerCase().replace(/\s+/g, '-'),
        name,
        shared,
        isOwner,
        state: {
            baseView: 'all',
            filter: { kinds: [], statuses: [], recent: false, unused: true },
            sort: null,
            columns: null,
        },
        createdAt: '2026-12-01T09:00:00.000+00:00',
        updatedAt: null,
    };
}

const VIEWS = [
    savedView('Unused pages', { isOwner: true }),
    savedView('Black Week', { shared: true }),
];

async function createWrapper() {
    const deleteView = jest.fn(() => Promise.resolve());

    jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
        return { contentSystemLayoutOverviewViewService: { deleteView } }[name];
    }) as never);

    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-saved-view-list', { sync: true }), {
        props: { views: VIEWS },
        global: {
            stubs: {
                'sw-experience-studio-overview-nav-group': await wrapTestComponent(
                    'sw-experience-studio-overview-nav-group',
                    { sync: true },
                ),
                'sw-experience-studio-overview-confirm-delete-modal': await wrapTestComponent(
                    'sw-experience-studio-overview-confirm-delete-modal',
                    { sync: true },
                ),
                'mt-icon': { props: ['name'], template: '<i :data-icon="name"></i>' },
                'mt-dropdown-menu-root': slotStub,
                'mt-dropdown-menu-trigger': slotStub,
                'mt-dropdown-menu-portal': slotStub,
                'mt-action-menu': slotStub,
                'mt-action-menu-item': {
                    emits: ['select'],
                    template: '<button type="button" @click="$emit(\'select\')"><slot /></button>',
                },
                'mt-modal-root': slotStub,
                'mt-modal': { template: '<div><slot /><slot name="footer" /></div>' },
                'mt-text': { template: '<p><slot /></p>' },
                'mt-banner': { template: '<p><slot /></p>' },
                'mt-button': { template: '<button type="button"><slot /></button>' },
                'sw-experience-studio-overview-saved-view-modal': {
                    props: ['view'],
                    template: '<div class="saved-view-modal-stub" :data-view="view.id"></div>',
                },
            },
        },
    });

    return { wrapper, deleteView };
}

/**
 * The saved views in the left panel of the Overview.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-overview-saved-view-list', () => {
    beforeEach(() => {
        localStorage.clear();
        Shopware.Store.get('session').currentUser = { id: 'user-anna' } as Entity<'user'>;
    });

    afterEach(() => {
        Shopware.Store.get('session').currentUser = null;
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('marks a shared view and tells which view the merchant selects', async () => {
        const { wrapper } = await createWrapper();

        expect(wrapper.get('h3').text()).toBe('sw-experience-studio.overview.savedView.title');
        expect(wrapper.findAll('.sw-experience-studio-overview-saved-view-list__shared')).toHaveLength(1);
        expect(wrapper.get('[data-nav-item="black-week"]').find('[data-icon="regular-users"]').exists()).toBe(true);

        await wrapper.get('[data-nav-item="black-week"]').trigger('click');

        expect(wrapper.emitted('select')).toEqual([[VIEWS[1]]]);
    });

    /** @characterization */
    it('shows nothing while no saved view exists', async () => {
        const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-saved-view-list', { sync: true }), {
            props: { views: [] },
        });

        expect(wrapper.html()).toBe('<!--v-if-->');
    });

    /** @characterization */
    it('offers the menu only for a view of the user and edits it in the dialog', async () => {
        const { wrapper } = await createWrapper();

        expect(
            wrapper.findAll('.sw-experience-studio-overview-nav-group__menu').map((menu) => menu.attributes('aria-label')),
        ).toEqual(['sw-experience-studio.overview.savedView.menu']);

        await wrapper.get('[data-saved-view-action="edit"]').trigger('click');

        expect(wrapper.get('.saved-view-modal-stub').attributes('data-view')).toBe('unused-pages');
    });

    /** @characterization */
    it('deletes a view only after the merchant confirms, and tells the Overview', async () => {
        const { wrapper, deleteView } = await createWrapper();

        await wrapper.get('[data-saved-view-action="delete"]').trigger('click');

        expect(wrapper.get('.sw-experience-studio-overview-confirm-delete-modal').text()).toContain(
            'sw-experience-studio.overview.savedView.delete.text',
        );
        expect(deleteView).not.toHaveBeenCalled();

        await wrapper.get(modal('confirm')).trigger('click');
        await flushPromises();

        expect(deleteView).toHaveBeenCalledWith('unused-pages');
        expect(wrapper.emitted('deleted')).toEqual([[VIEWS[0]]]);
        expect(wrapper.find(modal('confirm')).exists()).toBe(false);
    });
});
