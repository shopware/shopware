/**
 * @sw-package discovery
 */

import EntityValidationService from 'src/app/service/entity-validation.service';
import template from './sw-sales-channel-detail.html.twig';
import readDeprecatedComputed from 'src/core/helper/read-deprecated-computed.helper';
import './sw-sales-channel-detail.scss';

const { Mixin, Context, Defaults } = Shopware;
const { Criteria } = Shopware.Data;
const objectHelper = Shopware.Utils.object;
const ShopwareError = Shopware.Classes.ShopwareError;

const REQUIRED_BASE_FIELDS = [
    'name',
    'customerGroupId',
    'currencyId',
    'languageId',
    'paymentMethodId',
    'shippingMethodId',
    'countryId',
    'navigationCategoryId',
];

const REQUIRED_PRODUCT_EXPORT_FIELDS = ['name'];

const MIN_MAINTENANCE_PASSWORD_LENGTH = 12;
const MAX_MAINTENANCE_PASSWORD_BYTES = 72;

const MAINTENANCE_PASSWORD_SAVE_ERROR_SNIPPETS = new Map([
    ['SYSTEM__MAINTENANCE_PASSWORD_INVALID_LENGTH', 'sw-sales-channel.detail.maintenancePasswordInvalidLength'],
    ['FRAMEWORK__MISSING_PRIVILEGE_ERROR', 'sw-sales-channel.detail.maintenancePasswordSaveErrorMissingPrivilege'],
]);

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'repositoryFactory',
        'exportTemplateService',
        'systemConfigApiService',
        'acl',
        'feature',
        'customFieldDataProviderService',
        'salesChannelService',
    ],

    provide() {
        return {
            /** @deprecated tag:v6.8.0 - Will be removed */
            swSalesChannelDetailGetAgenticCommerceExportConfig: () => this.agenticCommerceExportConfig,
        };
    },

    mixins: [Mixin.getByName('notification'), Mixin.getByName('placeholder')],

    shortcuts: {
        'SYSTEMKEY+S': 'onSave',
    },

    data() {
        return {
            salesChannel: null,
            isLoading: false,
            customFieldSets: [],
            isSaveSuccessful: false,
            productComparison: {
                newProductExport: null,
                productComparisonAccessUrl: null,
                invalidFileName: false,
                templateOptions: [],
                templates: null,
                templateName: null,
                previousTemplateName: null,
                showTemplateModal: false,
                selectedTemplate: null,
            },
            /** @deprecated tag:v6.8.0 - Will be removed */
            agenticCommerceExportConfig: [],
            maintenancePassword: this.getDefaultMaintenancePassword(),
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(this.identifier),
        };
    },

    computed: {
        identifier() {
            return this.placeholder(this.salesChannel, 'name');
        },

        productExport() {
            if (this.salesChannel && this.salesChannel.productExports.first()) {
                return this.salesChannel.productExports.first();
            }

            if (this.productComparison.newProductExport) {
                return this.productComparison.newProductExport;
            }

            this.productComparison.newProductExport = this.productExportRepository.create();
            this.productComparison.newProductExport.interval = 0;
            this.productComparison.newProductExport.generateByCronjob = false;

            return this.productComparison.newProductExport;
        },

        isStorefront() {
            if (!this.salesChannel) {
                return this.$route.params.typeId === Defaults.storefrontSalesChannelTypeId;
            }

            return this.salesChannel.typeId === Defaults.storefrontSalesChannelTypeId;
        },

        isProductComparison() {
            if (!this.salesChannel) {
                return this.$route.params.typeId === Defaults.productComparisonTypeId;
            }

            return this.salesChannel.typeId === Defaults.productComparisonTypeId;
        },

        isHeadless() {
            if (!this.salesChannel) {
                return this.$route.params.typeId === Defaults.apiSalesChannelTypeId;
            }

            return this.salesChannel.typeId === Defaults.apiSalesChannelTypeId;
        },

        /** @deprecated tag:v6.8.0 - Will be removed */
        isAgenticCommerce() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail.isAgenticCommerce is deprecated. Will be removed.',
            );

            if (!this.salesChannel) {
                return this.$route.params.typeId === Defaults.agenticCommerceTypeId;
            }

            return this.salesChannel.typeId === Defaults.agenticCommerceTypeId;
        },

        /** @deprecated tag:v6.8.0 - Will be removed */
        hasSwagAgenticCommercePlugin() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail.hasSwagAgenticCommercePlugin is deprecated. Will be removed.',
            );

            return !!Shopware.Context.app.config.bundles?.SwagAgenticCommerce;
        },

        /** @deprecated tag:v6.8.0 - Will be removed */
        showAgenticCommerceDeprecationBanner() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail.showAgenticCommerceDeprecationBanner is deprecated. Will be removed.',
            );

            return this.deprecatedIsAgenticCommerce && !this.deprecatedHasSwagAgenticCommercePlugin;
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `isAgenticCommerce`
         *
         * Reads `isAgenticCommerce` for core with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedIsAgenticCommerce() {
            return readDeprecatedComputed('V6_8_0_0', this, 'isAgenticCommerce');
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `hasSwagAgenticCommercePlugin`
         *
         * Reads `hasSwagAgenticCommercePlugin` for core with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedHasSwagAgenticCommercePlugin() {
            return readDeprecatedComputed('V6_8_0_0', this, 'hasSwagAgenticCommercePlugin');
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `showAgenticCommerceDeprecationBanner`
         *
         * Reads `showAgenticCommerceDeprecationBanner` for core with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedShowAgenticCommerceDeprecationBanner() {
            return readDeprecatedComputed('V6_8_0_0', this, 'showAgenticCommerceDeprecationBanner');
        },

        isProductExportChannel() {
            // @deprecated tag:v6.8.0 - Agentic Commerce moves to the SwagAgenticCommerce extension, only the body of this `if` stays
            if (Shopware.Feature.isActive('V6_8_0_0')) {
                return this.isProductComparison;
            }

            return this.isProductComparison || this.deprecatedIsAgenticCommerce;
        },

        salesChannelDetailTabs() {
            const createRouteTab = (label, routeName, additionalProperties = {}) => {
                const route = {
                    name: routeName,
                    params: { id: this.$route.params.id },
                };

                return {
                    label: this.$t(label),
                    name: route.name,
                    ...additionalProperties,
                    onClick: () => {
                        void this.$router.push(route);
                    },
                };
            };

            const tabs = [createRouteTab('sw-sales-channel.detail.tabBase', 'sw.sales.channel.detail.base')];

            // @deprecated tag:v6.8.0 - Will be removed, Agentic Commerce moves to the SwagAgenticCommerce extension
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                if (this.deprecatedIsAgenticCommerce && !this.isLoading) {
                    tabs.push(
                        createRouteTab(
                            'sw-sales-channel.detail.productExport.tabInsights',
                            'sw.sales.channel.detail.productExportInsights',
                        ),
                    );
                }
            }

            if (this.isHeadless || this.isStorefront) {
                tabs.push(createRouteTab('sw-sales-channel.detail.tabProducts', 'sw.sales.channel.detail.products'));
            }

            if (!this.isProductExportChannel) {
                tabs.push(
                    createRouteTab('sw-sales-channel.detail.tabTheme', 'sw.sales.channel.detail.theme', {
                        disabled: this.isLoading,
                    }),
                );
            }

            // @deprecated tag:v6.8.0 - Will be removed, Agentic Commerce moves to the SwagAgenticCommerce extension
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                if (this.deprecatedIsAgenticCommerce && !this.isLoading) {
                    tabs.push(
                        createRouteTab(
                            'sw-sales-channel.detail.agenticCommerce.tabIntegration',
                            'sw.sales.channel.detail.agenticCommerceIntegration',
                        ),
                    );
                }
            }

            if (this.isProductExportChannel && !this.isLoading) {
                tabs.push(
                    createRouteTab(
                        'sw-sales-channel.detail.tabProductComparison',
                        'sw.sales.channel.detail.productComparison',
                    ),
                );
            }

            if (this.isStorefront) {
                tabs.push(createRouteTab('sw-sales-channel.detail.tabAnalytics', 'sw.sales.channel.detail.analytics'));
            }

            if (this.isHeadless || this.isStorefront) {
                tabs.push(createRouteTab('sw-sales-channel.detail.tabAgenticFiles', 'sw.sales.channel.detail.agenticFiles'));
            }

            return tabs;
        },

        salesChannelRepository() {
            // Sync keeps removed language mappings and the new languageId in one write, so the
            // default language validation sees the post-write state instead of rejecting the
            // removal of the previous default.
            return this.repositoryFactory.create('sales_channel', null, { useSync: true });
        },

        salesChannelAnalyticsRepository() {
            return this.repositoryFactory.create('sales_channel_analytics');
        },

        // @deprecated tag:v6.8.0 - Use customFieldDataProviderService instead.
        customFieldRepository() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail.customFieldRepository is deprecated. Use customFieldDataProviderService instead.',
            );

            return this.repositoryFactory.create('custom_field_set');
        },

        productExportRepository() {
            return this.repositoryFactory.create('product_export');
        },

        storefrontSalesChannelCriteria() {
            const criteria = new Criteria(1, 25);

            return criteria.addFilter(
                Criteria.equalsAny('typeId', [Defaults.storefrontSalesChannelTypeId, Defaults.apiSalesChannelTypeId]),
            );
        },

        tooltipSave() {
            if (!this.allowSaving) {
                return {
                    message: this.$t('sw-privileges.tooltip.warning'),
                    disabled: this.allowSaving,
                    showOnDisabledElements: true,
                };
            }

            const systemKey = this.$device.getSystemKey();

            return {
                message: `${systemKey} + S`,
                appearance: 'light',
            };
        },

        allowSaving() {
            return this.acl.can('sales_channel.editor');
        },

        /** @deprecated tag:v6.8.0 - Will be removed */
        defaultAgenticCommerceExportConfig() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail.defaultAgenticCommerceExportConfig is deprecated. Will be removed.',
            );

            return [
                {
                    provider: 'open-ai',
                    systemConfigDomain: 'core.openAiProductExport',
                    titleSnippet: 'sw-sales-channel.detail.agenticCommerce.openAiSettingsTitle',
                    positionIdentifier: 'sw-sales-channel-detail-base-agentic-commerce-export-config-provider',
                },
                {
                    provider: 'google',
                    systemConfigDomain: 'core.googleProductExport',
                    titleSnippet: 'sw-sales-channel.detail.agenticCommerce.googleSettingsTitle',
                    positionIdentifier: 'sw-sales-channel-detail-base-agentic-commerce-export-config-provider',
                },
            ];
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `defaultAgenticCommerceExportConfig`
         *
         * Reads `defaultAgenticCommerceExportConfig` for core with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedDefaultAgenticCommerceExportConfig() {
            return readDeprecatedComputed('V6_8_0_0', this, 'defaultAgenticCommerceExportConfig');
        },
    },

    watch: {
        '$route.params.id'() {
            this.createdComponent();
        },

        salesChannel: {
            deep: true,
            handler() {
                this.clearResolvedRequiredSalesChannelFieldErrors();
            },
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        /** @deprecated tag:v6.8.0 - Will be removed */
        onClickInstallAgenticCommercePlugin() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail.onClickInstallAgenticCommercePlugin() is deprecated. Will be removed.',
            );

            if (this.$router.hasRoute('sw.extension.store.detail')) {
                this.$router.push({ name: 'sw.extension.store.detail', params: { id: '21761' } });
                return;
            }

            this.$router.push({ name: 'sw.extension.store.landing-page' });
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `onClickInstallAgenticCommercePlugin`
         *
         * Calls `onClickInstallAgenticCommercePlugin` for the template with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedOnClickInstallAgenticCommercePlugin() {
            Shopware.Feature.silence('V6_8_0_0', () => {
                this.onClickInstallAgenticCommercePlugin();
            });
        },

        createdComponent() {
            Shopware.ExtensionAPI.publishData({
                id: 'sw-sales-channel-detail__salesChannel',
                path: 'salesChannel',
                scope: this,
            });
            this.loadEntityData();
            this.loadProductExportTemplates();
        },

        loadEntityData() {
            const hasRouteId = Boolean(this.$route.params.id);
            const hasRouteTypeId = Boolean(this.$route.params.typeId);

            // @deprecated tag:v6.8.0 - Will be removed, Agentic Commerce moves to the SwagAgenticCommerce extension
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                if (!hasRouteId && hasRouteTypeId && this.salesChannel?.id) {
                    // `silence()` throws on a returned promise, and only the synchronous guard needs the silence.
                    Shopware.Feature.silence('V6_8_0_0', () => {
                        void this.loadAgenticCommerceExportConfig();
                    });
                    return;
                }
            }

            if (!hasRouteId) {
                return;
            }

            if (hasRouteTypeId) {
                // @deprecated tag:v6.8.0 - Will be removed, Agentic Commerce moves to the SwagAgenticCommerce extension
                if (!Shopware.Feature.isActive('V6_8_0_0')) {
                    // `silence()` throws on a returned promise, and only the synchronous guard needs the silence.
                    Shopware.Feature.silence('V6_8_0_0', () => {
                        void this.loadAgenticCommerceExportConfig();
                    });
                }

                return;
            }

            if (this.salesChannel) {
                this.salesChannel = null;
            }

            this.loadSalesChannel();
            this.loadCustomFieldSets();
        },

        loadSalesChannel() {
            this.isLoading = true;
            this.salesChannelRepository
                .get(this.$route.params.id.toLowerCase(), Context.api, this.getLoadSalesChannelCriteria())
                .then((entity) => {
                    this.salesChannel = entity;
                    this.loadMaintenancePasswordStatus();

                    if (!this.salesChannel.maintenanceIpAllowlist) {
                        this.salesChannel.maintenanceIpAllowlist = [];
                    }

                    this.generateAccessUrl();
                    // @deprecated tag:v6.8.0 - Will be removed, Agentic Commerce moves to the SwagAgenticCommerce extension
                    if (!Shopware.Feature.isActive('V6_8_0_0')) {
                        // `silence()` throws on a returned promise, and only the synchronous guard needs the silence.
                        Shopware.Feature.silence('V6_8_0_0', () => {
                            void this.loadAgenticCommerceExportConfig();
                        });
                    }

                    this.detectCurrentTemplate();

                    this.isLoading = false;
                });
        },

        getLoadSalesChannelCriteria() {
            const criteria = new Criteria(1, 25);

            criteria.getAssociation('paymentMethods').addSorting(Criteria.sort('distinguishableName', 'ASC'));
            criteria.getAssociation('shippingMethods').addSorting(Criteria.sort('name', 'ASC'));
            criteria.getAssociation('countries').addSorting(Criteria.sort('name', 'ASC'));
            criteria.getAssociation('currencies').addSorting(Criteria.sort('name', 'ASC'));
            criteria.addAssociation('domains');
            criteria
                .getAssociation('languages')
                .addSorting(Criteria.sort('name', 'ASC'))
                .addFilter(Criteria.equals('active', true));
            criteria.addAssociation('analytics');
            criteria.addAssociation('salesChannelFiles');

            criteria.addAssociation('productExports');
            criteria.addAssociation('productExports.salesChannelDomain.salesChannel');

            criteria.getAssociation('domains.language').addSorting(Criteria.sort('name', 'ASC'));
            criteria.getAssociation('domains.snippetSet').addSorting(Criteria.sort('name', 'ASC'));
            criteria.addAssociation('domains.currency');
            criteria.addAssociation('domains.productExports');

            return criteria;
        },

        onTemplateSelected(templateName) {
            if (this.productComparison.templates === null || this.productComparison.templates[templateName] === undefined) {
                return;
            }

            this.productComparison.selectedTemplate = { ...this.productComparison.templates[templateName] };
            const contentChanged = Object.keys(this.productComparison.selectedTemplate).some((value) => {
                return this.productExport[value] !== this.productComparison.selectedTemplate[value];
            });

            if (!contentChanged) {
                this.productComparison.templateName = templateName;
                return;
            }

            this.productComparison.previousTemplateName = this.productComparison.templateName;
            this.productComparison.templateName = templateName;
            this.productComparison.showTemplateModal = true;
        },

        onTemplateModalClose() {
            this.productComparison.selectedTemplate = null;
            this.productComparison.templateName = this.productComparison.previousTemplateName ?? null;
            this.productComparison.previousTemplateName = null;
            this.productComparison.showTemplateModal = false;
        },

        onTemplateModalConfirm() {
            const selectedTemplate = this.productComparison.selectedTemplate;

            Object.keys(selectedTemplate).forEach((key) => {
                if (key === 'providerName') {
                    this.productExport.provider = selectedTemplate[key];
                    return;
                }

                this.productExport[key] = selectedTemplate[key];
            });

            this.productComparison.selectedTemplate = null;
            this.productComparison.previousTemplateName = null;
            this.productComparison.showTemplateModal = false;

            this.createNotificationInfo({
                message: this.$t('sw-sales-channel.detail.productComparison.templates.message.template-applied-message'),
            });
        },

        loadCustomFieldSets() {
            this.customFieldDataProviderService.getCustomFieldSets('sales_channel', false, 100).then((searchResult) => {
                this.customFieldSets = searchResult;
            });
        },

        generateAccessUrl() {
            if (!this.productExport.salesChannelDomain) {
                this.productComparison.productComparisonAccessUrl = '';
                return;
            }

            const domainUrl = this.productExport.salesChannelDomain.url.replace(/\/+$/g, '');
            this.productComparison.productComparisonAccessUrl = `${domainUrl}/store-api/product-export/${this.productExport.accessKey}/${this.productExport.fileName}`;
        },

        loadProductExportTemplates() {
            this.productComparison.templateOptions = Object.values(
                this.exportTemplateService.getProductExportTemplateRegistry(),
            );
            this.productComparison.templates = this.exportTemplateService.getProductExportTemplateRegistry();
        },

        detectCurrentTemplate() {
            if (!this.productComparison.templates || !this.productExport) {
                return;
            }

            const matchedTemplate = this.productComparison.templateOptions.find((template) => {
                return template.bodyTemplate !== undefined && template.bodyTemplate === this.productExport.bodyTemplate;
            });

            if (matchedTemplate) {
                this.productComparison.templateName = matchedTemplate.name;
            }
        },

        saveFinish() {
            this.isSaveSuccessful = false;
        },

        setInvalidFileName(invalidFileName) {
            this.productComparison.invalidFileName = invalidFileName;
        },

        prepareSaveData() {
            const needsProductExport = this.isProductExportChannel;

            if (needsProductExport && !this.salesChannel.productExports.length) {
                this.salesChannel.productExports.add(this.productExport);
            }

            return this.updateAnalytics();
        },

        async saveSalesChannel() {
            const analyticsId = this.prepareSaveData();

            try {
                await this.salesChannelRepository.save(this.salesChannel, Context.api);

                if (analyticsId && !this.salesChannel?.analytics?.trackingId) {
                    await this.salesChannelAnalyticsRepository.delete(analyticsId, Context.api);
                }

                Shopware.Utils.EventBus.emit('sw-sales-channel-detail-sales-channel-change');
            } catch (_error) {
                this.createNotificationError({
                    message: this.$t(
                        'sw-sales-channel.detail.messageSaveError',
                        {
                            name: this.salesChannel.name || this.placeholder(this.salesChannel, 'name'),
                        },
                        0,
                    ),
                });

                return false;
            }

            return true;
        },

        /**
         * Saves the sales channel, its export config and the maintenance password.
         * A new password is stored before the sales channel, because it has no effect until the maintenance mode is
         * active. Enabling the maintenance mode together with a failing password request would otherwise lock out
         * everybody. Removing the password happens after the sales channel was saved for the same reason.
         */
        async saveAll() {
            const maintenancePassword = this.getMaintenancePasswordToSave();
            // a new sales channel does not exist before its first save
            const savePasswordFirst =
                typeof maintenancePassword === 'string' &&
                maintenancePassword !== '' &&
                this.salesChannel?.isNew?.() !== true;

            if (savePasswordFirst && !(await this.saveMaintenancePassword(maintenancePassword))) {
                return false;
            }

            if (!(await this.saveSalesChannel())) {
                return false;
            }

            // @deprecated tag:v6.8.0 - Will be removed, Agentic Commerce moves to the SwagAgenticCommerce extension
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                // `silence()` throws on a returned promise, and only the synchronous guard needs the silence.
                let configSaving;
                Shopware.Feature.silence('V6_8_0_0', () => {
                    configSaving = this.saveAgenticCommerceExportConfig();
                });

                if (!(await configSaving)) {
                    return false;
                }
            }

            if (savePasswordFirst || maintenancePassword === null) {
                return true;
            }

            return this.saveMaintenancePassword(maintenancePassword);
        },

        async onSave() {
            if (!this.validateRequiredSalesChannelFields()) {
                return;
            }

            if (!this.validateMaintenancePassword()) {
                return;
            }

            // @deprecated tag:v6.8.0 - Will be removed, Agentic Commerce moves to the SwagAgenticCommerce extension
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                if (!Shopware.Feature.silence('V6_8_0_0', () => this.validateAgenticCommerceExportConfig())) {
                    this.isLoading = false;
                    return;
                }
            }

            this.isLoading = true;
            this.isSaveSuccessful = false;

            const saveSuccessful = await this.saveAll();

            this.isLoading = false;

            if (!saveSuccessful) {
                return;
            }

            this.isSaveSuccessful = true;
            this.loadEntityData();
        },

        getDefaultMaintenancePassword() {
            return {
                isEnabled: false,
                isSet: false,
                value: '',
                error: null,
            };
        },

        onUpdateMaintenancePassword(maintenancePassword) {
            this.maintenancePassword = maintenancePassword;
        },

        async loadMaintenancePasswordStatus() {
            this.maintenancePassword = this.getDefaultMaintenancePassword();

            const salesChannelId = this.salesChannel?.id;
            if (!salesChannelId) {
                return;
            }

            try {
                const { isSet } = await this.salesChannelService.getMaintenancePasswordStatus(salesChannelId);

                // the page is reused for another sales channel, while the request was running
                if (this.salesChannel?.id !== salesChannelId) {
                    return;
                }

                this.maintenancePassword.isSet = isSet === true;
                this.maintenancePassword.isEnabled = this.maintenancePassword.isSet;
            } catch (_error) {
                if (this.salesChannel?.id !== salesChannelId) {
                    return;
                }

                this.createNotificationError({
                    message: this.$t('sw-sales-channel.detail.maintenancePasswordLoadError'),
                });
            }
        },

        validateMaintenancePassword() {
            const { isEnabled, isSet, value } = this.maintenancePassword;
            this.maintenancePassword.error = null;

            if (!isEnabled) {
                return true;
            }

            // an empty field keeps an already stored password
            if (value === '' && isSet) {
                return true;
            }

            if (value === '') {
                this.maintenancePassword.error = new ShopwareError({ code: 'c1051bb4-d103-4f74-8988-acbcafc7fdc3' });
            } else {
                const passwordLength = [...value].length;
                // bcrypt uses only the first 72 bytes of the UTF-8 encoded password
                const passwordBytes = new Blob([value]).size;

                if (passwordLength >= MIN_MAINTENANCE_PASSWORD_LENGTH && passwordBytes <= MAX_MAINTENANCE_PASSWORD_BYTES) {
                    return true;
                }

                this.maintenancePassword.error = new ShopwareError({
                    code: 'SYSTEM__MAINTENANCE_PASSWORD_INVALID_LENGTH',
                    detail: this.$t('sw-sales-channel.detail.maintenancePasswordInvalidLength'),
                });
            }

            this.createNotificationError({
                message: this.$t('global.notification.notificationSaveErrorMessageRequiredFieldsInvalid'),
            });

            return false;
        },

        getMaintenancePasswordToSave() {
            const { isEnabled, isSet, value } = this.maintenancePassword;

            if (isEnabled && value !== '') {
                return value;
            }

            // an empty password removes the password protection
            return !isEnabled && isSet ? '' : null;
        },

        async saveMaintenancePassword(password) {
            if (!this.salesChannel?.id) {
                return true;
            }

            try {
                await this.salesChannelService.saveMaintenancePassword(this.salesChannel.id, password);

                return true;
            } catch (error) {
                const code = error?.response?.data?.errors?.[0]?.code;

                // the server message is not translated, so only known error codes get a specific message
                this.createNotificationError({
                    message: this.$t(
                        MAINTENANCE_PASSWORD_SAVE_ERROR_SNIPPETS.get(code) ??
                            'sw-sales-channel.detail.maintenancePasswordSaveError',
                    ),
                });

                return false;
            }
        },

        /** @deprecated tag:v6.8.0 - Will be removed */
        validateAgenticCommerceExportConfig() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail.validateAgenticCommerceExportConfig() is deprecated. Will be removed.',
            );

            const requiredError = new ShopwareError({ code: 'c1051bb4-d103-4f74-8988-acbcafc7fdc3' });
            const activeProvider =
                this.productExport?.provider ?? this.deprecatedDefaultAgenticCommerceExportConfig[0]?.provider;
            let isValid = true;

            const activeEntries = this.agenticCommerceExportConfig.filter((entry) => {
                return entry.isLoaded && entry.provider === activeProvider;
            });

            for (const entry of activeEntries) {
                for (const el of entry.elements.filter((el) => el.config?.required && !entry.values[el.name])) {
                    entry.errors[el.name] = requiredError;
                    isValid = false;
                }
            }

            return isValid;
        },

        /** @deprecated tag:v6.8.0 - Will be removed */
        async loadAgenticCommerceExportConfig() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail.loadAgenticCommerceExportConfig() is deprecated. Will be removed.',
            );

            // Ends the caller's `Feature.silence()` before the body, so it silences only this guard.
            await Promise.resolve();

            this.agenticCommerceExportConfig = this.deprecatedDefaultAgenticCommerceExportConfig.map((configEntry) => {
                return {
                    ...configEntry,
                    elements: [],
                    values: {},
                    errors: {},
                    isLoading: false,
                    isLoaded: false,
                };
            });

            if (!this.deprecatedIsAgenticCommerce || !this.salesChannel?.id) {
                return;
            }

            await Promise.all(
                this.agenticCommerceExportConfig.map(async (configEntry) => {
                    configEntry.isLoading = true;

                    try {
                        const [config, values] = await Promise.all([
                            this.systemConfigApiService.getConfig(configEntry.systemConfigDomain),
                            this.systemConfigApiService.getValues(configEntry.systemConfigDomain, this.salesChannel.id),
                        ]);

                        configEntry.elements = config.flatMap((card) => card.elements);
                        configEntry.values = values;
                        configEntry.isLoaded = true;
                    } catch (_error) {
                        this.createNotificationError({
                            message: this.$t('sw-sales-channel.detail.messageAPIError'),
                        });
                    } finally {
                        configEntry.isLoading = false;
                    }
                }),
            );
        },

        /** @deprecated tag:v6.8.0 - Will be removed */
        async saveAgenticCommerceExportConfig() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail.saveAgenticCommerceExportConfig() is deprecated. Will be removed.',
            );

            // Ends the caller's `Feature.silence()` before the body, so it silences only this guard.
            await Promise.resolve();

            if (!this.deprecatedIsAgenticCommerce || !this.salesChannel?.id) {
                return true;
            }

            const loadedConfigs = this.agenticCommerceExportConfig.filter((configEntry) => configEntry.isLoaded);

            if (loadedConfigs.length === 0) {
                return true;
            }

            const mergedValues = loadedConfigs.reduce((accumulator, configEntry) => {
                return {
                    ...accumulator,
                    ...objectHelper.deepCopyObject(configEntry.values),
                };
            }, {});

            try {
                await this.systemConfigApiService.batchSave({
                    [this.salesChannel.id]: mergedValues,
                });

                return true;
            } catch (_error) {
                this.createNotificationError({
                    message: this.$t('sw-sales-channel.detail.messageSaveError', {
                        name: this.salesChannel.name || this.placeholder(this.salesChannel, 'name'),
                    }),
                });

                return false;
            }
        },

        updateAnalytics() {
            const analyticsId = this.salesChannel.analyticsId;
            if (analyticsId && !this.salesChannel?.analytics?.trackingId) {
                this.salesChannel.analyticsId = null;
                delete this.salesChannel.analytics;
            }

            return analyticsId;
        },

        abortOnLanguageChange() {
            return this.salesChannelRepository.hasChanges(this.salesChannel);
        },

        async saveOnLanguageChange() {
            if (!this.validateRequiredSalesChannelFields()) {
                return Promise.reject();
            }

            this.isLoading = true;
            this.isSaveSuccessful = false;

            const saveSuccessful = await this.saveSalesChannel();

            this.isLoading = false;

            if (!saveSuccessful) {
                return Promise.reject();
            }

            this.isSaveSuccessful = true;

            return true;
        },

        onChangeLanguage() {
            this.loadEntityData();
        },

        validateRequiredSalesChannelFields() {
            if (!this.salesChannel) {
                return false;
            }

            const missingFields = this.getRequiredSalesChannelFields().filter((fieldName) => {
                return this.isRequiredFieldEmpty(this.salesChannel[fieldName]);
            });

            if (missingFields.length <= 0) {
                return true;
            }

            this.clearRequiredSalesChannelFieldErrors();
            missingFields.forEach((fieldName) => this.addRequiredSalesChannelFieldError(fieldName));

            this.createNotificationError({
                message: this.$t('global.notification.notificationSaveErrorMessageRequiredFieldsInvalid'),
            });

            this.isLoading = false;

            return false;
        },

        getRequiredSalesChannelFields() {
            if (this.isProductExportChannel) {
                return REQUIRED_PRODUCT_EXPORT_FIELDS;
            }

            return REQUIRED_BASE_FIELDS;
        },

        isRequiredFieldEmpty(value) {
            if (value === undefined || value === null) {
                return true;
            }

            if (typeof value === 'string') {
                return value.trim() === '';
            }

            return false;
        },

        addRequiredSalesChannelFieldError(fieldName) {
            Shopware.Store.get('error').addApiError({
                expression: this.getRequiredSalesChannelFieldErrorExpression(fieldName),
                error: new ShopwareError(EntityValidationService.createRequiredError(`/0/${fieldName}`)),
            });
        },

        clearRequiredSalesChannelFieldErrors() {
            this.getRequiredSalesChannelFields().forEach((fieldName) => {
                this.clearRequiredSalesChannelFieldError(fieldName);
            });
        },

        clearResolvedRequiredSalesChannelFieldErrors() {
            if (!this.salesChannel?.id) {
                return;
            }

            this.getRequiredSalesChannelFields().forEach((fieldName) => {
                if (this.isRequiredFieldEmpty(this.salesChannel[fieldName])) {
                    return;
                }

                this.clearRequiredSalesChannelFieldError(fieldName);
            });
        },

        clearRequiredSalesChannelFieldError(fieldName) {
            const error = this.getRequiredSalesChannelFieldError(fieldName);

            if (error?.code !== EntityValidationService.ERROR_CODE_REQUIRED) {
                return;
            }

            Shopware.Store.get('error').removeApiError(this.getRequiredSalesChannelFieldErrorExpression(fieldName));
        },

        getRequiredSalesChannelFieldError(fieldName) {
            return Shopware.Store.get('error').getApiErrorFromPath(this.getSalesChannelEntityName(), this.salesChannel.id, [
                fieldName,
            ]);
        },

        getRequiredSalesChannelFieldErrorExpression(fieldName) {
            return `${this.getSalesChannelEntityName()}.${this.salesChannel.id}.${fieldName}`;
        },

        getSalesChannelEntityName() {
            return typeof this.salesChannel.getEntityName === 'function'
                ? this.salesChannel.getEntityName()
                : 'sales_channel';
        },
    },
};
