/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { defineComponent } from 'vue';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';

function item(name: string, labelIds: string[] = []): ContentSystemLayoutOverviewItem {
    return {
        id: name.toLowerCase().replace(/\s+/g, '-'),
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
        labelIds,
    };
}

const legal: ContentSystemLayoutLabel = { id: 'legal', name: 'Legal', color: 'teal', itemCount: 1 };
const autumn: ContentSystemLayoutLabel = { id: 'autumn', name: 'Autumn 2026', color: 'orange', itemCount: 0 };

const summerSale = item('Summer sale');
const inspiration = item('Inspiration');
const imprint = item('Imprint', ['legal']);

// The card emits the events of its button, see the card.
const cardStub = {
    props: [
        'item',
        'labels',
        'selected',
        'allowCheck',
        'checked',
    ],
    emits: [
        'click',
        'dblclick',
        'keydown',
        'check',
    ],
    template: `<div class="card-stub" :data-checked="checked">
        <button
            type="button"
            :data-item-id="item.id"
            :data-labels="labels.map((label) => label.id).join(',')"
            :aria-pressed="selected"
            @click="$emit('click', $event)"
            @dblclick="$emit('dblclick', $event)"
            @keydown="$emit('keydown', $event)"
        >{{ item.name }}</button>
        <input
            v-if="allowCheck"
            type="checkbox"
            :data-check-item="item.id"
            :checked="checked"
            @change="$emit('check', $event.target.checked)"
        >
        <slot name="actions" />
    </div>`,
};

const checkboxStub = {
    props: [
        'modelValue',
        'partial',
    ],
    emits: ['update:modelValue'],
    template:
        '<input type="checkbox" :checked="modelValue" :data-partial="partial" @change="$emit(\'update:modelValue\', $event.target.checked)">',
};

let wrapper: VueWrapper | null = null;

function focusedItemId(): string | undefined {
    return (document.activeElement as HTMLElement | null)?.dataset.itemId;
}

async function createWrapper(props: Record<string, unknown> = {}, slots: Record<string, string> = {}) {
    const mounted = mount(await wrapTestComponent('sw-experience-studio-overview-grid', { sync: true }), {
        props: {
            items: [
                summerSale,
                inspiration,
                imprint,
            ],
            ...props,
        },
        slots,
        attachTo: document.body,
        global: { stubs: { 'sw-experience-studio-overview-card': cardStub, 'mt-checkbox': checkboxStub } },
    });
    wrapper = mounted;

    const card = (id: string) => mounted.get(`[data-item-id="${id}"]`);

    return { wrapper: mounted, card };
}

