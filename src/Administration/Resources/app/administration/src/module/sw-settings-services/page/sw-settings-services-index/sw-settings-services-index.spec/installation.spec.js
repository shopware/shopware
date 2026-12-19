import { MtButton } from '@shopware-ag/meteor-component-library';
import SwSettingsServicesSyncModal from '../../../component/sw-settings-services-sync-modal';
import { mountPage, registerServiceMocks, resetServicesConfig } from './create-wrapper';

describe('/src/module/sw-setting-services/page/sw-settings-services-index installation', () => {
    beforeAll(registerServiceMocks);

    const firstService = {
        id: 'service-id',
        active: true,
        name: 'first-service-name',
        label: 'First Service',
        requirements: ['service_consent'],
    };

    const secondService = {
        id: 'service-id-2',
        active: true,
        name: 'second-service-name',
        label: 'Second Service',
        requirements: ['service_consent'],
    };

    let defaultInstalledServices;
    let defaultAvailableServices;

    beforeEach(() => {
        resetServicesConfig();
        jest.useFakeTimers();

        const shopwareServicesService = Shopware.Service('shopwareServicesService');
        defaultInstalledServices = shopwareServicesService.getInstalledServices.getMockImplementation();
        defaultAvailableServices = shopwareServicesService.getAvailableServices.getMockImplementation();
    });

    afterEach(() => {
        jest.useRealTimers();

        const shopwareServicesService = Shopware.Service('shopwareServicesService');
        shopwareServicesService.getInstalledServices.mockImplementation(defaultInstalledServices);
        shopwareServicesService.getAvailableServices.mockImplementation(defaultAvailableServices);
    });

    const progressMocks = {
        $t(key, named = {}, count = 0) {
            if (key === 'sw-settings-services.index.installing-services-progress') {
                return `${named.installed} of ${named.total} services installed`;
            }

            if (key === 'sw-settings-services.index.installation-stalled') {
                return `${count} not installed yet: ${named.services}`;
            }

            return key;
        },
    };

    async function mountDeactivatedPage() {
        Shopware.Service('shopwareServicesService').getServicesContext.mockImplementationOnce(async () => ({
            disabled: true,
            permissionsConsent: null,
        }));

        const page = await mountPage(progressMocks);
        await flushPromises();

        return page;
    }

    async function activateServices(page) {
        await page.get('.sw-settings-services-index__services-deactivated-banner').getComponent(MtButton).trigger('click');
        await flushPromises();
    }

    it('shows the progress after activating and refreshes the list until all services are installed', async () => {
        const shopwareServicesService = Shopware.Service('shopwareServicesService');
        shopwareServicesService.getInstalledServices
            .mockImplementationOnce(async () => [])
            .mockImplementationOnce(async () => [firstService])
            .mockImplementationOnce(async () => [
                firstService,
                secondService,
            ]);
        shopwareServicesService.getAvailableServices.mockImplementation(async () => [
            { name: 'first-service-name' },
            { name: 'second-service-name' },
        ]);
        const availableServicesCalls = shopwareServicesService.getAvailableServices.mock.calls.length;

        const page = await mountDeactivatedPage();

        expect(shopwareServicesService.getAvailableServices).toHaveBeenCalledTimes(availableServicesCalls);

        await activateServices(page);

        expect(page.findAll('sw-settings-services-service-card-stub')).toHaveLength(1);
        expect(page.get('.sw-settings-services-index__installing-card-progress').text()).toBe('1 of 2 services installed');

        jest.advanceTimersByTime(10_000);
        await flushPromises();

        expect(page.findAll('sw-settings-services-service-card-stub')).toHaveLength(2);
        expect(page.find('.sw-settings-services-index__installing-card').exists()).toBe(false);

        const callsAfterInstallation = shopwareServicesService.getInstalledServices.mock.calls.length;
        jest.advanceTimersByTime(60_000);
        await flushPromises();

        expect(shopwareServicesService.getInstalledServices).toHaveBeenCalledTimes(callsAfterInstallation);
        expect(shopwareServicesService.getAvailableServices).toHaveBeenCalledTimes(availableServicesCalls + 1);
    });

    it('stops the spinner and names the missing services when activated services take long', async () => {
        const shopwareServicesService = Shopware.Service('shopwareServicesService');
        shopwareServicesService.getInstalledServices
            .mockImplementationOnce(async () => [])
            .mockImplementation(async () => [firstService]);
        shopwareServicesService.getAvailableServices.mockImplementation(async () => [
            { name: 'first-service-name' },
            { name: 'second-service-name' },
        ]);

        const page = await mountDeactivatedPage();
        await activateServices(page);

        expect(page.find('.sw-settings-services-index__installing-card').exists()).toBe(true);

        for (let elapsed = 0; elapsed < 120_000; elapsed += 10_000) {
            jest.advanceTimersByTime(10_000);
            await flushPromises();
        }

        expect(page.find('.sw-settings-services-index__installing-card').exists()).toBe(false);
        expect(page.get('.sw-settings-services-index__installation-stalled-banner').text()).toBe(
            '1 not installed yet: second-service-name',
        );
        expect(page.findAll('sw-settings-services-service-card-stub')).toHaveLength(1);
    });

    it('shows the progress on load while installable services are missing', async () => {
        const shopwareServicesService = Shopware.Service('shopwareServicesService');
        shopwareServicesService.getInstalledServices.mockImplementation(async () => [firstService]);
        shopwareServicesService.getAvailableServices.mockImplementation(async () => [
            { name: 'first-service-name' },
            { name: 'second-service-name' },
        ]);

        const page = await mountPage(progressMocks);
        await flushPromises();

        expect(page.findAll('sw-settings-services-service-card-stub')).toHaveLength(1);
        expect(page.get('.sw-settings-services-index__installing-card-progress').text()).toBe('1 of 2 services installed');

        for (let elapsed = 0; elapsed < 120_000; elapsed += 10_000) {
            jest.advanceTimersByTime(10_000);
            await flushPromises();
        }

        expect(page.find('.sw-settings-services-index__installation-stalled-banner').exists()).toBe(true);

        const callsWhenStalled = shopwareServicesService.getInstalledServices.mock.calls.length;
        jest.advanceTimersByTime(60_000);
        await flushPromises();

        expect(shopwareServicesService.getInstalledServices).toHaveBeenCalledTimes(callsWhenStalled);
    });

    it('keeps showing the progress when the first service arrives while the page is open', async () => {
        const shopwareServicesService = Shopware.Service('shopwareServicesService');
        shopwareServicesService.getInstalledServices
            .mockImplementationOnce(async () => [])
            .mockImplementationOnce(async () => [firstService])
            .mockImplementation(async () => [
                firstService,
                secondService,
            ]);
        shopwareServicesService.getAvailableServices.mockImplementation(async () => [
            { name: 'first-service-name' },
            { name: 'second-service-name' },
        ]);

        const page = await mountPage(progressMocks);
        await flushPromises();

        expect(page.get('.sw-settings-services-index__installing-card-progress').text()).toBe('0 of 2 services installed');

        jest.advanceTimersByTime(10_000);
        await flushPromises();

        expect(page.findAll('sw-settings-services-service-card-stub')).toHaveLength(1);
        expect(page.get('.sw-settings-services-index__installing-card-progress').text()).toBe('1 of 2 services installed');

        jest.advanceTimersByTime(10_000);
        await flushPromises();

        expect(page.findAll('sw-settings-services-service-card-stub')).toHaveLength(2);
        expect(page.find('.sw-settings-services-index__installing-card').exists()).toBe(false);
    });

    it('counts the waiting time from the last service that arrived', async () => {
        const shopwareServicesService = Shopware.Service('shopwareServicesService');
        let installedCalls = 0;
        shopwareServicesService.getInstalledServices.mockImplementation(async () => {
            installedCalls += 1;

            return installedCalls > 10 ? [firstService] : [];
        });
        shopwareServicesService.getAvailableServices.mockImplementation(async () => [
            { name: 'first-service-name' },
            { name: 'second-service-name' },
        ]);

        const page = await mountPage(progressMocks);
        await flushPromises();

        for (let elapsed = 0; elapsed < 200_000; elapsed += 10_000) {
            jest.advanceTimersByTime(10_000);
            await flushPromises();
        }

        expect(page.get('.sw-settings-services-index__installing-card-progress').text()).toBe('1 of 2 services installed');
        expect(page.find('.sw-settings-services-index__installation-stalled-banner').exists()).toBe(false);

        jest.advanceTimersByTime(20_000);
        await flushPromises();

        expect(page.find('.sw-settings-services-index__installation-stalled-banner').exists()).toBe(true);
    });

    it('renders the page while the available services are still loading', async () => {
        const shopwareServicesService = Shopware.Service('shopwareServicesService');
        shopwareServicesService.getInstalledServices.mockImplementation(async () => []);
        shopwareServicesService.getAvailableServices.mockImplementation(() => new Promise(() => {}));

        const page = await mountPage();
        await flushPromises();

        expect(page.find('.sw-settings-services-index__installing-card').exists()).toBe(true);
        expect(page.find('.sw-settings-services-index__installing-card-progress').exists()).toBe(false);
    });

    it('offers a retry instead of the spinner when the available services cannot be loaded', async () => {
        const shopwareServicesService = Shopware.Service('shopwareServicesService');
        shopwareServicesService.getInstalledServices.mockImplementation(async () => []);
        shopwareServicesService.getAvailableServices.mockImplementation(async () => {
            throw new Error('registry unavailable');
        });

        const page = await mountPage(progressMocks);
        await flushPromises();

        expect(page.find('.sw-settings-services-index__installing-card').exists()).toBe(false);
        const registryBanner = page.get('.sw-settings-services-index__registry-error-banner');

        let finishLoading;
        shopwareServicesService.getAvailableServices.mockImplementation(
            () =>
                new Promise((resolve) => {
                    finishLoading = resolve;
                }),
        );

        const retryButton = registryBanner.getComponent(MtButton);
        await retryButton.trigger('click');

        expect(retryButton.props('isLoading')).toBe(true);
        expect(page.find('.sw-settings-services-index__registry-error-banner').exists()).toBe(true);

        finishLoading([{ name: 'first-service-name' }]);
        await flushPromises();

        expect(page.find('.sw-settings-services-index__registry-error-banner').exists()).toBe(false);
        expect(page.get('.sw-settings-services-index__installing-card-progress').text()).toBe('0 of 1 services installed');
    });

    it('stops polling for good when the page is left while the available services are loading', async () => {
        const shopwareServicesService = Shopware.Service('shopwareServicesService');
        let finishLoading;
        shopwareServicesService.getInstalledServices.mockImplementation(async () => []);
        shopwareServicesService.getAvailableServices.mockImplementation(
            () =>
                new Promise((resolve) => {
                    finishLoading = resolve;
                }),
        );

        const page = await mountPage();
        await flushPromises();

        page.unmount();
        finishLoading([{ name: 'first-service-name' }]);
        await flushPromises();

        const callsAfterLeaving = shopwareServicesService.getInstalledServices.mock.calls.length;
        jest.advanceTimersByTime(60_000);
        await flushPromises();

        expect(shopwareServicesService.getInstalledServices).toHaveBeenCalledTimes(callsAfterLeaving);
    });

    it('stops refreshing when the installation takes long and refreshes again after a sync', async () => {
        const shopwareServicesService = Shopware.Service('shopwareServicesService');
        shopwareServicesService.getInstalledServices.mockImplementation(async () => []);
        shopwareServicesService.getAvailableServices.mockImplementation(async () => [
            { name: 'first-service-name' },
            { name: 'second-service-name' },
        ]);

        const page = await mountPage(progressMocks);
        await flushPromises();

        expect(page.find('.sw-settings-services-index__installation-stalled-banner').exists()).toBe(false);

        for (let elapsed = 0; elapsed < 120_000; elapsed += 10_000) {
            jest.advanceTimersByTime(10_000);
            await flushPromises();
        }

        expect(page.get('.sw-settings-services-index__installation-stalled-banner').text()).toBe(
            '2 not installed yet: first-service-name, second-service-name',
        );
        expect(page.find('.sw-settings-services-index__installing-card').exists()).toBe(false);

        const callsWhenStalled = shopwareServicesService.getInstalledServices.mock.calls.length;
        jest.advanceTimersByTime(60_000);
        await flushPromises();

        expect(shopwareServicesService.getInstalledServices).toHaveBeenCalledTimes(callsWhenStalled);

        shopwareServicesService.getInstalledServices.mockImplementation(async () => [
            firstService,
            secondService,
        ]);
        page.getComponent(SwSettingsServicesSyncModal).vm.$emit('sync-started');
        await flushPromises();

        expect(page.find('.sw-settings-services-index__installation-stalled-banner').exists()).toBe(false);
        expect(page.find('.sw-settings-services-index__installing-card-loader').exists()).toBe(true);

        jest.advanceTimersByTime(10_000);
        await flushPromises();

        expect(page.find('.sw-settings-services-index__installing-card').exists()).toBe(false);
        expect(page.findAll('sw-settings-services-service-card-stub')).toHaveLength(2);
    });

    it('says that no services are available when the registry offers none for this shop', async () => {
        const shopwareServicesService = Shopware.Service('shopwareServicesService');
        shopwareServicesService.getInstalledServices.mockImplementation(async () => []);
        shopwareServicesService.getAvailableServices.mockImplementation(async () => []);

        const page = await mountPage();
        await flushPromises();

        expect(page.find('.sw-settings-services-index__installing-card').exists()).toBe(false);
        expect(page.find('.sw-settings-services-index__no-services-available-banner').exists()).toBe(true);

        const callsAfterLoading = shopwareServicesService.getInstalledServices.mock.calls.length;
        jest.advanceTimersByTime(30_000);
        await flushPromises();

        expect(shopwareServicesService.getInstalledServices).toHaveBeenCalledTimes(callsAfterLoading);
    });
});
