/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import type { LayoutOverviewNavItem } from './index';

const css = (element: string) => `.sw-experience-studio-overview-nav-group__${element}`;

const slotStub = { template: '<div><slot /></div>' };

const ITEMS: LayoutOverviewNavItem[] = [
    { id: 'hero', name: 'Hero ideas', count: 1 },
    { id: 'spring', name: 'Spring collection 2027', count: 4 },
];

async function createWrapper(props: Record<string, unknown> = {}) {
    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-nav-group', { sync: true }), {
        props: { items: ITEMS, title: 'Workspaces', group: 'workspaces', ...props },
        slots: {
            actions: '<button type="button" class="action-stub">{{ params.item.name }}</button>',
            default: '<div class="dialog-stub"></div>',
        },
        global: {
            stubs: {
                'mt-icon': true,
                'mt-button': { template: '<button type="button"><slot /></button>' },
                'mt-dropdown-menu-root': slotStub,
                'mt-dropdown-menu-trigger': slotStub,
                'mt-dropdown-menu-portal': slotStub,
                'mt-action-menu': slotStub,
            },
        },
    });

    return {
        wrapper,
        rows: () => wrapper.findAll(css('row')),
        toggle: () => wrapper.get(css('toggle')),
    };
}

/**
 * The groups of the left panel of the Overview fold away, and the browser remembers it for the user.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the Experience Studio design prototype in shopware/ux-prototypes, which the issue links.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-overview-nav-group', () => {
    beforeEach(() => {
        localStorage.clear();
        Shopware.Store.get('session').currentUser = { id: 'user-anna' } as Entity<'user'>;
    });

    afterEach(() => {
        Shopware.Store.get('session').currentUser = null;
    });

    /** @characterization */
    it('lists each row with its name and number, and marks the active one', async () => {
        const { wrapper, rows } = await createWrapper({ activeId: 'hero' });

        expect(wrapper.get('h3').text()).toBe('Workspaces');
        expect(rows().map((row) => row.text())).toEqual([
            'Hero ideas 1',
            'Spring collection 2027 4',
        ]);
        expect(rows().map((row) => row.attributes('aria-current'))).toEqual([
            'page',
            undefined,
        ]);
        expect(wrapper.findAll(css('item')).map((item) => item.classes('is--active'))).toEqual([
            true,
            false,
        ]);
    });

    /** @characterization */
    it('tells which row the merchant selects', async () => {
        const { wrapper } = await createWrapper();

        await wrapper.get('[data-nav-item="spring"]').trigger('click');

        expect(wrapper.emitted('select')).toEqual([['spring']]);
    });

    /** @behavior */
    it('folds its rows away and back with the headline and keeps the action that creates a row', async () => {
        const { wrapper, rows, toggle } = await createWrapper({ createLabel: 'New workspace' });
        const chevron = () => wrapper.get(css('chevron'));

        expect(toggle().attributes('aria-expanded')).toBe('true');
        expect(chevron().attributes('name')).toBe('regular-chevron-down-s');

        await toggle().trigger('click');

        expect(rows()).toHaveLength(0);
        expect(toggle().attributes('aria-expanded')).toBe('false');
        expect(chevron().attributes('name')).toBe('regular-chevron-right-s');
        expect(wrapper.get('h3').text()).toBe('Workspaces');
        expect(wrapper.find(css('create')).exists()).toBe(true);

        await toggle().trigger('click');

        expect(rows()).toHaveLength(2);
        expect(toggle().attributes('aria-expanded')).toBe('true');
    });

    /** @behavior */
    it('keeps the rows folded the next time the user opens the Overview', async () => {
        const first = await createWrapper();

        await first.toggle().trigger('click');
        first.wrapper.unmount();

        const next = await createWrapper();

        expect(next.rows()).toHaveLength(0);
        expect(next.toggle().attributes('aria-expanded')).toBe('false');

        // Each group remembers its own folding.
        const labels = await createWrapper({ group: 'labels' });

        expect(labels.rows()).toHaveLength(2);
    });

    /**
     * A group without rows has nothing to fold, so its headline is no button.
     * @characterization
     */
    it('shows only the headline and the create action without rows', async () => {
        const { wrapper, rows } = await createWrapper({ items: [], createLabel: 'New workspace' });

        expect(wrapper.find(css('toggle')).exists()).toBe(false);
        expect(wrapper.get(css('title-only')).text()).toBe('Workspaces');
        expect(rows()).toHaveLength(0);

        await wrapper.get(css('create')).trigger('click');

        expect(wrapper.emitted('create')).toHaveLength(1);
    });

    /**
     * The views have no headline: they cannot be folded.
     * @characterization
     */
    it('shows the rows without a headline', async () => {
        const { wrapper, rows } = await createWrapper({ title: null, group: null });

        expect(wrapper.find('h3').exists()).toBe(false);
        expect(rows()).toHaveLength(2);
    });

    /** @characterization */
    it('has a menu with the actions only for a row that the menu label names', async () => {
        const { wrapper } = await createWrapper({
            menuLabel: (item: LayoutOverviewNavItem) => (item.id === 'spring' ? `Menu of ${item.name}` : null),
        });

        expect(wrapper.findAll(css('menu')).map((menu) => menu.attributes('aria-label'))).toEqual([
            'Menu of Spring collection 2027',
        ]);
        expect(wrapper.findAll('.action-stub').map((action) => action.text())).toEqual(['Spring collection 2027']);
        expect(wrapper.find('.dialog-stub').exists()).toBe(true);
    });
});
