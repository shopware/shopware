import { mapState } from 'pinia';
import useSession from 'src/app/composables/use-session';
import { useShopwareServicesStore } from '../../store/shopware-services.store';
import template from './sw-settings-services-index.html.twig';
import './sw-settings-services-index.scss';
import type { AvailableService, ServiceDescription } from '../../service/shopware-services.service';
import extractError from '../../composables/extract-error';
import {
    getServicesWithShopwareAccountRequirement,
    type ServiceWithShopwareAccountRequirement,
} from '../../requirements/index';

import SwSettingsServicesHero from '../../component/sw-settings-services-hero';
import SwSettingsServicesGrantPermissionsCard from '../../component/sw-settings-services-grant-permissions-card';
import SwSettingsServicesRevokePermissionsModal from '../../component/sw-settings-services-revoke-permissions-modal';
import SwSettingsServicesDeactivateModal from '../../component/sw-settings-services-deactivate-modal';
import SwSettingsServicesSyncModal from '../../component/sw-settings-services-sync-modal';
import SwSettingsServicesServiceCard from '../../component/sw-settings-services-service-card';

type SwSettingsPageData = {
    grantPermissionsCardBackground: string;
    services: ServiceDescription[];
    availableServices: AvailableService[] | null;
    suspended: boolean;
    loadingError: string;
    installationPollingSince: number | null;
    installationPollTimeout: number | undefined;
    installationStalled: boolean;
    isActivatingServices: boolean;
    registryError: boolean;
    isRetryingRegistry: boolean;
    isUnmounted: boolean;
};

const INSTALLATION_POLL_INTERVAL = 10_000;

const INSTALLATION_POLL_DURATION = 120_000;