describe('module/sw-experience-studio/component/sw-experience-studio-overview-grid', () => {
    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
    });

    /** @characterization */
    it('shows a card for each item with all labels and marks the selected one', async () => {
        const { wrapper: grid } = await createWrapper({
            labels: [
                legal,
                autumn,
            ],
            selectedId: 'inspiration',
        });
        const cards = grid.findAll('[data-item-id]');

        expect(cards.map((card) => card.text())).toEqual([
            'Summer sale',
            'Inspiration',
            'Imprint',
        ]);
        expect(cards.map((card) => card.attributes('aria-pressed'))).toEqual([
            'false',
            'true',
            'false',
        ]);
        expect(cards.map((card) => card.attributes('data-labels'))).toEqual([
            'legal,autumn',
            'legal,autumn',
            'legal,autumn',
        ]);
    });

    /**
     * Enter or Space on a card triggers a click without a count, and the focus moves to the details then.
     * @characterization
     */
    it('selects the clicked item and moves the focus to its details only for a click of the keyboard', async () => {
        const { wrapper: grid, card } = await createWrapper();

        // `trigger` cannot set the count of clicks.
        card('summer-sale').element.dispatchEvent(new MouseEvent('click', { bubbles: true, detail: 1 }));
        card('inspiration').element.dispatchEvent(new MouseEvent('click', { bubbles: true, detail: 0 }));
        await flushPromises();

        expect(grid.emitted('select')).toEqual([
            [
                summerSale,
                false,
            ],
            [
                inspiration,
                true,
            ],
        ]);
    });

    /** @characterization */
    it('opens an item with a double click and with Ctrl and Enter', async () => {
        const { wrapper: grid, card } = await createWrapper();

        await card('summer-sale').trigger('dblclick');
        await card('imprint').trigger('keydown', { key: 'Enter', ctrlKey: true });

        expect(grid.emitted('open')).toEqual([[summerSale], [imprint]]);
        expect(grid.emitted('select')).toBeUndefined();
    });

    /**
     * The grid is one row of cards for the keyboard: the next card is to the right or below, the previous one to the
     * left or above.
     * @characterization
     */
    it('selects the next and the previous item with the arrow keys and moves the focus to it', async () => {
        const { wrapper: grid, card } = await createWrapper({ selectedId: 'inspiration' });

        await card('inspiration').trigger('keydown', { key: 'ArrowRight' });

        expect(grid.emitted('select')).toEqual([
            [
                imprint,
                false,
            ],
        ]);
        expect(focusedItemId()).toBe('imprint');

        await card('inspiration').trigger('keydown', { key: 'ArrowUp' });

        expect(grid.emitted('select')?.[1]).toEqual([
            summerSale,
            false,
        ]);
        expect(focusedItemId()).toBe('summer-sale');

        // There is no item before the first one and none after the last one.
        await card('summer-sale').trigger('keydown', { key: 'ArrowLeft' });
        await card('imprint').trigger('keydown', { key: 'ArrowDown' });

        expect(grid.emitted('select')).toHaveLength(2);
    });

    /** @characterization */
    it.each([
        { name: 'closes the details with Escape while an item is selected', selectedId: 'summer-sale', closed: 1 },
        { name: 'ignores Escape while no item is selected', selectedId: null, closed: 0 },
    ])('$name', async ({ selectedId, closed }) => {
        const { wrapper: grid, card } = await createWrapper({ selectedId });

        await card('summer-sale').trigger('keydown', { key: 'Escape' });

        expect(grid.emitted('close-details') ?? []).toHaveLength(closed);
    });

    /** @characterization */
    it('shows the actions for the checked items over the cards, with the checkbox of the page', async () => {
        const slots = { 'bulk-actions': '<span class="bulk-actions-stub">Bulk actions</span>' };
        const { wrapper: unchecked } = await createWrapper({ allowCheck: true }, slots);

        expect(unchecked.find('.sw-experience-studio-overview-grid__bulk').exists()).toBe(false);
        expect(unchecked.findAll('[data-check-item]')).toHaveLength(3);
        unchecked.unmount();

        const { wrapper: grid } = await createWrapper(
            { allowCheck: true, checkedIds: ['inspiration', 'other-page'] },
            slots,
        );
        const bulk = grid.get('.sw-experience-studio-overview-grid__bulk');

        expect(bulk.find('.bulk-actions-stub').exists()).toBe(true);
        expect(bulk.get('[data-check-page]').attributes('data-partial')).toBe('true');
        expect(grid.findAll('.card-stub').map((card) => card.attributes('data-checked'))).toEqual([
            'false',
            'true',
            'false',
        ]);
    });

    /** @characterization */
    it('checks an item with its checkbox and all items of the page with the checkbox of the page', async () => {
        const { wrapper: grid } = await createWrapper({ allowCheck: true, checkedIds: ['inspiration'] });

        await grid.get<HTMLInputElement>('[data-check-item="imprint"]').setValue(true);
        await grid.get<HTMLInputElement>('[data-check-page]').setValue(true);

        expect(grid.emitted('check')).toEqual([
            [
                imprint,
                true,
            ],
        ]);
        expect(grid.emitted('check-page')).toEqual([[true]]);
        expect(grid.emitted('select')).toBeUndefined();
    });

    /** @characterization */
    it('puts the actions of each item into its card', async () => {
        const slots = {
            'item-actions':
                '<template #item-actions="{ item }"><span class="item-actions-stub">{{ item.name }}</span></template>',
        };
        const { wrapper: withActions } = await createWrapper({ hasActions: true }, slots);

        expect(withActions.findAll('.item-actions-stub').map((actions) => actions.text())).toEqual([
            'Summer sale',
            'Inspiration',
            'Imprint',
        ]);
        withActions.unmount();

        const { wrapper: withoutActions } = await createWrapper({}, slots);

        expect(withoutActions.find('.item-actions-stub').exists()).toBe(false);
        expect(withoutActions.find('[data-check-item]').exists()).toBe(false);
    });

    /**
     * The Overview puts the focus back on the item through a ref to the grid when the details close.
     * @characterization
     */
    it('puts the focus on the card of an item on request of its parent', async () => {
        const grid = await wrapTestComponent('sw-experience-studio-overview-grid', { sync: true });
        wrapper = mount(
            defineComponent({
                components: { 'sw-experience-studio-overview-grid': grid },
                data: () => ({
                    items: [
                        summerSale,
                        inspiration,
                        imprint,
                    ],
                }),
                template: `<div>
                    <sw-experience-studio-overview-grid ref="grid" :items="items" />
                    <button type="button" class="focus-stub" @click="$refs.grid.focusItem('imprint')"></button>
                </div>`,
            }),
            { attachTo: document.body, global: { stubs: { 'sw-experience-studio-overview-card': cardStub } } },
        );

        await wrapper.get('.focus-stub').trigger('click');

        expect(focusedItemId()).toBe('imprint');
    });
});
