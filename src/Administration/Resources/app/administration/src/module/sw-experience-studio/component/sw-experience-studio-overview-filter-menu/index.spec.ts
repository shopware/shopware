/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';

const slotStub = { template: '<div><slot /></div>' };

const GROUPS = [
    {
        key: 'kinds',
        label: 'Type',
        icon: 'regular-layout',
        options: [
            { value: 'product', label: 'Product page', active: true },
            { value: 'category', label: 'Category page', active: false },
        ],
    },
    {
        key: 'statuses',
        label: 'Status',
        icon: 'regular-circle',
        options: [{ value: 'published', label: 'Published', active: false }],
    },
];

const FLAGS = [
    { key: 'recent', label: 'Last 7 days', icon: 'regular-clock', active: true },
    { key: 'unused', label: 'Unused', icon: 'regular-eye-slash', active: false },
];

async function createWrapper(props: Record<string, unknown> = {}) {
    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-filter-menu', { sync: true }), {
        props: { groups: GROUPS, flags: FLAGS, ...props },
        global: {
            stubs: {
                'mt-dropdown-menu-root': slotStub,
                'mt-dropdown-menu-trigger': slotStub,
                'mt-dropdown-menu-portal': slotStub,
                'mt-dropdown-menu-sub': slotStub,
                'mt-action-menu': slotStub,
                'mt-action-menu-group': slotStub,
                // Like the item of Meteor, the stub hands the event to its `select` listener.
                'mt-action-menu-item': {
                    props: { icon: String, isSubTrigger: Boolean },
                    emits: ['select'],
                    template:
                        '<button type="button" :data-icon="icon" :data-sub-trigger="isSubTrigger || undefined" @click="$emit(\'select\', $event)"><slot /></button>',
                },
                'mt-button': {
                    template: '<button type="button" class="trigger-stub"><slot name="iconFront" /><slot /></button>',
                },
                'mt-icon': true,
            },
        },
    });

    const options = () => wrapper.findAll('.sw-experience-studio-overview-filter-menu__option');
    const flags = () => wrapper.findAll('.sw-experience-studio-overview-filter-menu__flag');
    // The menu stays open when the listener prevents the default of the event.
    const select = (filter: string) => {
        const event = new MouseEvent('click', { cancelable: true });

        wrapper.get(`[data-filter="${filter}"]`).element.dispatchEvent(event);

        return event;
    };

    return { wrapper, options, flags, select };
}

describe('module/sw-experience-studio/component/sw-experience-studio-overview-filter-menu', () => {
    /** @characterization */
    it('offers a submenu for each filter with values, with a tick for each active value', async () => {
        const { wrapper, options } = await createWrapper();

        expect(wrapper.get('.trigger-stub').text()).toBe('sw-experience-studio.overview.filter.label');
        expect(
            wrapper.findAll('[data-sub-trigger]').map((trigger) => [trigger.text(), trigger.attributes('data-icon')]),
        ).toEqual([
            ['Type', 'regular-layout'],
            ['Status', 'regular-circle'],
        ]);
        expect(options().map((option) => option.attributes('data-filter'))).toEqual([
            'kinds-product',
            'kinds-category',
            'statuses-published',
        ]);
        expect(options().map((option) => option.text())).toEqual([
            'Product page',
            'Category page',
            'Published',
        ]);
        expect(options().map((option) => option.attributes('role'))).toEqual([
            'menuitemcheckbox',
            'menuitemcheckbox',
            'menuitemcheckbox',
        ]);
        expect(options().map((option) => option.attributes('aria-checked'))).toEqual([
            'true',
            'false',
            'false',
        ]);
        expect(options().map((option) => option.attributes('data-off'))).toEqual([
            undefined,
            'true',
            'true',
        ]);
    });

    /** @characterization */
    it('offers the filters that are only on or off, with a tick instead of the icon of an active one', async () => {
        const { flags } = await createWrapper();

        expect(flags().map((flag) => flag.attributes('data-filter'))).toEqual([
            'recent',
            'unused',
        ]);
        expect(flags().map((flag) => flag.text())).toEqual([
            'Last 7 days',
            'Unused',
        ]);
        expect(flags().map((flag) => flag.attributes('role'))).toEqual([
            'menuitemcheckbox',
            'menuitemcheckbox',
        ]);
        expect(flags().map((flag) => flag.attributes('aria-checked'))).toEqual([
            'true',
            'false',
        ]);
        expect(flags().map((flag) => flag.classes('is--active'))).toEqual([
            true,
            false,
        ]);
        expect(flags().map((flag) => flag.attributes('data-icon'))).toEqual([
            'regular-checkmark-xs',
            'regular-eye-slash',
        ]);
    });

    /** @characterization */
    it('offers neither a submenu nor a flag that it does not get', async () => {
        const { wrapper, options, flags } = await createWrapper({ groups: [], flags: [] });

        expect(wrapper.find('[data-sub-trigger]').exists()).toBe(false);
        expect(options()).toHaveLength(0);
        expect(flags()).toHaveLength(0);
    });

    /**
     * The menu does not change the filter itself: its listener does, and keeps the menu open with the event.
     * @characterization
     */
    it('tells which value or flag the merchant ticks or unticks, with the event of the menu', async () => {
        const { wrapper, select } = await createWrapper();

        const valueEvent = select('kinds-product');
        const otherValueEvent = select('statuses-published');
        const flagEvent = select('unused');

        const toggledValues = wrapper.emitted<[string, string, Event]>('toggle-value') ?? [];
        const toggledFlags = wrapper.emitted<[string, Event]>('toggle-flag') ?? [];

        expect(toggledValues.map(([group, value]) => [group, value])).toEqual([
            [
                'kinds',
                'product',
            ],
            [
                'statuses',
                'published',
            ],
        ]);
        expect(toggledValues[0][2]).toBe(valueEvent);
        expect(toggledValues[1][2]).toBe(otherValueEvent);
        expect(toggledFlags.map(([flag]) => flag)).toEqual(['unused']);
        expect(toggledFlags[0][1]).toBe(flagEvent);
    });
});
