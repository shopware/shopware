/**
 * @sw-package after-sales
 */
/* eslint-disable sw-deprecation-rules/private-feature-declarations -- helpers for the specs in this folder, not public API */
import { mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter, routerKey } from 'vue-router';
import type { AppModuleDefinition } from 'src/core/service/api/app-modules.service';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import fixture from '../../../_fixtures/dashboard-news.fixture.json';

const mockTranslate = (path: string, params?: { title: string }): string => (params ? `${path}:${params.title}` : path);

jest.mock('vue-i18n', () => ({ useI18n: () => ({ t: mockTranslate }) }));

const getService = Shopware.Service;

export const highlight = (id: string): DashboardNewsItem => ({
    id,
    type: 'highlight',
    startDate: '2026-12-01T00:00:00Z',
    title: `Title ${id}`,
    text: `Text ${id}`,
    action: { url: 'https://www.shopware.com/' },
});

export const row = (id: string): DashboardNewsItem => ({ ...highlight(id), type: 'row' });

export const appRow: DashboardNewsItem = {
    ...row('app'),
    action: { route: 'sw.extension.module', params: { appName: 'SwagExampleApp' } },
};

export const exampleApp: AppModuleDefinition = {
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

export async function createWrapper({
    items = fixture.items as DashboardNewsItem[],
    dismissed = [] as unknown,
    getNews = jest.fn().mockResolvedValue({ items }),
    search = jest.fn().mockResolvedValue({ data: { 'core.dashboardNews': dismissed } }),
    upsert = jest.fn().mockResolvedValue(undefined),
    can = (): boolean => true,
    fetchAppModules = jest.fn().mockResolvedValue([]),
    attachTo = undefined as HTMLElement | undefined,
} = {}) {
    const services: Record<string, unknown> = {
        dashboardNewsService: { getNews },
        userConfigService: { search, upsert },
        acl: { can },
        appModulesService: { fetchAppModules },
    };
    // The other services, such as the feature flags, stay as they are
    jest.spyOn(Shopware, 'Service').mockImplementation(
        ((name: keyof ServiceContainer): unknown => services[name] ?? getService(name)) as typeof Shopware.Service,
    );

    const wrapper = mount(await wrapTestComponent('sw-dashboard-news', { sync: true }), {
        attachTo,
        global: {
            stubs: {
                'sw-dashboard-news-highlight': {
                    props: ['item', 'link', 'wide'],
                    template:
                        '<div class="highlight" :class="{ \'is--wide\': wide }" :data-link="link.component" @click="$emit(\'dismiss\', item.id)"><a href="#">{{ item.id }}</a></div>',
                },
                'sw-dashboard-news-row': {
                    props: ['item', 'link'],
                    template:
                        '<li class="row" :data-link="link.component" @click="$emit(\'dismiss\', item.id)"><a href="#">{{ item.id }}</a></li>',
                },
                'mt-skeleton-bar': true,
            },
            mocks: { $t: mockTranslate },
            provide: { [routerKey as symbol]: router },
        },
    });

    return { wrapper, getNews, search, upsert, fetchAppModules };
}

export const rowIds = (wrapper: Awaited<ReturnType<typeof createWrapper>>['wrapper']) =>
    wrapper.findAll('.row').map((node) => node.text());

export function resetAppsStore() {
    const appsStore = Shopware.Store.get('shopwareApps');
    appsStore.apps = [];
    appsStore.appsLoaded = false;
}
