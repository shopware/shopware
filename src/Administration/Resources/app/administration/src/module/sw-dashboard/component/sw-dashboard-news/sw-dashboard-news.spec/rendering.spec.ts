/**
 * @sw-package after-sales
 */
import { RouterLinkStub } from '@vue/test-utils';
import { createWrapper, highlight, row } from './sw-dashboard-news.fixtures';

describe('src/module/sw-dashboard/component/sw-dashboard-news - rendering', () => {
    /** @characterization */
    it.deprecated('DASHBOARD_NEWS')('sends no request and renders nothing when the flag is off', async () => {
        const { wrapper, getNews, search } = await createWrapper();
        await flushPromises();

        expect(getNews).not.toHaveBeenCalled();
        expect(search).not.toHaveBeenCalled();
        expect(wrapper.find('.sw-dashboard-news').exists()).toBe(false);
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('shows a skeleton while loading', async () => {
        const { wrapper } = await createWrapper({ getNews: jest.fn().mockReturnValue(new Promise(() => {})) });
        await flushPromises();

        expect(wrapper.find('.sw-dashboard-news').exists()).toBe(true);
        expect(wrapper.find('mt-skeleton-bar-stub').exists()).toBe(true);
        expect(wrapper.find('.highlight').exists()).toBe(false);
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('splits the items into highlights and rows', async () => {
        const { wrapper } = await createWrapper();
        await flushPromises();

        expect(wrapper.find('section').attributes('aria-labelledby')).toBe('sw-dashboard-news-title');
        expect(wrapper.find('h2#sw-dashboard-news-title').exists()).toBe(true);
        expect(wrapper.findAll('.highlight').map((node) => node.text())).toEqual(['release-6-7-18']);
        expect(wrapper.findAll('.row').map((node) => node.text())).toEqual(['paypal-checkout-tips', 'store-tips']);
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('shows at most 3 highlights and 5 rows', async () => {
        const items = [
            ...[
                'h1',
                'h2',
                'h3',
                'h4',
            ].map(highlight),
            ...[
                'r1',
                'r2',
                'r3',
                'r4',
                'r5',
                'r6',
            ].map(row),
        ];
        const { wrapper } = await createWrapper({ items });
        await flushPromises();

        expect(wrapper.findAll('.highlight')).toHaveLength(3);
        expect(wrapper.findAll('.row')).toHaveLength(5);
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('shows the only highlight as a wide card', async () => {
        const { wrapper } = await createWrapper({ items: [highlight('h1'), row('r1')] });
        await flushPromises();

        expect(wrapper.find('.highlight').classes()).toContain('is--wide');
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('shows several highlights in the grid', async () => {
        const { wrapper } = await createWrapper({ items: [highlight('h1'), highlight('h2')] });
        await flushPromises();

        expect(wrapper.findAll('.highlight').map((node) => node.classes('is--wide'))).toEqual([false, false]);
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('links to the news page', async () => {
        const { wrapper } = await createWrapper();
        await flushPromises();
        const link = wrapper.findComponent(RouterLinkStub);

        expect(link.text()).toBe('sw-dashboard.news.showAll');
        expect(link.props('to')).toEqual({ name: 'sw.dashboard.news' });
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('hides the section when there are no items', async () => {
        const { wrapper } = await createWrapper({ items: [] });
        await flushPromises();

        expect(wrapper.find('.sw-dashboard-news').exists()).toBe(false);
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('hides the section when the request fails', async () => {
        const { wrapper } = await createWrapper({ getNews: jest.fn().mockRejectedValue(new Error('500')) });
        await flushPromises();

        expect(wrapper.find('.sw-dashboard-news').exists()).toBe(false);
    });
});
