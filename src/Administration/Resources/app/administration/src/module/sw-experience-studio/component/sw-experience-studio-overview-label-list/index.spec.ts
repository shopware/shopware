/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';

const slotStub = { template: '<div><slot /></div>' };

const LABELS: ContentSystemLayoutLabel[] = [
    { id: 'autumn', name: 'Autumn 2026', color: 'orange', itemCount: 1 },
    { id: 'legal', name: 'Legal', color: 'grey', itemCount: 2 },
];

async function createWrapper(props: { labels?: ContentSystemLayoutLabel[]; allowEdit?: boolean } = {}) {
    return mount(await wrapTestComponent('sw-experience-studio-overview-label-list', { sync: true }), {
        props: { labels: LABELS, allowEdit: true, ...props },
        global: {
            stubs: {
                'sw-experience-studio-overview-nav-group': await wrapTestComponent(
                    'sw-experience-studio-overview-nav-group',
                    { sync: true },
                ),
                'mt-icon': true,
                'mt-button': { template: '<button type="button"><slot /></button>' },
                'mt-dropdown-menu-root': slotStub,
                'mt-dropdown-menu-trigger': slotStub,
                'mt-dropdown-menu-portal': slotStub,
                'mt-action-menu': slotStub,
                'mt-action-menu-item': {
                    emits: ['select'],
                    template: '<button type="button" @click="$emit(\'select\')"><slot /></button>',
                },
                'sw-experience-studio-overview-label-chip': {
                    props: ['color'],
                    template: '<span class="label-chip-stub" :data-color="color"></span>',
                },
                'sw-experience-studio-overview-label-modal': {
                    props: [
                        'label',
                        'mode',
                    ],
                    template: '<div class="label-modal-stub" :data-label="label?.id ?? \'\'" :data-mode="mode"></div>',
                },
            },
        },
    });
}

/**
 * The labels in the left panel of the Overview.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-overview-label-list', () => {
    beforeEach(() => {
        localStorage.clear();
        Shopware.Store.get('session').currentUser = { id: 'user-anna' } as Entity<'user'>;
    });

    afterEach(() => {
        Shopware.Store.get('session').currentUser = null;
    });

    /** @characterization */
    it('lists each label with its colour, its name and the number of its items', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.findAll('.sw-experience-studio-overview-nav-group__row').map((row) => row.text())).toEqual([
            'Autumn 2026 1',
            'Legal 2',
        ]);
        expect(wrapper.findAll('.label-chip-stub').map((chip) => chip.attributes('data-color'))).toEqual([
            'orange',
            'grey',
        ]);

        await wrapper.get('[data-nav-item="legal"]').trigger('click');

        expect(wrapper.emitted('select')).toEqual([['legal']]);
    });

    /** @characterization */
    it('opens the dialog to create, change or delete a label', async () => {
        const wrapper = await createWrapper();
        const dialog = () => wrapper.get('.label-modal-stub');

        await wrapper.get('.sw-experience-studio-overview-nav-group__create').trigger('click');

        expect(dialog().attributes()).toMatchObject({ 'data-label': '', 'data-mode': 'edit' });

        await wrapper.findAll('[data-label-action="delete"]')[1].trigger('click');

        expect(dialog().attributes()).toMatchObject({ 'data-label': 'legal', 'data-mode': 'delete' });

        await wrapper.findAll('[data-label-action="edit"]')[0].trigger('click');

        expect(dialog().attributes()).toMatchObject({ 'data-label': 'autumn', 'data-mode': 'edit' });
    });

    /** @characterization */
    it('offers neither the menu nor the create action to a user who cannot change items', async () => {
        const wrapper = await createWrapper({ allowEdit: false });

        expect(wrapper.find('.sw-experience-studio-overview-nav-group__create').exists()).toBe(false);
        expect(wrapper.find('.sw-experience-studio-overview-nav-group__menu').exists()).toBe(false);
    });

    /** @characterization */
    it('shows nothing while no label exists', async () => {
        const wrapper = await createWrapper({ labels: [] });

        expect(wrapper.find('.sw-experience-studio-overview-nav-group').exists()).toBe(false);
    });
});
