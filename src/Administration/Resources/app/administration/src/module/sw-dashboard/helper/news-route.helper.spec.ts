/**
 * @sw-package after-sales
 */
import { createMemoryHistory, createRouter } from 'vue-router';
import type AclService from 'src/app/service/acl.service';
import type { AppModuleDefinition } from 'src/core/service/api/app-modules.service';
import type { DashboardNewsAction } from 'src/core/service/api/dashboard-news.api.service';
import resolveNewsRoute, { opensAppPage, resolveNewsLink } from './news-route.helper';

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

const apps: AppModuleDefinition[] = [
    {
        name: 'SwagExampleApp',
        label: {},
        mainModule: { source: 'https://example.com/main' },
        modules: [
            { name: 'start', label: {}, position: 1, source: 'https://example.com/start' },
            { name: 'group', label: {}, position: 2 },
        ],
    },
    { name: 'SwagModulesApp', label: {}, modules: [] },
];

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
            'the main page of an app',
            { route: 'sw.extension.module', params: { appName: 'SwagExampleApp' } },
            ['app.SwagExampleApp'],
        ],
        [
            'a page that redirects to a page with a privilege',
            { route: 'sw.sales.channel.create', params: { typeId: 'storefront' } },
            ['sales_channel.creator'],
        ],
        ['a nested page that redirects to a page with a privilege', { route: 'sw.example.redirect' }, ['example.viewer']],
    ])('returns %s with its params', (_name, action, privileges) => {
        expect(resolveNewsRoute(action, router, createAcl(privileges), apps)).toEqual({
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
        [
            'the page of an app that is not installed',
            { route: 'sw.extension.module', params: { appName: 'SwagMissingApp' } },
            ['app.SwagMissingApp'],
        ],
        [
            'a page an app does not have',
            { route: 'sw.extension.module', params: { appName: 'SwagExampleApp', moduleName: 'missing' } },
            ['app.SwagExampleApp'],
        ],
        [
            'a page of an app without a source',
            { route: 'sw.extension.module', params: { appName: 'SwagExampleApp', moduleName: 'group' } },
            ['app.SwagExampleApp'],
        ],
        [
            'the main page of an app without one',
            { route: 'sw.extension.module', params: { appName: 'SwagModulesApp' } },
            ['app.SwagModulesApp'],
        ],
    ])('returns nothing for %s', (_name, action, privileges) => {
        expect(resolveNewsRoute(action, router, createAcl(privileges), apps)).toBeNull();
    });

    /** @characterization */
    it.each<[DashboardNewsAction, boolean]>([
        [{ route: 'sw.extension.module', params: { appName: 'SwagExampleApp' } }, true],
        [{ route: 'sw.product.index' }, false],
        [{ url: 'https://www.shopware.com/' }, false],
    ])('tells whether %j opens the page of an app', (action, expected) => {
        expect(opensAppPage(action)).toBe(expected);
    });

    /** @characterization */
    it('links a url to a new tab', () => {
        expect(resolveNewsLink({ url: 'https://www.shopware.com/' }, router, createAcl([]), apps)).toEqual({
            component: 'a',
            attributes: { href: 'https://www.shopware.com/', target: '_blank', rel: 'noopener' },
            isExternal: true,
        });
    });

    /** @characterization */
    it('links an Admin page with its params', () => {
        const action = { route: 'sw.extension.config', params: { namespace: 'SwagPayPal' } };

        expect(resolveNewsLink(action, router, createAcl(['system.plugin_maintain']), apps)).toEqual({
            component: 'router-link',
            attributes: { to: { name: 'sw.extension.config', params: { namespace: 'SwagPayPal' } } },
            isExternal: false,
        });
    });

    /** @characterization */
    it('returns no link for an Admin page the user may not open', () => {
        const action = { route: 'sw.extension.config', params: { namespace: 'SwagPayPal' } };

        expect(resolveNewsLink(action, router, createAcl([]), apps)).toBeNull();
    });
});
