/**
 * @sw-package discovery
 */
import { shallowMount } from '@vue/test-utils';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';

function item(id: string, name: string): ContentSystemLayoutOverviewItem {
    return {
        id,
        name,
        kind: 'landing_page',
        status: 'published',
        lastEditedAt: '2026-12-01T10:00:00.000+00:00',
        createdAt: '2026-11-01T09:00:00.000+00:00',
        usage: null,
        assignedCount: 0,
        keptLandingPageCount: 0,
        unused: false,
        default: false,
        defaultSalesChannels: [],
        workspaces: [],
        labelIds: [],
    };
}

const summerSale = item('summer-sale', 'Summer sale');
const inspiration = item('inspiration', 'Inspiration');

async function createWrapper(props: Record<string, unknown> = {}, slots: Record<string, string> = {}) {
    const wrapper = shallowMount(await wrapTestComponent('sw-experience-studio-overview-table', { sync: true }), {
        props: {
            items: [
                summerSale,
                inspiration,
            ],
            columns: ['status'],
            sort: { field: 'name', direction: 'asc' },
            ...props,
        },
        slots,
        global: {
            stubs: {
                'mt-checkbox': {
                    props: [
                        'modelValue',
                        'partial',
                    ],
                    emits: ['update:modelValue'],
                    template:
                        '<input type="checkbox" :checked="modelValue" :data-partial="partial" @change="$emit(\'update:modelValue\', $event.target.checked)">',
                },
            },
        },
    });

    const checkAll = () => wrapper.get<HTMLInputElement>('.sw-experience-studio-overview-table__check-all');
    const checkItem = (id: string) => wrapper.get<HTMLInputElement>(`[data-check-item="${id}"]`);

    return { wrapper, checkAll, checkItem };
}

