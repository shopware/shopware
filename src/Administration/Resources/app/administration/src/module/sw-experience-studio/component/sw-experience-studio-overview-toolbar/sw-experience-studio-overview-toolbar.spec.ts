/**
 * @sw-package discovery
 */
import { shallowMount } from '@vue/test-utils';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import type { LayoutOverviewFilter } from '../../util/layout-overview.util';
import type { FilterKey } from '../../util/layout-overview-filter.util';

const EMPTY_FILTER: LayoutOverviewFilter = {
    kinds: [],
    statuses: [],
    recent: false,
    unused: false,
    inWorkspace: false,
    labels: [],
};

const ALL_FILTERS: FilterKey[] = [
    'kinds',
    'statuses',
    'labels',
    'recent',
    'unused',
    'inWorkspace',
];

const legal: ContentSystemLayoutLabel = { id: 'legal', name: 'Legal', color: 'teal', itemCount: 0 };

async function createWrapper(props: Record<string, unknown> = {}) {
    const wrapper = shallowMount(await wrapTestComponent('sw-experience-studio-overview-toolbar', { sync: true }), {
        props: {
            search: '',
            filter: EMPTY_FILTER,
            offeredFilters: ALL_FILTERS,
            columns: [
                'status',
                'lastEdit',
            ],
            selectedColumns: ['status'],
            displayMode: 'table',
            sort: { field: 'name', direction: 'asc' },
            ...props,
        },
        global: {
            stubs: {
                'sw-experience-studio-overview-filter-menu': {
                    props: [
                        'groups',
                        'flags',
                    ],
                    emits: [
                        'toggle-value',
                        'toggle-flag',
                    ],
                    // Like the menu items of Meteor, the stub hands the event to the listener.
                    template: `<div>
                        <div v-for="group in groups" :key="group.key" :data-group="group.key">
                            <button
                                v-for="option in group.options"
                                :key="option.value"
                                type="button"
                                :data-value="option.value"
                                @click="$emit('toggle-value', group.key, option.value, $event)"
                            ></button>
                        </div>
                        <button
                            v-for="flag in flags"
                            :key="flag.key"
                            type="button"
                            :data-flag="flag.key"
                            @click="$emit('toggle-flag', flag.key, $event)"
                        ></button>
                    </div>`,
                },
                'sw-experience-studio-overview-column-menu': {
                    props: [
                        'columns',
                        'modelValue',
                    ],
                    template: '<div class="column-menu-stub"></div>',
                },
                'sw-experience-studio-overview-filter-pills': {
                    props: ['pills'],
                    emits: ['remove'],
                    template:
                        '<span><button v-for="pill in pills" :key="pill.key" type="button" :data-pill="pill.key" @click="$emit(\'remove\', pill.key)">{{ pill.label }}</button></span>',
                },
                'mt-button': { template: '<button type="button"><slot /></button>' },
                'mt-select': {
                    props: [
                        'modelValue',
                        'options',
                    ],
                    emits: ['update:modelValue'],
                    template:
                        '<select :value="modelValue" @change="$emit(\'update:modelValue\', $event.target.value)"><option v-for="option in options" :key="option.value" :value="option.value">{{ option.label }}</option></select>',
                },
                'mt-segmented-control': {
                    props: ['actions'],
                    template:
                        '<div><button v-for="action in actions" :key="action.id" type="button" :data-display="action.id" :aria-pressed="action.isPressed" @click="action.onClick()"></button></div>',
                },
            },
        },
    });

    // The Filter menu stays open when the listener prevents the default of the event.
    const selectInFilterMenu = (selector: string) => {
        const event = new MouseEvent('click', { cancelable: true });

        wrapper.get(selector).element.dispatchEvent(event);

        return event;
    };
    const pills = () => wrapper.findAll('[data-pill]');
    const exists = (element: string) => wrapper.find(`.sw-experience-studio-overview-toolbar__${element}`).exists();

    return { wrapper, selectInFilterMenu, pills, exists };
}

