import * as VueRouter from 'vue-router';
import loginView from 'src/module/sw-login/view/sw-login-login';
import './index';

jest.mock('./acl', () => jest.fn());

/** @sw-package discovery */
describe('Experience Studio workspace routes', () => {
    it('registers a loadable grid editor', async () => {
        const loadEditor = Shopware.Component.getComponentRegistry().get('sw-experience-studio-grid-editor');

        expect(loadEditor).toBeDefined();
        expect(await loadEditor?.()).toBeTruthy();
    });

    it('uses the workspace canvas editor for every editor route of a workspace', () => {
        const routes = Shopware.Module.getModuleRegistry().get('sw-experience-studio')?.routes;

        expect(routes?.size).toBe(5);
        for (const name of ['editor', 'workspace']) {
            expect(routes?.get(`sw.experience.studio.${name}`)?.components).toEqual({
                default: 'sw-experience-studio-detail',
            });
        }
        expect(routes?.has('sw.experience.studio.create')).toBe(false);
    });

    /**
     * An item that the merchant opens outside of a workspace opens in the single editor. Without an ID, the single
     * editor opens the item that the merchant last had open there.
     * @behavior
     * @see specs/content/experience-studio/layout-single-editor.md
     * @seeException The decision is the agreed spec ES-SINGLE-EDITOR, which no GitHub thread holds.
     */
    it('opens an item outside of a workspace in the single editor, also without an ID', async () => {
        const route = Shopware.Module.getModuleRegistry()
            .get('sw-experience-studio')
            ?.routes.get('sw.experience.studio.detail');

        expect(route?.components).toEqual({ default: 'sw-experience-studio-single-editor' });
        expect(route?.path).toMatch(/\/detail\/:id\?$/);
        expect(await Shopware.Component.getComponentRegistry().get('sw-experience-studio-single-editor')?.()).toBeTruthy();
    });

    /**
     * The module opens on the Overview, in its own browser tab and without the navigation of the Administration.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
     */
    it('opens on the Overview in a new tab without the navigation of the Administration', () => {
        const module = Shopware.Module.getModuleRegistry().get('sw-experience-studio');

        expect(module?.routes.get('sw.experience.studio.index')?.components).toEqual({
            default: 'sw-experience-studio-overview',
        });
        for (const route of module?.routes.values() ?? []) {
            expect((route.meta as { noNav?: boolean } | undefined)?.noNav).toBe(true);
        }
        expect(module?.navigation?.[0]).toEqual(
            expect.objectContaining({ path: 'sw.experience.studio.index', target: '_blank' }),
        );
    });
});

/**
 * The behaviour is agreed in specs/content/experience-studio/preview-tab.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('Experience Studio preview tab route', () => {
    function previewRoute() {
        return Shopware.Module.getModuleRegistry().get('sw-experience-studio')?.routes.get('sw.experience.studio.preview');
    }

    /** @behavior */
    it('shows the preview tab without the main navigation @spec:ES-PREVIEW-TAB-002', () => {
        expect(previewRoute()?.components).toEqual({ default: 'sw-experience-studio-preview-tab' });
        expect(previewRoute()?.meta).toEqual(expect.objectContaining({ noNav: true }));
    });

    /** @behavior */
    it('needs the permission to view the Experience Studio @spec:ES-PREVIEW-TAB-006 @spec:ES-PREVIEW-TAB-019', () => {
        expect(previewRoute()?.meta).toEqual(expect.objectContaining({ privilege: 'experience_studio.viewer' }));
    });

    /** @behavior */
    it('reads the layout and every selection from the link @spec:ES-PREVIEW-TAB-005 @spec:ES-PREVIEW-TAB-006', () => {
        const props = (previewRoute()?.props as { default: (route: unknown) => unknown }).default({
            params: { layoutId: 'summer-sale' },
            query: {
                entityId: 'winter-boots',
                languageId: 'english',
                viewport: 'tablet-landscape',
                salesChannelId: 'storefront',
                unrelated: 'ignored',
            },
        });

        expect(props).toEqual({
            layoutId: 'summer-sale',
            selection: {
                entityId: 'winter-boots',
                languageId: 'english',
                viewport: 'tablet-landscape',
                salesChannelId: 'storefront',
            },
        });
    });
});

/**
 * The behaviour is agreed in specs/content/experience-studio/preview-tab.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('Experience Studio preview tab behind the login of the Administration', () => {
    type RouterFactory = {
        addRoutes: (routes: Array<Record<string, unknown>>) => void;
        createRouterInstance: () => VueRouter.Router;
    };
    const RouterFactory = Shopware.Classes._private.RouterFactory as unknown as new (...args: unknown[]) => RouterFactory;
    const view = { template: '<div></div>' };
    const forwardLogin = (loginView as unknown as { methods: { forwardLogin: (this: unknown) => Promise<void> } }).methods
        .forwardLogin;

    function createRouter(loggedIn: boolean) {
        const previewRoute = Shopware.Module.getModuleRegistry()
            .get('sw-experience-studio')
            ?.routes.get('sw.experience.studio.preview') as unknown as Record<string, unknown>;
        const factory = new RouterFactory(VueRouter, undefined, Shopware.Application.getContainer('factory').module, {
            isLoggedIn: () => loggedIn,
            isRefreshing: () => Promise.resolve(false),
            refreshToken: () => Promise.reject(new Error('not logged in')),
        });

        factory.addRoutes([
            { path: '/', name: 'core', component: view },
            { path: '/login', name: 'sw.login.index', component: view },
            { ...previewRoute, components: { default: view } },
        ]);

        return factory.createRouterInstance();
    }

    beforeAll(() => {
        // eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- The navigation guard reports activity to this service.
        Shopware.Service().register('userActivityService', () => ({
            getLastUserActivity: () => new Date(),
            updateLastUserActivity: () => {},
        }));
    });

    beforeEach(() => {
        sessionStorage.clear();
        // @ts-expect-error -- The ACL service of the test setup reads the roles from this global.
        global.activeAclRoles = ['experience_studio.viewer'];
    });

    /** @behavior */
    it('shows the preview of the link after the login @spec:ES-PREVIEW-TAB-021', async () => {
        const link =
            '/sw/experience/studio/preview/summer-sale?entityId=winter-boots&languageId=english&viewport=tablet-landscape&salesChannelId=storefront';
        const loggedOut = createRouter(false);

        await loggedOut.push(link);

        expect(loggedOut.currentRoute.value.name).toBe('sw.login.index');

        const loggedIn = createRouter(true);
        await forwardLogin.call({ $router: loggedIn });
        const route = loggedIn.currentRoute.value;

        expect(route.name).toBe('sw.experience.studio.preview');
        expect(route.fullPath).toBe(link);
        expect(route.meta).toEqual(expect.objectContaining({ noNav: true }));
        expect((route.matched[0].props as { default: (location: unknown) => unknown }).default(route)).toEqual({
            layoutId: 'summer-sale',
            selection: {
                entityId: 'winter-boots',
                languageId: 'english',
                viewport: 'tablet-landscape',
                salesChannelId: 'storefront',
            },
        });
    });
});
