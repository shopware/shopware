/**
 * @sw-package discovery
 */
import { shallowMount } from '@vue/test-utils';
import type { LayoutOverviewColumn } from '../../util/layout-overview.util';

const slotStub = { template: '<div><slot /></div>' };

async function createWrapper(columns: LayoutOverviewColumn[], modelValue: LayoutOverviewColumn[]) {
    const wrapper = shallowMount(await wrapTestComponent('sw-experience-studio-overview-column-menu', { sync: true }), {
        props: { columns, modelValue },
        global: {
            stubs: {
                'mt-dropdown-menu-root': slotStub,
                'mt-dropdown-menu-trigger': slotStub,
                'mt-dropdown-menu-portal': slotStub,
                'mt-action-menu': slotStub,
                // Like the item of Meteor, the stub hands the event to its `select` listener.
                'mt-action-menu-item': {
                    emits: ['select'],
                    template: '<button type="button" @click="$emit(\'select\', $event)"><slot /></button>',
                },
            },
        },
    });

    const options = () => wrapper.findAll('.sw-experience-studio-overview-column-menu__option');
    // The menu stays open when the listener prevents the default of the event.
    const select = (column: LayoutOverviewColumn) => {
        const event = new MouseEvent('click', { cancelable: true });

        wrapper.get(`[data-column-option="${column}"]`).element.dispatchEvent(event);

        return event;
    };

    return { wrapper, options, select };
}

describe('module/sw-experience-studio/component/sw-experience-studio-overview-column-menu', () => {
    /**
     * A column that is selected but not offered is not in the menu.
     * @characterization
     */
    it('offers the given columns with a tick for each selected one', async () => {
        const { options } = await createWrapper(
            [
                'status',
                'lastEdit',
                'labels',
            ],
            [
                'status',
                'created',
            ],
        );

        expect(options().map((option) => option.attributes('data-column-option'))).toEqual([
            'status',
            'lastEdit',
            'labels',
        ]);
        expect(options().map((option) => option.text())).toEqual([
            'sw-experience-studio.overview.sort.status',
            'sw-experience-studio.overview.sort.lastEdit',
            'sw-experience-studio.overview.label.title',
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

    /**
     * The selection keeps the columns that the menu does not offer at the moment, in the order of the table.
     * @characterization
     */
    it('emits the selection with a ticked column and keeps the menu open', async () => {
        const { wrapper, select } = await createWrapper(
            [
                'status',
                'lastEdit',
            ],
            [
                'created',
                'status',
            ],
        );

        const event = select('lastEdit');

        expect(event.defaultPrevented).toBe(true);
        expect(wrapper.emitted('update:modelValue')).toEqual([
            [
                [
                    'status',
                    'lastEdit',
                    'created',
                ],
            ],
        ]);
    });

    /** @characterization */
    it('emits the selection without an unticked column and keeps the menu open', async () => {
        const { wrapper, select } = await createWrapper(
            [
                'status',
                'lastEdit',
            ],
            [
                'status',
                'created',
            ],
        );

        const event = select('status');

        expect(event.defaultPrevented).toBe(true);
        expect(wrapper.emitted('update:modelValue')).toEqual([[['created']]]);
    });
});
