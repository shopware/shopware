/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import { defineComponent, h, nextTick, reactive } from 'vue';
import { routeLocationKey, routerKey } from 'vue-router';
import type { LocationQuery } from 'vue-router';
import { getExperienceStudioShellStore } from '../store/experience-studio-shell.store';
import useLayoutOverviewRoute from './use-layout-overview-route';
import type { UseLayoutOverviewRouteReturn } from './use-layout-overview-route';

const OVERVIEW = 'sw.experience.studio.index';

type RouteLocation = { name: string; query?: LocationQuery; params?: Record<string, string> };

/**
 * The composable reads the route and registers a hook of the component, so it runs inside a component with a fake
 * route and router that the test can unmount. The router goes where it is told.
 */
function mountRoute(query: LocationQuery = {}) {
    const route = reactive<{ name: string; query: LocationQuery }>({ name: OVERVIEW, query });
    const navigate = (location: RouteLocation) => {
        route.name = location.name;
        route.query = location.query ?? {};

        return Promise.resolve();
    };
    const router = {
        push: jest.fn(navigate),
        replace: jest.fn(navigate),
        resolve: jest.fn((location: RouteLocation) => ({ href: `#/${location.name}/${location.params?.layoutId ?? ''}` })),
    };

    let overviewRoute!: UseLayoutOverviewRouteReturn;
    const wrapper = mount(
        defineComponent({
            setup() {
                overviewRoute = useLayoutOverviewRoute();

                return () => h('div');
            },
        }),
        {
            global: { provide: { [routeLocationKey]: route, [routerKey]: router } },
        },
    );

    return { route, router, overviewRoute, wrapper };
}

