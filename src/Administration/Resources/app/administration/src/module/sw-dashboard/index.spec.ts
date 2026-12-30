/**
 * @sw-package after-sales
 */
import { createMemoryHistory, createRouter } from 'vue-router';
import type { RouteRecordRaw } from 'vue-router';
import './index';

function openNews() {
    const { routes } = Shopware.Module.getModuleRegistry().get('sw-dashboard')!;
    const router = createRouter({
        history: createMemoryHistory(),
        routes: [...routes.values()].map((route) => ({ ...route, components: { default: {} } }) as RouteRecordRaw),
    });

    return router.push({ name: 'sw.dashboard.news' }).then(() => router.currentRoute.value);
}

describe('src/module/sw-dashboard', () => {
    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('opens the news page below the dashboard', async () => {
        const { name, path, meta } = await openNews();

        expect(name).toBe('sw.dashboard.news');
        expect(path).toBe('/sw/dashboard/news');
        expect(meta.parentPath).toBe('sw.dashboard.index');
    });

    /** @characterization */
    it.deprecated('DASHBOARD_NEWS')('redirects from the news page to the dashboard when the flag is off', async () => {
        const { name } = await openNews();

        expect(name).toBe('sw.dashboard.index');
    });
});
