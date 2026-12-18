/**
 * @sw-package discovery
 */
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import useLayoutOverviewSelection, { LAYOUT_OVERVIEW_SELECTION_LIMIT } from './use-layout-overview-selection';

function item(overrides: Partial<ContentSystemLayoutOverviewItem>): ContentSystemLayoutOverviewItem {
    return {
        id: (overrides.name ?? 'layout').toLowerCase().replace(/\s+/g, '-'),
        name: 'Layout',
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
        ...overrides,
    };
}

const HOME = item({ name: 'Home' });
const SALE = item({ name: 'Sale' });
const SPRING = item({ name: 'Spring' });
const SUMMER = item({ name: 'Summer' });

/** Items with the ids `item-1` to `item-<count>`. */
function items(count: number): ContentSystemLayoutOverviewItem[] {
    return Array.from({ length: count }, (_value, index) => item({ name: `Item ${index + 1}` }));
}

describe('module/sw-experience-studio/composables/use-layout-overview-selection', () => {
    /** @characterization */
    it('starts without a selected item', () => {
        const selection = useLayoutOverviewSelection();

        expect(selection.checkedItems.value).toEqual([]);
        expect(selection.checkedIds.value).toEqual([]);
    });

    /** @characterization */
    it('selects items in the order the merchant selects them, each once', () => {
        const { setChecked, checkedIds } = useLayoutOverviewSelection();

        setChecked(SALE, true);
        setChecked(HOME, true);
        setChecked(HOME, true);

        expect(checkedIds.value).toEqual([
            'sale',
            'home',
        ]);
    });

    /** @characterization */
    it('removes only the given item from the selection', () => {
        const { setChecked, setAllChecked, checkedIds } = useLayoutOverviewSelection();
        setAllChecked([HOME, SALE, SPRING], true);

        setChecked(SALE, false);
        setChecked(SUMMER, false);

        expect(checkedIds.value).toEqual([
            'home',
            'spring',
        ]);
    });

    /**
     * The checkbox of the table header selects the items of the current page, and items of other pages stay selected.
     * @characterization
     */
    it('selects all given items and keeps the other selected items', () => {
        const { setChecked, setAllChecked, checkedIds } = useLayoutOverviewSelection();
        setChecked(SUMMER, true);
        setChecked(HOME, true);

        setAllChecked([HOME, SALE, SPRING], true);

        expect(checkedIds.value).toEqual([
            'summer',
            'home',
            'sale',
            'spring',
        ]);
    });

    /** @characterization */
    it('removes all given items from the selection and keeps the other selected items', () => {
        const selection = useLayoutOverviewSelection();
        selection.setAllChecked([SUMMER, HOME, SALE], true);

        selection.setAllChecked([HOME, SALE, SPRING], false);

        expect(selection.checkedItems.value).toEqual([SUMMER]);
    });

    /** @characterization */
    it('clears the selection', () => {
        const selection = useLayoutOverviewSelection();
        selection.setAllChecked([HOME, SALE], true);

        selection.clearChecked();

        expect(selection.checkedIds.value).toEqual([]);
    });

    /**
     * Deleted items leave the selection.
     * @characterization
     */
    it('removes the items with the given ids from the selection', () => {
        const selection = useLayoutOverviewSelection();
        selection.setAllChecked([HOME, SALE, SPRING], true);

        selection.removeChecked(['home', 'spring', 'summer']);

        expect(selection.checkedItems.value).toEqual([SALE]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('selects at most 500 items, and one more after an item left the selection @spec:ES-MANAGE-049', () => {
        const all = items(600);
        const { setChecked, setAllChecked, checkedIds } = useLayoutOverviewSelection();

        expect(LAYOUT_OVERVIEW_SELECTION_LIMIT).toBe(500);
        expect(setAllChecked(all.slice(0, 500), true)).toBe(true);

        expect(setChecked(all[500], true)).toBe(false);
        expect(checkedIds.value).toHaveLength(500);
        expect(checkedIds.value).not.toContain('item-501');

        expect(setChecked(all[0], false)).toBe(true);
        expect(setChecked(all[500], true)).toBe(true);
        expect(checkedIds.value).toHaveLength(500);
        expect(checkedIds.value).toContain('item-501');
    });

    /**
     * The checkbox of the table header selects the items of the page only until 500 items are selected, and the items
     * of the page that are selected already stay selected.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('selects the given items only up to 500 items and keeps the selected ones', () => {
        const all = items(520);
        const { setChecked, setAllChecked, checkedIds } = useLayoutOverviewSelection();
        setAllChecked(all.slice(0, 490), true);
        setChecked(all[519], true);

        expect(setAllChecked(all.slice(495), true)).toBe(false);

        expect(checkedIds.value).toHaveLength(500);
        expect(checkedIds.value.slice(489)).toEqual([
            'item-490',
            'item-496',
            'item-497',
            'item-498',
            'item-499',
            'item-500',
            'item-501',
            'item-502',
            'item-503',
            'item-504',
            'item-520',
        ]);
        expect(setChecked(all[519], true)).toBe(true);
        expect(setAllChecked(all.slice(495), false)).toBe(true);
        expect(checkedIds.value).toHaveLength(490);
    });

    /** @characterization */
    it('changes the selected items and keeps their order', () => {
        const labelId = 'a'.repeat(32);
        const selection = useLayoutOverviewSelection();
        selection.setAllChecked([SALE, HOME], true);

        selection.updateChecked((entry) => (entry.id === HOME.id ? { ...entry, labelIds: [labelId] } : entry));

        expect(selection.checkedItems.value).toEqual([
            SALE,
            { ...HOME, labelIds: [labelId] },
        ]);
    });
});