describe('module/sw-experience-studio/composables/use-layout-overview-route', () => {
    afterEach(() => {
        getExperienceStudioShellStore().$reset();
    });

    /** @characterization */
    it('reads the state of the Overview from the query of the route', async () => {
        const { route, overviewRoute } = mountRoute({ view: 'product', search: 'sale' });

        expect(overviewRoute.query.value).toEqual({ view: 'product', search: 'sale' });
        expect(overviewRoute.isShown()).toBe(true);

        route.query = { view: 'category' };
        await nextTick();

        expect(overviewRoute.query.value).toEqual({ view: 'category' });
    });

    /**
     * The main toolbar uses the remembered query for the way back from the editor.
     * @characterization
     */
    it('remembers the query while the route is the Overview, and keeps it when the route leaves the Overview', async () => {
        const { route } = mountRoute({ view: 'product' });
        const store = getExperienceStudioShellStore();

        expect(store.overviewQuery).toEqual({ view: 'product' });

        route.query = { view: 'product', selected: 'summer-sale' };
        await nextTick();

        expect(store.overviewQuery).toEqual({ view: 'product', selected: 'summer-sale' });

        route.name = 'sw.experience.studio.detail';
        route.query = { tab: 'layout' };
        await nextTick();

        expect(store.overviewQuery).toEqual({ view: 'product', selected: 'summer-sale' });
    });

    /** @characterization */
    it('adds a step to the history or replaces the current step for a change of the query', async () => {
        const { router, overviewRoute } = mountRoute({ view: 'product' });

        await overviewRoute.updateQuery({ sort: 'name', direction: 'asc' }, true);

        expect(router.push).toHaveBeenCalledWith({
            name: OVERVIEW,
            query: { view: 'product', sort: 'name', direction: 'asc' },
        });
        expect(router.replace).not.toHaveBeenCalled();

        await overviewRoute.updateQuery({ selected: 'summer-sale' }, false);

        expect(router.replace).toHaveBeenCalledWith({
            name: OVERVIEW,
            query: { view: 'product', sort: 'name', direction: 'asc', selected: 'summer-sale' },
        });
        expect(router.push).toHaveBeenCalledTimes(1);
    });

    /** @characterization */
    it.each([
        ['a different search', { search: 'winter' }, { view: 'product', search: 'winter', limit: '50' }],
        [
            'a different filter',
            { statuses: 'published' },
            { view: 'product', search: 'sale', statuses: 'published', limit: '50' },
        ],
        ['no search', { search: undefined }, { view: 'product', limit: '50' }],
    ])('starts at the first page for %s and drops the keys without a value', async (_case, changes, expected) => {
        const { router, overviewRoute } = mountRoute({ view: 'product', search: 'sale', page: '3', limit: '50' });

        await overviewRoute.updateQuery(changes, false);

        expect(router.replace).toHaveBeenCalledWith({ name: OVERVIEW, query: expected });
    });

    /** @characterization */
    it.each([
        ['the selected item', { selected: 'summer-sale' }],
        ['the columns', { columns: 'status,usage' }],
        ['the number of items on each page', { limit: '10' }],
    ])('keeps the page for %s', async (_case, changes) => {
        const { router, overviewRoute } = mountRoute({ view: 'product', page: '3', limit: '50' });

        await overviewRoute.updateQuery(changes, false);

        expect(router.replace).toHaveBeenCalledWith({
            name: OVERVIEW,
            query: { view: 'product', page: '3', limit: '50', ...changes },
        });
    });

    /**
     * The number of items on each page is the one of the route, also when the list names a different one.
     * @characterization
     */
    it('opens a different list at its first page and keeps the number of items on each page', async () => {
        const withLimit = mountRoute({ view: 'product', search: 'sale', page: '3', limit: '50', selected: 'summer-sale' });

        await withLimit.overviewRoute.openList({ workspace: 'spring', limit: '10' });

        expect(withLimit.router.push).toHaveBeenCalledWith({
            name: OVERVIEW,
            query: { workspace: 'spring', limit: '50' },
        });

        const withoutLimit = mountRoute({ view: 'product', page: '3' });

        await withoutLimit.overviewRoute.openList({ label: 'sale' });

        expect(withoutLimit.router.push).toHaveBeenCalledWith({ name: OVERVIEW, query: { label: 'sale' } });
    });

    /** @characterization */
    it('opens a layout in the editor and a workspace on its own page', async () => {
        const { router, overviewRoute } = mountRoute({ view: 'product' });

        await overviewRoute.openLayout('summer-sale');

        expect(router.push).toHaveBeenLastCalledWith({
            name: 'sw.experience.studio.detail',
            params: { id: 'summer-sale' },
        });

        await overviewRoute.openWorkspace('spring');

        expect(router.push).toHaveBeenLastCalledWith({
            name: 'sw.experience.studio.workspace',
            params: { workspaceId: 'spring' },
        });
    });

    /**
     * The behaviour is agreed in specs/content/experience-studio/preview-tab.md.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
     */
    it('opens the preview of a layout in a new browser tab and stays on the Overview @spec:ES-PREVIEW-TAB-027', () => {
        const open = jest.spyOn(window, 'open').mockImplementation(() => null);
        const { route, router, overviewRoute } = mountRoute({ view: 'product', selected: 'summer-sale' });

        overviewRoute.openPreview('summer-sale');

        expect(router.resolve).toHaveBeenCalledWith({
            name: 'sw.experience.studio.preview',
            params: { layoutId: 'summer-sale' },
        });
        expect(open).toHaveBeenCalledWith('#/sw.experience.studio.preview/summer-sale', '_blank', 'noopener');
        expect(router.push).not.toHaveBeenCalled();
        expect(route).toEqual(
            expect.objectContaining({ name: OVERVIEW, query: { view: 'product', selected: 'summer-sale' } }),
        );
        open.mockRestore();
    });

    /**
     * A request that ends after the merchant left the Overview must not take the merchant back to it.
     * @characterization
     */
    it.each([
        [
            'the route left the Overview',
            ({ route }: ReturnType<typeof mountRoute>) => {
                route.name = 'sw.experience.studio.detail';
            },
        ],
        [
            'the Overview is gone',
            ({ wrapper }: ReturnType<typeof mountRoute>) => {
                wrapper.unmount();
            },
        ],
    ])('changes the route no more once %s', async (_case, leave) => {
        const mounted = mountRoute({ view: 'product' });
        const { router, overviewRoute } = mounted;

        leave(mounted);

        expect(overviewRoute.isShown()).toBe(false);

        await overviewRoute.updateQuery({ search: 'sale' }, true);
        await overviewRoute.updateQuery({ selected: 'summer-sale' }, false);
        await overviewRoute.openList({ workspace: 'spring' });

        expect(router.push).not.toHaveBeenCalled();
        expect(router.replace).not.toHaveBeenCalled();
    });
});
