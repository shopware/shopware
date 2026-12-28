/**
 * @sw-package after-sales
 */
import type { AppModuleDefinition } from 'src/core/service/api/app-modules.service';
import { appRow, createWrapper, exampleApp, resetAppsStore, row, rowIds } from './sw-dashboard-news.fixtures';

describe('src/module/sw-dashboard/component/sw-dashboard-news - apps', () => {
    beforeEach(resetAppsStore);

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
    it.activeFeatureFlags(['DASHBOARD_NEWS'])(
        'uses the apps the admin menu loads while its own request for them fails',
        async () => {
            let rejectApps: (error: Error) => void = () => {};
            const fetchAppModules = jest.fn().mockReturnValue(
                new Promise<AppModuleDefinition[]>((_resolve, reject) => {
                    rejectApps = reject;
                }),
            );
            const { wrapper } = await createWrapper({ items: [appRow, row('r1')], fetchAppModules });
            await flushPromises();

            const appsStore = Shopware.Store.get('shopwareApps');
            appsStore.apps = [exampleApp];
            appsStore.appsLoaded = true;
            rejectApps(new Error('fail'));
            await flushPromises();

            expect(rowIds(wrapper)).toEqual(['app', 'r1']);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])(
        'keeps the apps the admin menu loads while its own request for them runs',
        async () => {
            let resolveApps: (apps: AppModuleDefinition[]) => void = () => {};
            const fetchAppModules = jest.fn().mockReturnValue(
                new Promise<AppModuleDefinition[]>((resolve) => {
                    resolveApps = resolve;
                }),
            );
            const { wrapper } = await createWrapper({ items: [appRow, row('r1')], fetchAppModules });
            await flushPromises();

            const appsStore = Shopware.Store.get('shopwareApps');
            appsStore.apps = [exampleApp];
            appsStore.appsLoaded = true;
            resolveApps([]);
            await flushPromises();

            expect(appsStore.apps).toEqual([exampleApp]);
            expect(rowIds(wrapper)).toEqual(['app', 'r1']);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['DASHBOARD_NEWS'])('requests no apps when no item opens the page of an app', async () => {
        const { fetchAppModules } = await createWrapper();
        await flushPromises();

        expect(fetchAppModules).not.toHaveBeenCalled();
    });
});
