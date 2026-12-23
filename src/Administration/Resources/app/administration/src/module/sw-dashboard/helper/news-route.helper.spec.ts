/**
 * @sw-package after-sales
 */
import { createMemoryHistory, createRouter } from 'vue-router';
import type AclService from 'src/app/service/acl.service';
import type { DashboardNewsAction } from 'src/core/service/api/dashboard-news.api.service';
import resolveNewsRoute from './news-route.helper';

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
        {
            name: 'sw.sales.channel.create',
            path: '/sales-channel/:typeId',
            redirect: { name: 'sw.sales.channel.create.base' },
            children: [
                {
                    name: 'sw.sales.channel.create.base',
                    path: 'base',
                    component: {},
                    meta: { privilege: 'sales_channel.creator' },
                },
            ],
        },
        {
            name: 'sw.example.index',
            path: '/example',
            component: {},
            children: [
                { name: 'sw.example.redirect', path: 'redirect', redirect: { name: 'sw.example.detail' } },
                { name: 'sw.example.detail', path: 'detail', component: {}, meta: { privilege: 'example.viewer' } },
            ],
        },
    ],
});

function createAcl(privileges: string[]) {
    return { can: (privilege: string) => privileges.includes(privilege) } as AclService;
}

describe('src/module/sw-dashboard/helper/news-route.helper', () => {
    /** @characterization */
    it.each<[string, { route: string; params?: Record<string, string> }, string[]]>([
        ['a page without a privilege', { route: 'sw.extension.store.landing-page' }, []],
        [
            'a page with a param and a privilege',
            { route: 'sw.extension.config', params: { namespace: 'SwagPayPal' } },
            ['system.plugin_maintain'],
        ],
        [
            'the page of an app',
            { route: 'sw.extension.module', params: { appName: 'SwagExampleApp', moduleName: 'start' } },
            ['app.SwagExampleApp'],
        ],
        [
            'a page that redirects to a page with a privilege',
            { route: 'sw.sales.channel.create', params: { typeId: 'storefront' } },
            ['sales_channel.creator'],
        ],
        ['a nested page that redirects to a page with a privilege', { route: 'sw.example.redirect' }, ['example.viewer']],
    ])('returns %s with its params', (_name, action, privileges) => {
        expect(resolveNewsRoute(action, router, createAcl(privileges))).toEqual({
            name: action.route,
            params: action.params,
        });
    });

    /** @characterization */
    it.each<[string, DashboardNewsAction, string[]]>([
        ['a link', { url: 'https://www.shopware.com/' }, []],
        ['a page that does not exist', { route: 'sw.unknown.index' }, []],
        ['a page without its param', { route: 'sw.extension.config' }, ['system.plugin_maintain']],
        ['a page the user may not open', { route: 'sw.extension.config', params: { namespace: 'SwagPayPal' } }, []],
        [
            'a page that redirects to a page the user may not open',
            { route: 'sw.sales.channel.create', params: { typeId: 'storefront' } },
            [],
        ],
        ['a nested page that redirects to a page the user may not open', { route: 'sw.example.redirect' }, []],
        ['the page of an app without its name', { route: 'sw.extension.module' }, ['app.SwagExampleApp']],
        [
            'the page of an app the user may not open',
            { route: 'sw.extension.module', params: { appName: 'SwagExampleApp' } },
            ['app.SwagOtherApp'],
        ],
    ])('returns nothing for %s', (_name, action, privileges) => {
        expect(resolveNewsRoute(action, router, createAcl(privileges))).toBeNull();
    });
});
