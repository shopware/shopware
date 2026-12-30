/**
 * @sw-package after-sales
 */
/* eslint-disable sw-deprecation-rules/private-feature-declarations -- helpers for the specs of this module, not public API */
import { createMemoryHistory, createRouter, routerKey } from 'vue-router';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import fixture from './dashboard-news.fixture.json';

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

export function mockNews({
    items = fixture.items as DashboardNewsItem[],
    dismissed = [] as unknown,
    getNews = jest.fn().mockResolvedValue({ items }),
    search = jest.fn().mockResolvedValue({ data: { 'core.dashboardNews': dismissed } }),
    upsert = jest.fn().mockResolvedValue(undefined),
    can = (): boolean => true,
    fetchAppModules = jest.fn().mockResolvedValue([]),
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

    return {
        services: { getNews, search, upsert, fetchAppModules },
        mocks: { $t: mockTranslate },
        provide: { [routerKey as symbol]: router },
    };
}