/**
 * @sw-package framework
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    name: 'sw-settings-services-index',

    template,

    inject: ['acl'],

    components: {
        SwSettingsServicesHero,
        SwSettingsServicesGrantPermissionsCard,
        SwSettingsServicesRevokePermissionsModal,
        SwSettingsServicesDeactivateModal,
        SwSettingsServicesSyncModal,
        SwSettingsServicesServiceCard,
    },

    data(): SwSettingsPageData {
        const assetFilter = Shopware.Filter.getByName('asset');

        return {
            grantPermissionsCardBackground: assetFilter(
                '/administration/administration/static/img/services/grant-permissions-background.svg',
            ),
            services: [],
            availableServices: null,
            suspended: true,
            loadingError: '',
            installationPollingSince: null,
            installationPollTimeout: undefined,
            installationStalled: false,
            isActivatingServices: false,
            registryError: false,
            isRetryingRegistry: false,
            isUnmounted: false,
        };
    },

    computed: {
        ...mapState(useShopwareServicesStore, ['config', 'currentRevision', 'consentGiven']),
        servicesWithAccountRequirement(): ServiceWithShopwareAccountRequirement[] {
            return getServicesWithShopwareAccountRequirement(this.services);
        },

        servicesEnabled(): boolean {
            return Shopware.Context.app.config.services?.enabled ?? true;
        },

        servicesSetting(): string {
            return Shopware.Context.app.config.services?.setting ?? '';
        },

        servicesAutoEnabled(): boolean {
            return this.servicesSetting === 'auto';
        },

        appEnv(): string {
            return Shopware.Context.app.config.settings?.appEnv ?? '';
        },

        pendingServices(): AvailableService[] {
            const installedNames = new Set(this.services.map((service) => service.name));

            return (this.availableServices ?? []).filter((service) => !installedNames.has(service.name));
        },

        installedServicesCount(): number {
            return (this.availableServices?.length ?? 0) - this.pendingServices.length;
        },

        installing(): boolean {
            if (!this.servicesEnabled || this.config?.disabled || this.loadingError !== '') {
                return false;
            }

            if (this.availableServices === null) {
                return this.services.length === 0 && !this.registryError;
            }

            return this.pendingServices.length > 0;
        },

        stalledServiceNames(): string[] {
            if (!this.installing || !this.installationStalled) {
                return [];
            }

            return this.pendingServices.map((service) => service.name);
        },

        noServicesAvailable(): boolean {
            if (this.config?.disabled || this.loadingError !== '') {
                return false;
            }

            return this.services.length === 0 && this.availableServices?.length === 0;
        },
    },

    created() {
        const shopwareServicesService = Shopware.Service('shopwareServicesService');
        const shopwareServicesStore = useShopwareServicesStore();

        void this.loadRevisions();

        Promise.all([
            this.reloadServices(),
            shopwareServicesService.getServicesContext().then((servicesConsent) => {
                shopwareServicesStore.config = servicesConsent;
            }),
        ])
            .then(() => {
                this.suspended = false;
                this.startInstallationPolling();
                void this.loadAvailableServices();
            })
            .catch((exception) => {
                const errorMessage = extractError(exception);

                Shopware.Store.get('notification').createNotification({
                    variant: 'critical',
                    title: this.$t('global.default.error'),
                    message: errorMessage,
                });
            });
    },

    beforeUnmount() {
        this.isUnmounted = true;
        this.stopInstallationPolling();
    },

    methods: {
        async activateServices() {
            this.isActivatingServices = true;

            try {
                const shopwareServicesService = Shopware.Service('shopwareServicesService');
                const shopwareServicesStore = useShopwareServicesStore();

                shopwareServicesStore.config = await shopwareServicesService.enableAllServices();

                Shopware.Store.get('notification').createNotification({
                    title: this.$t('sw-settings-services.index.services-enabled'),
                    variant: 'positive',
                    message: this.$t('sw-settings-services.index.services-scheduled'),
                });

                void this.loadAvailableServices();
                await this.checkInstallationProgress();
            } catch (exceptionResponse) {
                Shopware.Store.get('notification').createNotification({
                    title: this.$t('global.default.error'),
                    variant: 'critical',
                    message: extractError(exceptionResponse),
                    autoClose: false,
                });
            } finally {
                this.isActivatingServices = false;
            }
        },

        async reloadServices() {
            try {
                const shopwareServicesService = Shopware.Service('shopwareServicesService');

                this.services = await shopwareServicesService.getInstalledServices();
            } catch (exception) {
                this.loadingError = extractError(exception);
                this.services = [];
            }
        },

        async checkInstallationProgress() {
            await this.refreshInstallationProgress();
            this.startInstallationPolling();
        },

        startInstallationPolling() {
            this.installationStalled = false;
            this.installationPollingSince = Date.now();
            this.scheduleInstallationPoll();
        },

        stopInstallationPolling() {
            window.clearTimeout(this.installationPollTimeout);
            this.installationPollingSince = null;
        },

        scheduleInstallationPoll() {
            window.clearTimeout(this.installationPollTimeout);

            if (this.isUnmounted || this.installationPollingSince === null) {
                return;
            }

            if (!this.installing) {
                this.stopInstallationPolling();

                return;
            }

            if (Date.now() - this.installationPollingSince >= INSTALLATION_POLL_DURATION) {
                this.stopInstallationPolling();
                this.installationStalled = true;

                return;
            }

            this.installationPollTimeout = window.setTimeout(() => {
                void this.refreshInstallationProgress().then(() => this.scheduleInstallationPoll());
            }, INSTALLATION_POLL_INTERVAL);
        },

        async loadRevisions(): Promise<boolean> {
            try {
                useShopwareServicesStore().revisions = await Shopware.Service('serviceRegistryClient').getCurrentRevision(
                    useSession().currentLocale.value ?? 'en-GB',
                );

                return true;
            } catch {
                this.registryError = true;

                return false;
            }
        },

        async loadAvailableServices(): Promise<boolean> {
            if (!this.servicesEnabled || this.config?.disabled) {
                return true;
            }

            let loaded = true;

            try {
                this.availableServices = await Shopware.Service('shopwareServicesService').getAvailableServices();
            } catch {
                this.availableServices = null;
                this.registryError = true;
                loaded = false;
            }

            this.startInstallationPolling();

            return loaded;
        },

        async retryRegistry() {
            this.isRetryingRegistry = true;

            const loaded = await Promise.all([
                this.loadRevisions(),
                this.loadAvailableServices(),
            ]);

            this.registryError = loaded.includes(false);
            this.isRetryingRegistry = false;
        },

        async refreshInstallationProgress() {
            const installedBefore = this.services.length;

            try {
                this.services = await Shopware.Service('shopwareServicesService').getInstalledServices();
                this.loadingError = '';
            } catch (exception) {
                this.loadingError = extractError(exception);

                return;
            }

            if (this.services.length > installedBefore) {
                this.installationPollingSince = Date.now();
            }
        },
    },
});
