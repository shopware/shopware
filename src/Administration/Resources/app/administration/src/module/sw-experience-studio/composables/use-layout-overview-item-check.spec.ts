/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { defineComponent, h, ref } from 'vue';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import useLayoutOverviewItemCheck from './use-layout-overview-item-check';
import type { UseLayoutOverviewItemCheckReturn } from './use-layout-overview-item-check';

function item(name: string): ContentSystemLayoutOverviewItem {
    return {
        id: name.toLowerCase(),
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

const HOME = item('Home');
const SALE = item('Sale');
const ITEMS = [HOME, SALE];

let wrapper: VueWrapper | null = null;

/** A list with a checkbox for each item and one for the page, as the grid and the table render them. */
function mountList({ checkedIds = [] as string[], allowCheck = true, items = ITEMS } = {}) {
    const onCheck = jest.fn();
    const onCheckPage = jest.fn();
    let check!: UseLayoutOverviewItemCheckReturn;

    wrapper = mount(
        defineComponent({
            setup() {
                const root = ref<HTMLElement | null>(null);
                check = useLayoutOverviewItemCheck({
                    items: () => items,
                    checkedIds: () => checkedIds,
                    allowCheck: () => allowCheck,
                    root,
                    onCheck,
                    onCheckPage,
                });

                return () =>
                    h('div', { ref: root }, [
                        h('span', { 'data-check-page': '' }, [h('input', { type: 'checkbox' })]),
                        ...items.map((entry) => h('input', { type: 'checkbox', 'data-check-item': entry.id })),
                    ]);
            },
        }),
    );

    const input = (selector: string) => wrapper!.get<HTMLInputElement>(`${selector} input, input${selector}`).element;

    return { check, onCheck, onCheckPage, input };
}

describe('module/sw-experience-studio/composables/use-layout-overview-item-check', () => {
    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
    });

    /** @characterization */
    it.each([
        { case: 'no item', checkedIds: [], allowCheck: true, checking: false, page: false, partly: false },
        {
            case: 'an item of another page',
            checkedIds: ['other'],
            allowCheck: true,
            checking: true,
            page: false,
            partly: false,
        },
        { case: 'one item of the page', checkedIds: ['home'], allowCheck: true, checking: true, page: false, partly: true },
        {
            case: 'all items of the page',
            checkedIds: ['home', 'sale'],
            allowCheck: true,
            checking: true,
            page: true,
            partly: false,
        },
        {
            case: 'an item without checkboxes',
            checkedIds: ['home'],
            allowCheck: false,
            checking: false,
            page: false,
            partly: true,
        },
    ])('tells whether items are checked with $case checked', ({ checkedIds, allowCheck, checking, page, partly }) => {
        const { check } = mountList({ checkedIds, allowCheck });

        expect(check.isChecking.value).toBe(checking);
        expect(check.isPageChecked.value).toBe(page);
        expect(check.isPagePartlyChecked.value).toBe(partly);
        expect(check.isChecked('home')).toBe(checkedIds.includes('home'));
    });

    /** @characterization */
    it('does not count an empty page as checked', () => {
        const { check } = mountList({ checkedIds: ['home'], items: [] });

        expect(check.isPageChecked.value).toBe(false);
        expect(check.isPagePartlyChecked.value).toBe(false);
    });

    /**
     * The Overview does not check an item when the most items are checked already, and the checkboxes show that.
     * @characterization
     */
    it('passes each click on and shows the checked items again afterwards', async () => {
        const { check, onCheck, onCheckPage, input } = mountList({ checkedIds: ['home'] });
        input('[data-check-item="sale"]').checked = true;
        input('[data-check-page]').checked = true;

        check.onCheck(SALE, true);
        check.onCheckPage();
        await flushPromises();

        expect(onCheck).toHaveBeenCalledWith(SALE, true);
        expect(onCheckPage).toHaveBeenCalledWith(true);
        expect(input('[data-check-item="home"]').checked).toBe(true);
        expect(input('[data-check-item="sale"]').checked).toBe(false);
        expect(input('[data-check-page]').checked).toBe(false);
        expect(input('[data-check-page]').indeterminate).toBe(true);
    });

    /** @characterization */
    it('unchecks the page when all its items are checked', () => {
        const { check, onCheckPage } = mountList({ checkedIds: ['home', 'sale'] });

        check.onCheckPage();

        expect(onCheckPage).toHaveBeenCalledWith(false);
    });
});