describe('module/sw-experience-studio/component/sw-experience-studio-overview-table', () => {
    /**
     * The name always comes first; a column the list cannot be sorted by gets no `aria-sort` and no button.
     * @characterization
     */
    it('has a head for the name and each given column with the sort order on the sorted one', async () => {
        const { wrapper } = await createWrapper({
            columns: [
                'status',
                'lastEdit',
                'labels',
            ],
            sort: { field: 'lastEdit', direction: 'desc' },
        });
        const heads = wrapper.findAll('thead th');

        expect(heads.map((head) => head.text())).toEqual([
            'sw-experience-studio.overview.sort.name',
            'sw-experience-studio.overview.sort.status',
            'sw-experience-studio.overview.sort.lastEdit',
            'sw-experience-studio.overview.label.title',
        ]);
        expect(heads.map((head) => head.attributes('aria-sort'))).toEqual([
            'none',
            'none',
            'descending',
            undefined,
        ]);
        expect(heads[3].find('button').exists()).toBe(false);
    });

    /** @characterization */
    it('emits the field of a clicked column head', async () => {
        const { wrapper } = await createWrapper({ sort: { field: 'name', direction: 'asc' } });

        expect(wrapper.get('thead th').attributes('aria-sort')).toBe('ascending');

        await wrapper.get('thead [data-column="status"]').trigger('click');
        await wrapper.get('thead [data-column="name"]').trigger('click');

        expect(wrapper.emitted('sort')).toEqual([
            ['status'],
            ['name'],
        ]);
    });

    /**
     * The checked ids may include items of other pages, which do not count for the page.
     * @characterization
     */
    it.each([
        { checkedIds: ['other-page'], checked: false, partial: false },
        { checkedIds: ['summer-sale'], checked: false, partial: true },
        {
            checkedIds: [
                'summer-sale',
                'inspiration',
                'other-page',
            ],
            checked: true,
            partial: false,
        },
    ])('checks all with $checkedIds checked: $checked, partly: $partial', async ({ checkedIds, checked, partial }) => {
        const { checkAll } = await createWrapper({ allowCheck: true, checkedIds });

        expect(checkAll().element.checked).toBe(checked);
        expect(checkAll().attributes('data-partial')).toBe(String(partial));
    });

    /** @characterization */
    it.each([
        { checkedIds: ['summer-sale'], emitted: true },
        {
            checkedIds: [
                'summer-sale',
                'inspiration',
            ],
            emitted: false,
        },
    ])('emits the checking of the page as $emitted for $checkedIds checked', async ({ checkedIds, emitted }) => {
        const { wrapper, checkAll } = await createWrapper({ allowCheck: true, checkedIds });

        await checkAll().setValue(emitted);

        expect(wrapper.emitted('check-page')).toEqual([[emitted]]);
    });

    /** @characterization */
    it('emits the item of a row checkbox with its new state', async () => {
        const { wrapper, checkItem } = await createWrapper({ allowCheck: true, checkedIds: ['inspiration'] });

        expect(checkItem('summer-sale').element.checked).toBe(false);
        expect(checkItem('inspiration').element.checked).toBe(true);
        expect(wrapper.findAll('tbody tr')[1].classes()).toContain('is--checked');

        await checkItem('summer-sale').setValue(true);
        await checkItem('inspiration').setValue(false);

        expect(wrapper.emitted('check')).toEqual([
            [
                summerSale,
                true,
            ],
            [
                inspiration,
                false,
            ],
        ]);
    });

    /**
     * The Overview does not check an item when the most items are checked already, and the checkbox shows that.
     * @characterization
     */
    it('shows the checked items again after a click that did not change them', async () => {
        const { wrapper, checkAll, checkItem } = await createWrapper({ allowCheck: true, checkedIds: ['inspiration'] });

        await checkItem('summer-sale').setValue(true);
        await checkAll().setValue(true);
        await flushPromises();

        expect(wrapper.emitted('check')).toEqual([
            [
                summerSale,
                true,
            ],
        ]);
        expect(wrapper.emitted('check-page')).toEqual([[true]]);
        expect(checkItem('summer-sale').element.checked).toBe(false);
        expect(checkItem('inspiration').element.checked).toBe(true);
        expect(checkAll().element.checked).toBe(false);
        expect(checkAll().element.indeterminate).toBe(true);
    });

    /** @characterization */
    it('has no checkboxes without allowCheck', async () => {
        const { wrapper } = await createWrapper();

        expect(wrapper.find('.sw-experience-studio-overview-table__check').exists()).toBe(false);
    });

    /**
     * While items are checked, the actions on them cover the column heads, outside the cells of the table.
     * @characterization
     */
    it('shows the bulk actions over the column heads while items are checked', async () => {
        const slots = { 'bulk-actions': '<span class="bulk-actions-stub">Bulk actions</span>' };
        const unchecked = await createWrapper({ allowCheck: true }, slots);
        const checked = await createWrapper({ allowCheck: true, checkedIds: ['other-page'] }, slots);
        const sortButtons = (view: typeof checked) =>
            view.wrapper.findAll('thead .sw-experience-studio-overview-table__column-sort');

        expect(unchecked.wrapper.find('.bulk-actions-stub').exists()).toBe(false);
        expect(sortButtons(unchecked).map((button) => button.attributes('tabindex'))).toEqual([
            undefined,
            undefined,
        ]);

        const bulk = checked.wrapper.get('.sw-experience-studio-overview-table__bulk');
        expect(bulk.find('.bulk-actions-stub').exists()).toBe(true);
        expect(bulk.element.closest('table')).toBeNull();
        expect(checked.wrapper.find('[data-column-head="status"]').exists()).toBe(true);
        // The sort buttons below the actions are no stop of the tab order; the checkbox of the page stays one.
        expect(sortButtons(checked).map((button) => button.attributes('tabindex'))).toEqual([
            '-1',
            '-1',
        ]);
        expect(checked.checkAll().attributes('tabindex')).toBeUndefined();
    });

    /**
     * A screen reader names the column head of a cell. While the actions for the checked items showed in a head cell
     * that spanned all columns, it named the actions as the column of each cell.
     * @behavior
     * @see https://www.w3.org/WAI/WCAG22/Understanding/info-and-relationships
     * @seeException WCAG is the decision, there is no Shopware thread for it.
     */
    it('keeps the column head of each cell while items are checked', async () => {
        const { wrapper } = await createWrapper(
            {
                allowCheck: true,
                hasActions: true,
                checkedIds: ['inspiration'],
                columns: [
                    'status',
                    'labels',
                ],
            },
            { 'bulk-actions': '<span class="bulk-actions-stub">Bulk actions</span>' },
        );
        const heads = wrapper.findAll('thead th');

        expect(wrapper.find('.bulk-actions-stub').exists()).toBe(true);
        expect(heads.map((head) => head.attributes('scope'))).toEqual([
            'col',
            'col',
            'col',
            'col',
            'col',
        ]);
        expect(heads.map((head) => head.attributes('colspan'))).toEqual([
            undefined,
            undefined,
            undefined,
            undefined,
            undefined,
        ]);
        expect(heads[0].find('.sw-experience-studio-overview-table__check-all').exists()).toBe(true);
        expect(heads.slice(1).map((head) => head.text())).toEqual([
            'sw-experience-studio.overview.sort.name',
            'sw-experience-studio.overview.sort.status',
            'sw-experience-studio.overview.label.title',
            'sw-experience-studio.overview.itemMenu.column',
        ]);
        wrapper.findAll('tbody tr').forEach((row) => {
            expect(row.element.children).toHaveLength(heads.length);
        });
    });

    /** @characterization */
    it.each([
        [
            true,
            [
                'Summer sale',
                'Inspiration',
            ],
        ],
        [false, []],
    ])('hands each item to the item actions only with hasActions %s', async (hasActions, names) => {
        const { wrapper } = await createWrapper(
            { hasActions },
            {
                'item-actions':
                    '<template #item-actions="{ item }"><span class="item-actions-stub">{{ item.name }}</span></template>',
            },
        );

        expect(wrapper.findAll('.item-actions-stub').map((actions) => actions.text())).toEqual(names);
        expect(wrapper.find('.sw-experience-studio-overview-table__actions').exists()).toBe(hasActions);
    });

    /** @characterization */
    it('marks the item button of the selected row as pressed', async () => {
        const { wrapper } = await createWrapper({ selectedId: 'inspiration' });

        expect(wrapper.get('[data-item-id="summer-sale"]').attributes('aria-pressed')).toBe('false');
        expect(wrapper.get('[data-item-id="inspiration"]').attributes('aria-pressed')).toBe('true');
        expect(wrapper.findAll('tbody tr')[1].classes()).toContain('is--selected');
    });

    /**
     * A long name ends with an ellipsis in its column, which has a maximum width, so the tooltip shows it whole.
     * @characterization
     */
    it('shows the whole name of an item in a tooltip', async () => {
        const { wrapper } = await createWrapper();

        expect(wrapper.get('[data-item-id="summer-sale"]').attributes('title')).toBe('Summer sale');
    });
});
