/**
 * @sw-package after-sales
 */
import { mount } from '@vue/test-utils';
import { useSnackbar } from '@shopware-ag/meteor-component-library';
import MtTabs from '@shopware-ag/meteor-component-library/dist/esm/MtTabs';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import { highlight, mockNews, row } from '../../_fixtures/dashboard-news.fixtures';

const { snackbars, clearSnackbars } = useSnackbar();
const POSITION_IDENTIFIER = 'sw-dashboard-news-page';

const createItem = (id: string, startDate: string): DashboardNewsItem => ({ ...row(id), startDate });

async function createWrapper({ attachTo, ...news }: Parameters<typeof mockNews>[0] & { attachTo?: HTMLElement } = {}) {
    const { services, mocks, provide } = mockNews(news);

    const wrapper = mount(await wrapTestComponent('sw-dashboard-news-page', { sync: true }), {
        attachTo,
        global: {
            // The wrapper of Shopware and the tabs of Meteor inside it have the same name, so a stub would replace both
            components: { 'mt-tabs': await wrapTestComponent('mt-tabs', { sync: true }) },
            stubs: {
                'mt-tabs': false,
                'sw-page': { template: '<div><slot name="smart-bar-header" /><slot name="content" /></div>' },
                'sw-card-view': { template: '<div><slot /></div>' },
                'sw-extension-component-section': { template: '<div class="extension-content"></div>' },
                'mt-skeleton-bar': true,
                'sw-dashboard-news-list': await wrapTestComponent('sw-dashboard-news-list', { sync: true }),
                'sw-dashboard-news-highlight': {
                    props: ['item', 'isDismissed'],
                    template:
                        '<div class="item"><a href="#">{{ item.id }}</a><button @click="$emit(isDismissed ? \'restore\' : \'dismiss\', item.id)"></button></div>',
                },
            },
            mocks,
            provide,
        },
    });
    await flushPromises();

    const tabs = () => wrapper.findAll('[role="tab"]');

    return {
        wrapper,
        ...services,
        tabLabels: () => tabs().map((tab) => tab.text()),
        openTab: async (index: number) => {
            await tabs()[index].trigger('click');
        },
        itemIds: () => wrapper.findAll('.item').map((item) => item.text()),
        clickItem: async (index: number) => {
            await wrapper.findAll('.item button')[index].trigger('click');
        },
        panel: () => wrapper.find('[role="tabpanel"]'),
    };
}

