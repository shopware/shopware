/**
 * @sw-package after-sales
 */
import { useSnackbar } from '@shopware-ag/meteor-component-library';
import { createWrapper, highlight, row } from './sw-dashboard-news.fixtures';

const { snackbars, clearSnackbars } = useSnackbar();

describe('src/module/sw-dashboard/component/sw-dashboard-news - dismiss', () => {
    let finishSave: () => void = () => {};
    const createSlowUpsert = () =>
        jest.fn().mockReturnValueOnce(
            new Promise<void>((resolve) => {
                finishSave = resolve;
            }),
        );

    beforeEach(clearSnackbars);

    // The section waits for running saves, so an open one would block the next test
    afterEach(() => finishSave());

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('hides items that were dismissed before', async () => {
        const { wrapper, search } = await createWrapper({ dismissed: ['release-6-7-18'] });
        await flushPromises();

        expect(search).toHaveBeenCalledWith(['core.dashboardNews'], true);
        expect(wrapper.find('.highlight').exists()).toBe(false);
        expect(wrapper.findAll('.row')).toHaveLength(2);
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('shows no item before the dismissed ids are loaded', async () => {
        let resolveSearch: (value: unknown) => void = () => {};
        const search = jest.fn().mockReturnValue(
            new Promise((resolve) => {
                resolveSearch = resolve;
            }),
        );
        const { wrapper } = await createWrapper({ search });
        await flushPromises();

        expect(wrapper.find('.highlight').exists()).toBe(false);
        expect(wrapper.find('.row').exists()).toBe(false);

        resolveSearch({ data: { 'core.dashboardNews': ['release-6-7-18'] } });
        await flushPromises();

        expect(wrapper.find('.highlight').exists()).toBe(false);
        expect(wrapper.findAll('.row')).toHaveLength(2);
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS']).each([
        ['a missing value', undefined],
        ['a broken value', 'release-6-7-18'],
    ])('uses an empty list for %s', async (_name, stored) => {
        const { wrapper } = await createWrapper({ dismissed: stored });
        await flushPromises();

        expect(wrapper.findAll('.highlight')).toHaveLength(1);
        expect(wrapper.findAll('.row')).toHaveLength(2);
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('uses an empty list when the stored value cannot be loaded', async () => {
        const { wrapper } = await createWrapper({ search: jest.fn().mockResolvedValue(undefined) });
        await flushPromises();

        expect(wrapper.findAll('.highlight')).toHaveLength(1);
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('hides a dismissed item at once and saves the list', async () => {
        const { wrapper, upsert } = await createWrapper({ items: [highlight('h1'), row('r1'), row('r2')] });
        await flushPromises();

        await wrapper.find('.row').trigger('click');

        expect(wrapper.findAll('.row').map((node) => node.text())).toEqual(['r2']);
        expect(upsert).toHaveBeenCalledWith({ 'core.dashboardNews': ['r1'] });
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('moves the focus to the headline after a dismissal', async () => {
        const { wrapper } = await createWrapper({ items: [row('r1'), row('r2')], attachTo: document.body });
        await flushPromises();

        await wrapper.find('.row').trigger('click');
        await flushPromises();

        expect(document.activeElement).toBe(wrapper.find('h2').element);
        wrapper.unmount();
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('lets the next item move up after a dismissal', async () => {
        const items = [
            'h1',
            'h2',
            'h3',
            'h4',
        ].map(highlight);
        const { wrapper } = await createWrapper({ items });
        await flushPromises();

        expect(wrapper.findAll('.highlight').map((node) => node.text())).toEqual(['h1', 'h2', 'h3']);

        await wrapper.find('.highlight').trigger('click');

        expect(wrapper.findAll('.highlight').map((node) => node.text())).toEqual(['h2', 'h3', 'h4']);
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])(
        'drops duplicate ids and ids that are not in the feed when saving',
        async () => {
            const { wrapper, upsert } = await createWrapper({
                items: [row('r1'), row('r2')],
                dismissed: ['gone', 'r2', 'r2'],
            });
            await flushPromises();

            await wrapper.find('.row').trigger('click');

            expect(upsert).toHaveBeenCalledWith({ 'core.dashboardNews': ['r2', 'r1'] });
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('keeps at most 200 dismissed ids', async () => {
        const feed = Array.from({ length: 205 }, (_value, index) => row(`r${index}`));
        const dismissed = feed.slice(1, 205).map((item) => item.id);
        const { wrapper, upsert } = await createWrapper({ items: feed, dismissed });
        await flushPromises();

        await wrapper.find('.row').trigger('click');

        const [[payload]] = upsert.mock.calls as [[Record<string, string[]>]];
        const saved = payload['core.dashboardNews'];
        expect(saved).toHaveLength(200);
        expect(saved[saved.length - 1]).toBe('r0');
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('keeps an item hidden and shows an error when saving fails', async () => {
        const upsert = jest.fn().mockRejectedValue(new Error('fail'));
        const { wrapper } = await createWrapper({ items: [row('r1'), row('r2')], upsert });
        await flushPromises();

        await wrapper.find('.row').trigger('click');
        await flushPromises();

        expect(wrapper.findAll('.row').map((node) => node.text())).toEqual(['r2']);
        expect(snackbars.value).toContainEqual(
            expect.objectContaining({ variant: 'error', message: 'sw-dashboard.news.saveError' }),
        );
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS']).each([
        ['Unlock your store performance metrics with Shopware Analytics', 'Unlock your store performance metrics…'],
        ['Everything you need to know about personalisation', 'Everything you need to know about…'],
        ['Get ready for our next big release! 🚀 Learn more', 'Get ready for our next big release! 🚀…'],
    ])('offers Undo with the shortened title of the dismissed item "%s"', async (title, shortTitle) => {
        const { wrapper } = await createWrapper({ items: [{ ...highlight('h1'), title }] });
        await flushPromises();

        await wrapper.find('.highlight').trigger('click');

        expect(snackbars.value).toEqual([
            expect.objectContaining({
                message: `sw-dashboard.news.dismissMessage:${shortTitle}`,
                link: { text: 'sw-dashboard.news.undo', onClick: expect.any(Function) as () => void },
                duration: 10000,
            }),
        ]);
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS']).each([
        ['highlight', highlight],
        ['row', row],
    ])('brings a dismissed %s back in its place and focuses it after Undo', async (type, createItem) => {
        const items = [
            'n1',
            'n2',
            'n3',
            'n4',
            'n5',
            'n6',
        ].map(createItem);
        const { wrapper, upsert } = await createWrapper({ items, attachTo: document.body });
        await flushPromises();
        const shownIds = () => wrapper.findAll(`.${type}`).map((node) => node.text());
        const idsBefore = shownIds();

        await wrapper.findAll(`.${type}`)[1].trigger('click');
        expect(shownIds()).not.toContain('n2');

        snackbars.value[0].link?.onClick?.();
        await flushPromises();

        expect(shownIds()).toEqual(idsBefore);
        expect(document.activeElement?.textContent).toBe('n2');
        expect(upsert).toHaveBeenLastCalledWith({ 'core.dashboardNews': [] });
        wrapper.unmount();
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('keeps the way to the news page when all items are dismissed', async () => {
        const { wrapper } = await createWrapper({ items: [row('r1')] });
        await flushPromises();

        await wrapper.find('.row').trigger('click');
        expect(wrapper.find('.row').exists()).toBe(false);
        expect(wrapper.find('.sw-dashboard-news__show-all').exists()).toBe(true);

        snackbars.value[0].link?.onClick?.();
        await flushPromises();

        expect(wrapper.find('.row').text()).toBe('r1');
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('restores only the item of the clicked Undo', async () => {
        const { wrapper, upsert } = await createWrapper({ items: [row('r1'), row('r2'), row('r3')] });
        await flushPromises();
        await wrapper.find('.row').trigger('click');
        await wrapper.find('.row').trigger('click');

        snackbars.value[0].link?.onClick?.();
        await flushPromises();

        expect(wrapper.findAll('.row').map((node) => node.text())).toEqual(['r1', 'r3']);
        expect(upsert).toHaveBeenLastCalledWith({ 'core.dashboardNews': ['r2'] });
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('focuses the headline when the restored item has no free place', async () => {
        const items = [
            'h1',
            'h2',
            'h3',
            'h4',
        ].map(highlight);
        const { wrapper, upsert } = await createWrapper({ items, attachTo: document.body });
        await flushPromises();
        await wrapper.findAll('.highlight')[0].trigger('click');
        await wrapper.findAll('.highlight')[2].trigger('click');

        snackbars.value[0].link?.onClick?.();
        snackbars.value[1].link?.onClick?.();
        await flushPromises();

        expect(wrapper.findAll('.highlight').map((node) => node.text())).toEqual(['h1', 'h2', 'h3']);
        expect(document.activeElement).toBe(wrapper.find('h2').element);
        expect(upsert).toHaveBeenLastCalledWith({ 'core.dashboardNews': [] });
        wrapper.unmount();
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('restores the whole list after Undo at the limit of 200 ids', async () => {
        const items = Array.from({ length: 201 }, (_value, index) => row(`r${index}`));
        const dismissed = items.slice(0, 200).map((item) => item.id);
        const { wrapper, upsert } = await createWrapper({ items, dismissed });
        await flushPromises();

        await wrapper.find('.row').trigger('click');
        snackbars.value[0].link?.onClick?.();
        await flushPromises();

        expect(wrapper.findAll('.row').map((node) => node.text())).toEqual(['r200']);
        expect(upsert).toHaveBeenLastCalledWith({ 'core.dashboardNews': dismissed });
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('loads the stored list only after the saves of the last visit', async () => {
        const items = [row('r1'), row('r2')];
        const { wrapper: lastVisit } = await createWrapper({ items, upsert: createSlowUpsert() });
        await flushPromises();
        await lastVisit.find('.row').trigger('click');
        lastVisit.unmount();

        const { wrapper, search } = await createWrapper({ items, dismissed: ['r1'] });
        await flushPromises();
        expect(search).not.toHaveBeenCalled();

        finishSave();
        await flushPromises();
        expect(wrapper.findAll('.row').map((node) => node.text())).toEqual(['r2']);
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('saves the next list only after the running save', async () => {
        const upsert = createSlowUpsert();
        const { wrapper } = await createWrapper({ items: [row('r1'), row('r2')], upsert });
        await flushPromises();

        await wrapper.find('.row').trigger('click');
        snackbars.value[0].link?.onClick?.();
        await flushPromises();

        expect(upsert.mock.calls).toEqual([[{ 'core.dashboardNews': ['r1'] }]]);

        finishSave();
        await flushPromises();

        expect(upsert.mock.calls).toEqual([[{ 'core.dashboardNews': ['r1'] }], [{ 'core.dashboardNews': [] }]]);
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('keeps saving after a failed save', async () => {
        const upsert = jest.fn().mockRejectedValueOnce(new Error('fail'));
        const { wrapper } = await createWrapper({ items: [row('r1'), row('r2')], upsert });
        await flushPromises();

        await wrapper.find('.row').trigger('click');
        await wrapper.find('.row').trigger('click');
        await flushPromises();

        expect(upsert).toHaveBeenLastCalledWith({ 'core.dashboardNews': ['r1', 'r2'] });
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])(
        'hides an item without saving when the stored value cannot be loaded',
        async () => {
            const { wrapper, upsert } = await createWrapper({
                items: [row('r1'), row('r2')],
                search: jest.fn().mockResolvedValue(undefined),
            });
            await flushPromises();

            await wrapper.find('.row').trigger('click');
            await flushPromises();

            expect(wrapper.findAll('.row').map((node) => node.text())).toEqual(['r2']);
            expect(upsert).not.toHaveBeenCalled();
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('removes its snackbars when the section is left', async () => {
        const { wrapper } = await createWrapper({ items: [row('r1'), row('r2'), row('r3')] });
        await flushPromises();
        await wrapper.find('.row').trigger('click');
        await wrapper.find('.row').trigger('click');
        expect(snackbars.value).toHaveLength(2);

        wrapper.unmount();

        expect(snackbars.value).toHaveLength(0);
    });
});
