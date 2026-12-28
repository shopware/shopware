/**
 * @sw-package after-sales
 */
import { createWrapper, highlight, row, rowIds } from './sw-dashboard-news.fixtures';

describe('src/module/sw-dashboard/component/sw-dashboard-news - links', () => {
    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])(
        'hides items whose admin page cannot be opened before taking 3 highlights and 5 rows',
        async () => {
            const pageWithoutParam = { route: 'sw.extension.config' };
            const unknownPage = { route: 'sw.unknown.index' };
            const items = [
                { ...highlight('h0'), action: unknownPage },
                ...[
                    'h1',
                    'h2',
                    'h3',
                ].map(highlight),
                { ...row('r0'), action: pageWithoutParam },
                ...[
                    'r1',
                    'r2',
                    'r3',
                    'r4',
                    'r5',
                ].map(row),
            ];
            const { wrapper } = await createWrapper({ items });
            await flushPromises();

            expect(wrapper.findAll('.highlight').map((node) => node.text())).toEqual(['h1', 'h2', 'h3']);
            expect(wrapper.findAll('.row').map((node) => node.text())).toEqual([
                'r1',
                'r2',
                'r3',
                'r4',
                'r5',
            ]);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])(
        'hides an item without a link even when its id is the name of an object property',
        async () => {
            const { wrapper } = await createWrapper({
                items: [
                    { ...row('constructor'), action: { route: 'sw.unknown.index' } },
                    row('toString'),
                ],
            });
            await flushPromises();

            expect(rowIds(wrapper)).toEqual(['toString']);
            expect(wrapper.find('.row').attributes('data-link')).toBe('a');
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('hides items whose admin page the user may not open', async () => {
        const { wrapper } = await createWrapper({ can: () => false });
        await flushPromises();

        expect(wrapper.findAll('.highlight').map((node) => node.text())).toEqual(['release-6-7-18']);
        expect(wrapper.findAll('.row').map((node) => node.text())).toEqual(['store-tips']);
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('passes the resolved link to each item', async () => {
        const { wrapper } = await createWrapper({
            items: [highlight('h1'), { ...row('r1'), action: { route: 'sw.extension.store.landing-page' } }],
        });
        await flushPromises();

        expect(wrapper.find('.highlight').attributes('data-link')).toBe('a');
        expect(wrapper.find('.row').attributes('data-link')).toBe('router-link');
    });
});