describe('module/sw-experience-studio/component/sw-experience-studio-overview-toolbar', () => {
    /**
     * Preventing the default of the menu event keeps the Filter menu open for the next change.
     * @characterization
     */
    it('emits the filter with a toggled value and keeps the filter menu open', async () => {
        const { wrapper, selectInFilterMenu } = await createWrapper({ filter: { ...EMPTY_FILTER, kinds: ['product'] } });

        const event = selectInFilterMenu('[data-group="kinds"] [data-value="category"]');

        expect(event.defaultPrevented).toBe(true);
        expect(wrapper.emitted('update:filter')).toEqual([
            [
                {
                    ...EMPTY_FILTER,
                    kinds: [
                        'product',
                        'category',
                    ],
                },
            ],
        ]);
    });

    /** @characterization */
    it('emits the filter with a toggled flag and keeps the filter menu open', async () => {
        const { wrapper, selectInFilterMenu } = await createWrapper({ filter: { ...EMPTY_FILTER, unused: true } });

        const event = selectInFilterMenu('[data-flag="unused"]');

        expect(event.defaultPrevented).toBe(true);
        expect(wrapper.emitted('update:filter')).toEqual([[EMPTY_FILTER]]);
    });

    /** @characterization */
    it('shows each set value and each set flag as a pill', async () => {
        const { pills } = await createWrapper({
            filter: {
                ...EMPTY_FILTER,
                kinds: [
                    'product',
                    'category',
                ],
                recent: true,
            },
        });

        expect(pills().map((pill) => pill.attributes('data-pill'))).toEqual([
            'kinds-product',
            'kinds-category',
            'recent',
        ]);
        expect(pills().map((pill) => pill.text())).toEqual([
            'sw-experience-studio.overview.kind.product',
            'sw-experience-studio.overview.kind.category',
            'sw-experience-studio.overview.filter.recent',
        ]);
    });

    /** @characterization */
    it('emits the filter without the value or the flag of a removed pill', async () => {
        const filter: LayoutOverviewFilter = {
            ...EMPTY_FILTER,
            kinds: [
                'product',
                'category',
            ],
            recent: true,
        };
        const { wrapper } = await createWrapper({ filter });

        await wrapper.get('[data-pill="kinds-product"]').trigger('click');
        await wrapper.get('[data-pill="recent"]').trigger('click');

        expect(wrapper.emitted('update:filter')).toEqual([
            [{ ...filter, kinds: ['category'] }],
            [{ ...filter, recent: false }],
        ]);
    });

    /** @characterization */
    it.each([
        {
            offeredFilters: [
                'statuses',
                'unused',
            ],
            groups: ['statuses'],
            flags: ['unused'],
        },
        {
            offeredFilters: [
                'kinds',
                'labels',
                'inWorkspace',
            ],
            groups: [
                'kinds',
                'labels',
            ],
            flags: ['inWorkspace'],
        },
    ])('hands only the offered filters $offeredFilters to the filter menu', async ({ offeredFilters, groups, flags }) => {
        const { wrapper } = await createWrapper({ offeredFilters, labels: [legal] });

        expect(wrapper.findAll('[data-group]').map((group) => group.attributes('data-group'))).toEqual(groups);
        expect(wrapper.findAll('[data-flag]').map((flag) => flag.attributes('data-flag'))).toEqual(flags);
    });

    /** @characterization */
    it('shows no pill for a set filter that it does not offer', async () => {
        const { pills } = await createWrapper({
            filter: { ...EMPTY_FILTER, kinds: ['product'], unused: true, labels: ['legal'] },
            offeredFilters: [
                'statuses',
                'recent',
            ],
            labels: [legal],
        });

        expect(pills()).toHaveLength(0);
    });

    /** @characterization */
    it.each([
        ['table', true],
        ['grid', false],
    ])('shows the column menu in the %s: %s', async (displayMode, shown) => {
        const { wrapper } = await createWrapper({ displayMode });

        expect(wrapper.find('.column-menu-stub').exists()).toBe(shown);
    });

    /** @characterization */
    it.each([
        { view: 'an unchanged view', isViewChanged: false, allowSaveView: true, reset: false, saveView: false },
        { view: 'a changed view without saving', isViewChanged: true, allowSaveView: false, reset: true, saveView: false },
        { view: 'a changed view with saving', isViewChanged: true, allowSaveView: true, reset: true, saveView: true },
    ])('shows the reset and the save button for $view', async ({ isViewChanged, allowSaveView, reset, saveView }) => {
        const { exists } = await createWrapper({ isViewChanged, allowSaveView });

        expect(exists('reset')).toBe(reset);
        expect(exists('save-view')).toBe(saveView);
    });

    /** @characterization */
    it('emits the reset and the saving of the view', async () => {
        const { wrapper } = await createWrapper({ isViewChanged: true, allowSaveView: true });

        await wrapper.get('.sw-experience-studio-overview-toolbar__reset').trigger('click');
        await wrapper.get('.sw-experience-studio-overview-toolbar__save-view').trigger('click');

        expect(wrapper.emitted('reset')).toHaveLength(1);
        expect(wrapper.emitted('save-view')).toHaveLength(1);
    });

    /**
     * The grid has no column heads, so the toolbar sorts it.
     * @characterization
     */
    it('emits the sort field that the grid is sorted by in the same direction', async () => {
        const { wrapper } = await createWrapper({ displayMode: 'grid', sort: { field: 'name', direction: 'desc' } });
        const select = wrapper.get('.sw-experience-studio-overview-toolbar__sort-field');

        expect(select.findAll('option').map((option) => option.attributes('value'))).toEqual([
            'name',
            'kind',
            'status',
            'lastEdit',
            'usage',
        ]);

        await select.setValue('lastEdit');

        expect(wrapper.emitted('sort')).toEqual([
            [
                'lastEdit',
                'desc',
            ],
        ]);
    });

    /** @characterization */
    it.each([
        ['asc', 'desc'],
        ['desc', 'asc'],
    ])('reverses the sort direction %s of the grid to %s', async (direction, reversed) => {
        const { wrapper } = await createWrapper({ displayMode: 'grid', sort: { field: 'lastEdit', direction } });

        await wrapper.get('.sw-experience-studio-overview-toolbar__sort-direction').trigger('click');

        expect(wrapper.emitted('sort')).toEqual([
            [
                'lastEdit',
                reversed,
            ],
        ]);
    });

    /** @characterization */
    it('leaves the sort order of the table to its column heads', async () => {
        const { exists } = await createWrapper({ displayMode: 'table' });

        expect(exists('sort')).toBe(false);
        expect(exists('sort-direction')).toBe(false);
    });

    /** @characterization */
    it('emits a different display mode only', async () => {
        const { wrapper } = await createWrapper({ displayMode: 'grid' });
        const grid = wrapper.get('[data-display="grid"]');
        const table = wrapper.get('[data-display="table"]');

        expect(grid.attributes('aria-pressed')).toBe('true');
        expect(table.attributes('aria-pressed')).toBe('false');

        await grid.trigger('click');
        await table.trigger('click');

        expect(wrapper.emitted('update:displayMode')).toEqual([['table']]);
    });
});