describe('src/module/sw-dashboard/page/sw-dashboard-news-page', () => {
    beforeEach(() => {
        clearSnackbars();
        Shopware.Store.get('tabs').tabItems = {};
    });

    /** @characterization */
    it('names the page in its header and in the browser tab', async () => {
        const { wrapper } = await createWrapper();
        const $createTitle = jest.fn((title: string) => `${title} | Dashboard`);
        const { metaInfo } = (await wrapTestComponent('sw-dashboard-news-page', { sync: true })) as {
            metaInfo: () => { title: string };
        };

        expect(wrapper.find('h2').text()).toBe('sw-dashboard.news.headline');
        expect(metaInfo.call({ $t: (key: string) => key, $createTitle })).toEqual({
            title: 'sw-dashboard.news.headline | Dashboard',
        });
    });

    /** @characterization */
    it('groups all items by month in the order of the feed', async () => {
        const { wrapper, itemIds } = await createWrapper({
            items: [
                createItem('n1', '2027-01-05T08:00:00Z'),
                createItem('n2', '2026-12-10T08:00:00Z'),
                createItem('n3', '2026-12-01T08:00:00Z'),
                createItem('n4', '2026-01-05T08:00:00Z'),
            ],
        });

        const months = wrapper.findAll('section').map((month) => ({
            headline: month.find('h2').text(),
            items: month.findAll('.item').map((item) => item.text()),
        }));

        expect(itemIds()).toHaveLength(4);
        expect(months).toEqual([
            { headline: 'January 2027', items: ['n1'] },
            { headline: 'December 2026', items: ['n2', 'n3'] },
            { headline: 'January 2026', items: ['n4'] },
        ]);
    });

    /** @characterization */
    it('shows more items than the dashboard', async () => {
        const items = Array.from({ length: 8 }, (_value, index) => highlight(`n${index}`));
        const { itemIds } = await createWrapper({ items });

        expect(itemIds()).toHaveLength(8);
    });

    /** @characterization */
    it('counts the items the user can open in both tabs, without expired ones', async () => {
        const { tabLabels, openTab, itemIds, panel } = await createWrapper({
            items: [
                row('n1'),
                row('n2'),
                { ...row('n3'), action: { route: 'sw.unknown' } },
                { ...row('n4'), action: { route: 'sw.unknown' } },
            ],
            dismissed: ['n2', 'n4', 'expired'],
        });

        expect(tabLabels()).toEqual(['sw-dashboard.news.tabAll\u20021', 'sw-dashboard.news.tabDismissed\u20021']);
        expect(itemIds()).toEqual(['n1']);
        expect(panel().attributes('aria-label')).toBe('sw-dashboard.news.tabAll\u20021');

        await openTab(1);

        expect(itemIds()).toEqual(['n2']);
        expect(panel().attributes('aria-label')).toBe('sw-dashboard.news.tabDismissed\u20021');
    });

    /** @characterization */
    it('leaves the content of an added tab to its extension', async () => {
        Shopware.Store.get('tabs').tabItems = {
            [POSITION_IDENTIFIER]: [{ label: 'Extension', componentSectionId: 'extension-tab' }],
        };
        const { wrapper, panel } = await createWrapper();

        // Without a layout, Meteor moves the third tab into a closed menu
        wrapper.getComponent(MtTabs).vm.$emit('new-item-active', 'extension-tab');
        await flushPromises();

        expect(wrapper.find('.extension-content').exists()).toBe(true);
        expect(panel().exists()).toBe(false);
    });

    /** @characterization */
    it('moves a dismissed item to the other tab, offers Undo and keeps the focus in the list', async () => {
        const { wrapper, upsert, tabLabels, itemIds, clickItem, openTab, panel } = await createWrapper({
            items: [row('n1'), row('n2')],
            attachTo: document.body,
        });

        await clickItem(0);

        expect(itemIds()).toEqual(['n2']);
        expect(tabLabels()).toEqual(['sw-dashboard.news.tabAll\u20021', 'sw-dashboard.news.tabDismissed\u20021']);
        expect(upsert).toHaveBeenCalledWith({ 'core.dashboardNews': ['n1'] });
        expect(snackbars.value).toHaveLength(1);
        expect(document.activeElement).toBe(panel().element);

        await openTab(1);
        expect(itemIds()).toEqual(['n1']);
        wrapper.unmount();
    });

    /** @characterization */
    it('restores an item without a snackbar', async () => {
        const { wrapper, upsert, itemIds, clickItem, openTab, panel } = await createWrapper({
            items: [row('n1'), row('n2'), row('n3')],
            dismissed: ['n1', 'n2'],
            attachTo: document.body,
        });
        await openTab(1);

        await clickItem(0);

        expect(itemIds()).toEqual(['n2']);
        expect(upsert).toHaveBeenCalledWith({ 'core.dashboardNews': ['n2'] });
        expect(snackbars.value).toHaveLength(0);
        expect(document.activeElement).toBe(panel().element);

        await openTab(0);
        expect(itemIds()).toEqual(['n1', 'n3']);
        wrapper.unmount();
    });

    /** @characterization */
    it('opens the tab with all items and focuses the restored one after Undo', async () => {
        const { wrapper, itemIds, clickItem, openTab } = await createWrapper({
            items: [row('n1'), row('n2')],
            attachTo: document.body,
        });
        await clickItem(1);
        await openTab(1);

        snackbars.value[0].link?.onClick?.();
        await flushPromises();

        expect(wrapper.find('[role="tab"][aria-selected="true"]').attributes('data-item-name')).toBe('all');
        expect(itemIds()).toEqual(['n1', 'n2']);
        expect(document.activeElement?.textContent).toBe('n2');
        wrapper.unmount();
    });

    /** @characterization */
    it('keeps at most one Undo per item', async () => {
        const { clickItem, openTab } = await createWrapper({ items: [row('n1')] });
        await clickItem(0);
        await openTab(1);

        await clickItem(0);
        expect(snackbars.value).toHaveLength(0);

        await openTab(0);
        await clickItem(0);
        expect(snackbars.value).toHaveLength(1);
    });

    /** @characterization */
    it('shows an error when a restore cannot be saved, also after the page is left', async () => {
        let failSave: (error: Error) => void = () => {};
        const { wrapper, itemIds, clickItem, openTab } = await createWrapper({
            items: [row('n1')],
            dismissed: ['n1'],
            upsert: jest.fn().mockReturnValue(
                new Promise((_resolve, reject) => {
                    failSave = reject;
                }),
            ),
        });
        await openTab(1);

        await clickItem(0);
        await flushPromises();
        expect(itemIds()).toEqual([]);

        wrapper.unmount();
        failSave(new Error('fail'));
        await flushPromises();

        expect(snackbars.value).toEqual([
            expect.objectContaining({ variant: 'error', message: 'sw-dashboard.news.saveError' }),
        ]);
    });

    describe('states', () => {
        /** @characterization */
        it('shows a skeleton and no counts while loading', async () => {
            const { wrapper, tabLabels, panel } = await createWrapper({
                getNews: jest.fn().mockReturnValue(new Promise(() => {})),
            });

            expect(wrapper.find('mt-skeleton-bar-stub').exists()).toBe(true);
            expect(panel().attributes('aria-busy')).toBe('true');
            expect(tabLabels()).toEqual(['sw-dashboard.news.tabAll', 'sw-dashboard.news.tabDismissed']);
        });

        /** @characterization */
        it.each([
            ['the feed is empty', { items: [] }],
            ['the user can open no item', { items: [{ ...row('n1'), action: { route: 'sw.unknown' } }] }],
        ])('shows in both tabs that there are no news when %s', async (_name, news) => {
            const { panel, openTab } = await createWrapper(news);
            expect(panel().find('h2').text()).toBe('sw-dashboard.news.emptyState.noNews.headline');

            await openTab(1);
            expect(panel().find('h2').text()).toBe('sw-dashboard.news.emptyState.noNews.headline');
        });

        /** @characterization */
        it('shows that all news are dismissed', async () => {
            const { panel } = await createWrapper({ items: [row('n1')], dismissed: ['n1'] });

            expect(panel().find('h2').text()).toBe('sw-dashboard.news.emptyState.allDismissed.headline');
            expect(panel().text()).toContain('sw-dashboard.news.emptyState.allDismissed.description');
            expect(panel().find('button').exists()).toBe(false);
        });

        /** @characterization */
        it('shows that nothing is dismissed', async () => {
            const { panel, openTab } = await createWrapper({ items: [row('n1')] });

            await openTab(1);

            expect(panel().find('h2').text()).toBe('sw-dashboard.news.emptyState.nothingDismissed.headline');
        });

        /** @characterization */
        it.each([
            [
                'news',
                {
                    getNews: jest
                        .fn()
                        .mockRejectedValueOnce(new Error('500'))
                        .mockResolvedValue({ items: [row('n1')] }),
                },
            ],
            [
                'dismissed ids',
                { items: [row('n1')], search: jest.fn().mockResolvedValueOnce(undefined).mockResolvedValue({ data: {} }) },
            ],
        ])('shows an error and tries again when the %s cannot be loaded', async (_name, news) => {
            const { wrapper, panel, itemIds, tabLabels } = await createWrapper({ ...news, attachTo: document.body });

            expect(panel().find('h2').text()).toBe('sw-dashboard.news.emptyState.error.headline');
            expect(tabLabels()).toEqual(['sw-dashboard.news.tabAll', 'sw-dashboard.news.tabDismissed']);
            expect(itemIds()).toEqual([]);

            await panel().find('button').trigger('click');
            await flushPromises();

            expect(itemIds()).toEqual(['n1']);
            expect(document.activeElement).toBe(panel().element);
            wrapper.unmount();
        });
    });
});
