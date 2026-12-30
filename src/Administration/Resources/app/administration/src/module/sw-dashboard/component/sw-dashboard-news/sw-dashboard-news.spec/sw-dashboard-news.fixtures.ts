/**
 * @sw-package after-sales
 */
/* eslint-disable sw-deprecation-rules/private-feature-declarations -- helpers for the specs in this folder, not public API */
import { mount, RouterLinkStub } from '@vue/test-utils';
import type { AppModuleDefinition } from 'src/core/service/api/app-modules.service';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import { highlight, mockNews, row } from '../../../_fixtures/dashboard-news.fixtures';

export { highlight, row };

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

export async function createWrapper({
    attachTo = undefined as HTMLElement | undefined,
    ...news
}: Parameters<typeof mockNews>[0] & { attachTo?: HTMLElement } = {}) {
    const { services, mocks, provide } = mockNews(news);

    const wrapper = mount(await wrapTestComponent('sw-dashboard-news', { sync: true }), {
        attachTo,
        global: {
            stubs: {
                'sw-dashboard-news-highlight': {
                    props: ['item', 'link', 'layout'],
                    template:
                        '<div class="highlight" :class="`is--${layout}`" :data-link="link.component" @click="$emit(\'dismiss\', item.id)"><a href="#">{{ item.id }}</a></div>',
                },
                'sw-dashboard-news-list': await wrapTestComponent('sw-dashboard-news-list', { sync: true }),
                'sw-dashboard-news-row': {
                    props: ['item', 'link'],
                    template:
                        '<div class="row" :data-link="link.component" @click="$emit(\'dismiss\', item.id)"><a href="#">{{ item.id }}</a></div>',
                },
                'router-link': RouterLinkStub,
                'mt-skeleton-bar': true,
            },
            mocks,
            provide,
        },
    });

    return { wrapper, ...services };
}

export const rowIds = (wrapper: Awaited<ReturnType<typeof createWrapper>>['wrapper']) =>
    wrapper.findAll('.row').map((node) => node.text());

export function resetAppsStore() {
    const appsStore = Shopware.Store.get('shopwareApps');
    appsStore.apps = [];
    appsStore.appsLoaded = false;
}
