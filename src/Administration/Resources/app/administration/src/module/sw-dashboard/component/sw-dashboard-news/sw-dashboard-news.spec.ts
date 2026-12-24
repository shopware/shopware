/**
 * @sw-package after-sales
 */
import { mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import type { AppModuleDefinition } from 'src/core/service/api/app-modules.service';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import fixture from '../../_fixtures/dashboard-news.fixture.json';

const highlight = (id: string): DashboardNewsItem => ({
    id,
    type: 'highlight',
    startDate: '2026-12-01T00:00:00Z',
    title: `Title ${id}`,
    text: `Text ${id}`,
    action: { url: 'https://www.shopware.com/' },
});

const row = (id: string): DashboardNewsItem => ({ ...highlight(id), type: 'row' });

const appRow: DashboardNewsItem = {
    ...row('app'),
    action: { route: 'sw.extension.module', params: { appName: 'SwagExampleApp' } },
};
const exampleApp: AppModuleDefinition = {
    name: 'SwagExampleApp',
    label: {},
    mainModule: { source: 'https://example.com' },
    modules: [],
};

const router = createRouter({
    history: createMemoryHistory(),
    routes: [
        { name: 'sw.extension.store.landing-page', path: '/store', component: {} },
        {
            name: 'sw.extension.config',
            path: '/config/:namespace',
            component: {},
            meta: { privilege: 'system.plugin_maintain' },
        },
        { name: 'sw.extension.module', path: '/module/:appName/:moduleName?', component: {} },
    ],
});

async function createWrapper({
    items = fixture.items as DashboardNewsItem[],
    dismissed = [] as unknown,
    getNews = jest.fn().mockResolvedValue({ items }),
    search = jest.fn().mockResolvedValue({ data: { 'core.dashboardNews': dismissed } }),
    upsert = jest.fn().mockResolvedValue(undefined),
    can = (): boolean => true,
    fetchAppModules = jest.fn().mockResolvedValue([]),
    attachTo = undefined as HTMLElement | undefined,
} = {}) {
    const wrapper = mount(await wrapTestComponent('sw-dashboard-news', { sync: true }), {
        attachTo,
        global: {
            stubs: {
                'sw-dashboard-news-highlight': {
                    props: ['item', 'link', 'wide'],
                    template:
                        '<div class="highlight" :class="{ \'is--wide\': wide }" :data-link="link.component" @click="$emit(\'dismiss\', item.id)">{{ item.id }}</div>',
                },
                'sw-dashboard-news-row': {
                    props: ['item', 'link'],
                    template:
                        '<li class="row" :data-link="link.component" @click="$emit(\'dismiss\', item.id)">{{ item.id }}</li>',
                },
                'mt-skeleton-bar': true,
            },
            mocks: { $t: (path: string) => path, $router: router },
            provide: {
                dashboardNewsService: { getNews },
                userConfigService: { search, upsert },
                acl: { can },
                appModulesService: { fetchAppModules },
            },
        },
    });

    return { wrapper, getNews, search, upsert, fetchAppModules };
}

const rowIds = (wrapper: Awaited<ReturnType<typeof createWrapper>>['wrapper']) =>
    wrapper.findAll('.row').map((node) => node.text());

describe('src/module/sw-dashboard/component/sw-dashboard-news', () => {
    beforeEach(() => {
        const appsStore = Shopware.Store.get('shopwareApps');
        appsStore.apps = [];
        appsStore.appsLoaded = false;
    });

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

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('uses the apps the admin menu has loaded', async () => {
        const appsStore = Shopware.Store.get('shopwareApps');
        appsStore.apps = [exampleApp];
        appsStore.appsLoaded = true;
        const { wrapper, fetchAppModules } = await createWrapper({ items: [appRow, row('r1')] });
        await flushPromises();

        expect(rowIds(wrapper)).toEqual(['app', 'r1']);
        expect(fetchAppModules).not.toHaveBeenCalled();
    });

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])(
        'keeps the skeleton until it has loaded the apps the admin menu has not loaded yet',
        async () => {
            let resolveApps: (apps: AppModuleDefinition[]) => void = () => {};
            const fetchAppModules = jest.fn().mockReturnValue(
                new Promise<AppModuleDefinition[]>((resolve) => {
                    resolveApps = resolve;
                }),
            );
            const items = [
                appRow,
                ...[
                    'r1',
                    'r2',
                    'r3',
                    'r4',
                    'r5',
                ].map(row),
            ];
            const { wrapper } = await createWrapper({ items, fetchAppModules });
            await flushPromises();

            expect(wrapper.find('mt-skeleton-bar-stub').exists()).toBe(true);
            expect(rowIds(wrapper)).toEqual([]);

            resolveApps([exampleApp]);
            await flushPromises();

            expect(fetchAppModules).toHaveBeenCalledTimes(1);
            expect(rowIds(wrapper)).toEqual([
                'app',
                'r1',
                'r2',
                'r3',
                'r4',
            ]);
            expect(Shopware.Store.get('shopwareApps').apps).toEqual([exampleApp]);
            expect(Shopware.Store.get('shopwareApps').appsLoaded).toBe(true);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])(
        'hides the pages of apps when the apps cannot be loaded and keeps the items when they arrive later',
        async () => {
            const items = [
                appRow,
                ...[
                    'r1',
                    'r2',
                    'r3',
                    'r4',
                    'r5',
                ].map(row),
            ];
            const { wrapper } = await createWrapper({ items, fetchAppModules: jest.fn().mockRejectedValue(new Error()) });
            await flushPromises();

            expect(rowIds(wrapper)).toEqual([
                'r1',
                'r2',
                'r3',
                'r4',
                'r5',
            ]);

            const appsStore = Shopware.Store.get('shopwareApps');
            expect(appsStore.appsLoaded).toBe(false);

            appsStore.apps = [exampleApp];
            appsStore.appsLoaded = true;
            await flushPromises();

            expect(rowIds(wrapper)).toEqual([
                'r1',
                'r2',
                'r3',
                'r4',
                'r5',
            ]);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('requests no apps when no item opens the page of an app', async () => {
        const { fetchAppModules } = await createWrapper();
        await flushPromises();

        expect(fetchAppModules).not.toHaveBeenCalled();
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

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('hides items that were dismissed before', async () => {
        const { wrapper, search } = await createWrapper({ dismissed: ['release-6-7-18'] });
        await flushPromises();

        expect(search).toHaveBeenCalledWith(['core.dashboardNews']);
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
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('keeps an item hidden when saving fails', async () => {
        const upsert = jest.fn().mockRejectedValue(new Error('fail'));
        const { wrapper } = await createWrapper({ items: [row('r1'), row('r2')], upsert });
        await flushPromises();

        await wrapper.find('.row').trigger('click');
        await flushPromises();

        expect(wrapper.findAll('.row').map((node) => node.text())).toEqual(['r2']);
    });
});
