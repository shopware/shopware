/**
 * @sw-package discovery
 */

import template from './sw-sales-channel-detail-base.html.twig';
import readDeprecatedComputed from 'src/core/helper/read-deprecated-computed.helper';
import './sw-sales-channel-detail-base.scss';

const { Component, Mixin, Context, Defaults } = Shopware;
const { Criteria } = Shopware.Data;
const domUtils = Shopware.Utils.dom;
const objectHelper = Shopware.Utils.object;
const ShopwareError = Shopware.Classes.ShopwareError;
const utils = Shopware.Utils;

const { mapPropertyErrors } = Component.getComponentHelper();

const FOREIGN_KEY_CONSTRAINT_VIOLATION_CODE = '1451';

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: {
        salesChannelService: 'salesChannelService',
        productExportService: 'productExportService',
        repositoryFactory: 'repositoryFactory',
        knownIpsService: 'knownIpsService',
        acl: 'acl',
        feature: 'feature',
        /** @deprecated tag:v6.8.0 - Will be removed */
        swSalesChannelDetailGetAgenticCommerceExportConfig: {
            from: 'swSalesChannelDetailGetAgenticCommerceExportConfig',
            default: () => [],
        },
    },

    emits: [
        'template-selected',
        'template-modal-close',
        'template-modal-confirm',
        'invalid-file-name',
        'valid-file-name',
        'access-key-changed',
        'domain-changed',
        'update:maintenance-password',
    ],

    mixins: [Mixin.getByName('notification'), Mixin.getByName('placeholder')],

    props: {
        salesChannel: {
            required: true,
        },

        productExport: {
            // type: Entity
            type: Object,
            required: true,
        },

        storefrontSalesChannelCriteria: {
            type: Criteria,
            required: false,
        },

        customFieldSets: {
            type: Array,
            required: true,
        },

        isLoading: {
            type: Boolean,
            default: false,
        },

        productComparisonAccessUrl: {
            type: String,
            default: '',
        },

        templateOptions: {
            type: Array,
            default: () => [],
        },

        showTemplateModal: {
            type: Boolean,
            default: false,
        },

        templateName: {
            type: String,
            default: null,
        },

        agenticCommerceExportConfig: {
            type: Array,
            required: false,
            default: () => [],
        },

        maintenancePassword: {
            type: Object,
            required: false,
            default: null,
        },
    },

    data() {
        return {
            showDeleteModal: false,
            defaultSnippetSetId: '71a916e745114d72abafbfdc51cbd9d0',
            isLoadingDomains: false,
            deleteDomain: null,
            storefrontDomains: [],
            selectedStorefrontSalesChannel: null,
            invalidFileName: false,
            isFileNameChecking: false,
            disableGenerateByCronjob: false,
            knownIps: [],
            mainCategoriesCollection: null,
            footerCategoriesCollection: null,
            serviceCategoriesCollection: null,
            defaultMeasurementSystemId: null,
            defaultLengthUnitId: null,
            defaultWeightUnitId: null,
        };
    },

    computed: {
        secretAccessKeyFieldType() {
            return this.showSecretAccessKey ? 'text' : 'password';
        },

        isStorefront() {
            return this.salesChannel?.typeId === Defaults.storefrontSalesChannelTypeId;
        },

        isDomainAware() {
            const domainAware = [Defaults.storefrontSalesChannelTypeId, Defaults.apiSalesChannelTypeId];
            return domainAware.includes(this.salesChannel.typeId);
        },

        salesChannelRepository() {
            return this.repositoryFactory.create('sales_channel');
        },

        isProductComparison() {
            return this.salesChannel && this.salesChannel.typeId === Defaults.productComparisonTypeId;
        },

        /** @deprecated tag:v6.8.0 - Will be removed */
        isAgenticCommerce() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail-base.isAgenticCommerce is deprecated. Will be removed.',
            );

            return this.salesChannel && this.salesChannel.typeId === Defaults.agenticCommerceTypeId;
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

        isProductExportChannel() {
            // @deprecated tag:v6.8.0 - Agentic Commerce moves to the SwagAgenticCommerce extension, only the body of this `if` stays
            if (Shopware.Feature.isActive('V6_8_0_0')) {
                return this.isProductComparison;
            }

            return this.isProductComparison || this.deprecatedIsAgenticCommerce;
        },

        /**
         * @private
         *
         * Shows the API access card, which Agentic Commerce channels hide until 6.8.
         */
        showOptionsApiCard() {
            // @deprecated tag:v6.8.0 - Agentic Commerce moves to the SwagAgenticCommerce extension, only the body of this `if` stays
            if (Shopware.Feature.isActive('V6_8_0_0')) {
                return Boolean(this.salesChannel);
            }

            return Boolean(this.salesChannel) && !this.deprecatedIsAgenticCommerce;
        },

        isGoogleProductSearchTemplate() {
            return this.templateName === 'google-product-search-de';
        },

        /** @deprecated tag:v6.8.0 - Will be removed */
        resolvedAgenticCommerceExportConfig() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail-base.resolvedAgenticCommerceExportConfig is deprecated. Will be removed.',
            );

            let entries = [];

            if (Array.isArray(this.agenticCommerceExportConfig) && this.agenticCommerceExportConfig.length > 0) {
                entries = this.agenticCommerceExportConfig;
            } else if (typeof this.swSalesChannelDetailGetAgenticCommerceExportConfig === 'function') {
                entries = this.swSalesChannelDetailGetAgenticCommerceExportConfig() ?? [];
            }

            if (entries.length === 0) {
                return [];
            }

            const activeProvider = this.productExport?.provider || entries[0]?.provider;
            const filtered = entries.filter((entry) => entry.provider === activeProvider);

            return filtered.length > 0 ? filtered : [entries[0]];
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `resolvedAgenticCommerceExportConfig`
         *
         * Reads `resolvedAgenticCommerceExportConfig` for core with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedResolvedAgenticCommerceExportConfig() {
            return readDeprecatedComputed('V6_8_0_0', this, 'resolvedAgenticCommerceExportConfig');
        },

        isHeadlessSalesChannel() {
            return this.salesChannel?.typeId === Defaults.apiSalesChannelTypeId;
        },

        storefrontSalesChannelDomainCriteria() {
            const criteria = new Criteria(1, 25);
            criteria.addAssociation('salesChannel');
            criteria.addFilter(
                Criteria.multi('or', [
                    Criteria.not('and', [Criteria.equals('salesChannel.typeId', Defaults.apiSalesChannelTypeId)]),
                    Criteria.equals('isExternalStorefront', true),
                ]),
            );

            return criteria.addFilter(Criteria.equals('salesChannelId', this.productExport.storefrontSalesChannelId));
        },

        storefrontSalesChannelCurrencyCriteria() {
            const criteria = new Criteria(1, 25);

            /**
             * @deprecated tag:v6.8.0 - The currencies will be loaded without their sales channels.
             */
            if (!Shopware.Feature.isActive('v6.8.0.0')) {
                criteria.addAssociation('salesChannels');
            }

            return criteria.addFilter(Criteria.equals('salesChannels.id', this.productExport.storefrontSalesChannelId));
        },

        paymentMethodCriteria() {
            const criteria = new Criteria(1, 25);

            criteria.addSorting(Criteria.sort('distinguishableName', 'ASC'));

            return criteria;
        },

        countryCriteria() {
            const criteria = new Criteria(1, 25);

            criteria.addSorting(Criteria.sort('name', 'ASC'));

            return criteria;
        },

        languageCriteria() {
            const criteria = new Criteria();

            criteria.addSorting(Criteria.sort('name', 'ASC'));
            criteria.addFilter(Criteria.equals('active', true));

            return criteria;
        },

        disabledCountries() {
            return this.salesChannel?.countries?.filter((country) => country.active === false) ?? [];
        },

        disabledCountryVariant() {
            return this.disabledCountries.find((country) => country.id === this.salesChannel.countryId)
                ? 'attention'
                : 'info';
        },

        disabledPaymentMethods() {
            return this.salesChannel?.paymentMethods?.filter((paymentMethod) => paymentMethod.active === false) ?? [];
        },

        disabledPaymentMethodVariant() {
            return this.disabledPaymentMethods.find(
                (paymentMethod) => paymentMethod.id === this.salesChannel.paymentMethodId,
            )
                ? 'attention'
                : 'info';
        },

        disabledShippingMethods() {
            return this.salesChannel?.shippingMethods?.filter((shippingMethod) => shippingMethod.active === false) ?? [];
        },

        disabledShippingMethodVariant() {
            return this.disabledShippingMethods.find(
                (shippingMethod) => shippingMethod.id === this.salesChannel.shippingMethodId,
            )
                ? 'attention'
                : 'info';
        },

        unservedLanguages() {
            if (this.isProductExportChannel) {
                return [];
            }

            return (
                this.salesChannel.languages?.filter(
                    (language) =>
                        (this.salesChannel.domains?.filter((domain) => domain.languageId === language.id) || []).length ===
                        0,
                ) ?? []
            );
        },

        unservedLanguageVariant() {
            return this.unservedLanguages.find((language) => language.id === this.salesChannel.languageId)
                ? 'attention'
                : 'info';
        },

        primaryUnservedLanguage() {
            return (
                this.unservedLanguages.find((language) => language.id === this.salesChannel.languageId) ??
                this.unservedLanguages[0] ??
                null
            );
        },

        storefrontDomainsLoaded() {
            return this.storefrontDomains.length > 0;
        },

        domainRepository() {
            return this.repositoryFactory.create(this.salesChannel.domains.entity, this.salesChannel.domains.source);
        },

        globalDomainRepository() {
            return this.repositoryFactory.create('sales_channel_domain');
        },

        productExportRepository() {
            return this.repositoryFactory.create('product_export');
        },

        mainNavigationCriteria() {
            const criteria = new Criteria(1, 10);
            return criteria.addFilter(Criteria.equalsAny('type', ['page', 'folder']));
        },

        getIntervalOptions() {
            return [
                {
                    id: 0,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.0'),
                },
                {
                    id: 120,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.120'),
                },
                {
                    id: 300,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.300'),
                },
                {
                    id: 600,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.600'),
                },
                {
                    id: 900,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.900'),
                },
                {
                    id: 1800,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.1800'),
                },
                {
                    id: 3600,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.3600'),
                },
                {
                    id: 7200,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.7200'),
                },
                {
                    id: 14400,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.14400'),
                },
                {
                    id: 28800,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.28800'),
                },
                {
                    id: 43200,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.43200'),
                },
                {
                    id: 86400,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.86400'),
                },
                {
                    id: 172800,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.172800'),
                },
                {
                    id: 259200,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.259200'),
                },
                {
                    id: 345600,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.345600'),
                },
                {
                    id: 432000,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.432000'),
                },
                {
                    id: 518400,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.518400'),
                },
                {
                    id: 604800,
                    label: this.$t('sw-sales-channel.detail.productComparison.intervalLabels.604800'),
                },
            ];
        },

        getFileFormatOptions() {
            return [
                {
                    id: 'csv',
                    label: this.$t('sw-sales-channel.detail.productComparison.fileFormatLabels.csv'),
                },
                {
                    id: 'xml',
                    label: this.$t('sw-sales-channel.detail.productComparison.fileFormatLabels.xml'),
                },
            ];
        },

        getEncodingOptions() {
            return [
                {
                    id: 'ISO-8859-1',
                    label: 'ISO-8859-1',
                },
                {
                    id: 'UTF-8',
                    label: 'UTF-8',
                },
            ];
        },

        invalidFileNameError() {
            if (this.invalidFileName && !this.isFileNameChecking) {
                this.$emit('invalid-file-name');
                return new ShopwareError({
                    code: 'DUPLICATED_PRODUCT_EXPORT_FILE_NAME',
                });
            }

            this.$emit('valid-file-name');
            return null;
        },

        helpTextTaxCalculation() {
            const link = {
                name: 'sw.settings.tax.index',
            };

            return this.$t(
                'sw-sales-channel.detail.helpTextTaxCalculation.label',
                {
                    link: `<sw-internal-link
                           :router-link=${JSON.stringify(link)}
                           :inline="true">
                           ${this.$t('sw-sales-channel.detail.helpTextTaxCalculation.linkText')}
                      </sw-internal-link>`,
                },
                0,
            );
        },

        taxCalculationTypeOptions() {
            return [
                {
                    value: 'horizontal',
                    name: this.$t('sw-sales-channel.detail.taxCalculation.horizontalName'),
                    description: this.$t('sw-sales-channel.detail.taxCalculation.horizontalDescription'),
                },
                {
                    value: 'vertical',
                    name: this.$t('sw-sales-channel.detail.taxCalculation.verticalName'),
                    description: this.$t('sw-sales-channel.detail.taxCalculation.verticalDescription'),
                },
            ];
        },

        maintenanceIpAllowlist: {
            get() {
                return this.salesChannel.maintenanceIpAllowlist ?? [];
            },
            set(value) {
                this.salesChannel.maintenanceIpAllowlist = value;
            },
        },

        ...mapPropertyErrors('salesChannel', ['name', 'customerGroupId', 'navigationCategoryId']),

        ...mapPropertyErrors('productExport', [
            'productStreamId',
            'encoding',
            'fileName',
            'fileFormat',
            'feedLabel',
            'storefrontSalesChannelId',
            'salesChannelDomainId',
            'currencyId',
        ]),

        categoryRepository() {
            return this.repositoryFactory.create('category');
        },

        mainCategoryCriteria() {
            const criteria = new Criteria(1, 25);
            criteria.addFilter(Criteria.equals('id', this.salesChannel.navigationCategoryId || null));

            return criteria;
        },

        footerCategoryCriteria() {
            const criteria = new Criteria(1, 25);
            criteria.addFilter(Criteria.equals('id', this.salesChannel.footerCategoryId || null));

            return criteria;
        },

        serviceCategoryCriteria() {
            const criteria = new Criteria(1, 25);
            criteria.addFilter(Criteria.equals('id', this.salesChannel.serviceCategoryId || null));

            return criteria;
        },

        mainCategories() {
            return this.mainCategoriesCollection ? this.mainCategoriesCollection : [];
        },

        footerCategories() {
            return this.footerCategoriesCollection ? this.footerCategoriesCollection : [];
        },

        serviceCategories() {
            return this.serviceCategoriesCollection ? this.serviceCategoriesCollection : [];
        },

        navigationCategoryPlaceholder() {
            return this.salesChannel.navigationCategoryId ? '' : this.$t('sw-category.base.link.categoryPlaceholder');
        },

        footerCategoryPlaceholder() {
            return this.salesChannel.footerCategoryId ? '' : this.$t('sw-category.base.link.categoryPlaceholder');
        },

        serviceCategoryPlaceholder() {
            return this.salesChannel.serviceCategoryId ? '' : this.$t('sw-category.base.link.categoryPlaceholder');
        },

        businessTimeZoneOptions() {
            return Shopware.Service('timezoneService').getTimezoneOptions();
        },

        salesChannelFavoritesService() {
            return Shopware.Service('salesChannelFavorites');
        },

        currencyCriteria() {
            const criteria = new Criteria(1, 25);

            criteria.addSorting(Criteria.sort('name', 'ASC'));

            return criteria;
        },

        shippingMethodCriteria() {
            const criteria = new Criteria(1, 25);

            criteria.addSorting(Criteria.sort('name', 'ASC'));

            return criteria;
        },

        productStreamCriteria() {
            const criteria = new Criteria();
            criteria.addFilter(Criteria.equals('internal', false));
            return criteria;
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed, because the filter is unused
         */
        dateFilter() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail-base.dateFilter is deprecated. Will be removed, because the filter is unused.',
            );

            return Shopware.Filter.getByName('date');
        },

        cliCommand() {
            if (this.salesChannel.productExports === undefined || this.salesChannel.productExports.length === 0) {
                return '';
            }

            return `php bin/console product-export:generate ${this.salesChannel.productExports[0].storefrontSalesChannelId} ${this.salesChannel.productExports[0].id}`;
        },

        templateSelectOptions() {
            return this.templateOptions
                .filter((exportTemplate) => {
                    // @deprecated tag:v6.8.0 - Will be removed, Agentic Commerce moves to the SwagAgenticCommerce extension
                    if (!Shopware.Feature.isActive('V6_8_0_0')) {
                        if (this.deprecatedIsAgenticCommerce) {
                            return exportTemplate.salesChannelTypeId === Defaults.agenticCommerceTypeId;
                        }
                    }

                    return !exportTemplate.salesChannelTypeId;
                })
                .map((templateOption) => {
                    return {
                        value: templateOption.name,
                        id: templateOption.name,
                        label: this.$t(templateOption.translationKey),
                    };
                });
        },
    },

    watch: {
        'productExport.fileName'() {
            this.onChangeFileName();
        },
        salesChannel() {
            this.createCategoryCollections();
        },
    },

    created() {
        this.knownIpsService.getKnownIps().then((ips) => {
            this.knownIps = ips;
        });

        this.createCategoryCollections();
        this.defaultMeasurementSystemId = this.salesChannel?.measurementSystemId;
        this.defaultLengthUnitId = this.salesChannel?.lengthUnitId;
        this.defaultWeightUnitId = this.salesChannel?.weightUnitId;
    },

    methods: {
        onFeedLabelInput(value) {
            if (value === '') {
                this.productExport.feedLabel = null;

                return;
            }

            this.productExport.feedLabel = value.toUpperCase();
        },

        onToggleMaintenancePassword(isEnabled) {
            this.$emit('update:maintenance-password', {
                ...this.maintenancePassword,
                isEnabled,
                // a typed password is dropped, so enabling the protection again does not save it unseen
                value: isEnabled ? this.maintenancePassword.value : '',
                error: null,
            });
        },

        onChangeMaintenancePassword(value) {
            this.$emit('update:maintenance-password', {
                ...this.maintenancePassword,
                value: value ?? '',
                error: null,
            });
        },

        onGenerateKeys() {
            this.salesChannelService
                .generateKey()
                .then((response) => {
                    this.salesChannel.accessKey = response.accessKey;
                })
                .catch(() => {
                    this.createNotificationError({
                        message: this.$t('sw-sales-channel.detail.messageAPIError'),
                    });
                });
        },

        onGenerateProductExportKey(displaySaveNotification = true) {
            this.productExportService
                .generateKey()
                .then((response) => {
                    this.productExport.accessKey = response.accessKey;
                    this.$emit('access-key-changed');

                    if (displaySaveNotification) {
                        this.createNotificationInfo({
                            message: this.$t('sw-sales-channel.detail.productComparison.messageAccessKeyChanged'),
                        });
                    }
                })
                .catch(() => {
                    this.createNotificationError({
                        message: this.$t('sw-sales-channel.detail.messageAPIError'),
                    });
                });
        },

        onToggleActive() {
            if (this.salesChannel.active !== true || this.isProductExportChannel || this.isHeadlessSalesChannel) {
                return;
            }

            const criteria = new Criteria(1, 25);
            criteria.addAssociation('themes');

            this.salesChannelRepository.get(this.$route.params.id.toLowerCase(), Context.api, criteria).then((entity) => {
                if (entity.extensions.themes !== undefined && entity.extensions.themes.length >= 1) {
                    return;
                }

                this.salesChannel.active = false;
                this.createNotificationError({
                    message: this.$t(
                        'sw-sales-channel.detail.messageActivateWithoutThemeError',
                        {
                            name: this.salesChannel.name || this.placeholder(this.salesChannel, 'name'),
                        },
                        0,
                    ),
                });
            });
        },

        onCloseDeleteModal() {
            this.showDeleteModal = false;
        },

        onConfirmDelete() {
            this.showDeleteModal = false;

            this.$nextTick(async () => {
                const success = await this.deleteSalesChannel(this.salesChannel.id);

                if (!success) {
                    return;
                }

                this.$router.push({ name: 'sw.dashboard.index' });
            });
        },

        deleteSalesChannel(salesChannelId) {
            return this.salesChannelRepository
                .delete(salesChannelId, Context.api)
                .then(() => {
                    Shopware.Utils.EventBus.emit('sw-sales-channel-detail-base-sales-channel-change');
                    this.salesChannelFavoritesService.refresh();

                    return true;
                })
                .catch((error) => {
                    const current = error?.response?.data?.errors?.[0];
                    const assignment = this.extractFkInfo(current?.detail);

                    if (current?.code === FOREIGN_KEY_CONSTRAINT_VIOLATION_CODE && assignment) {
                        Shopware.Store.get('error').resetApiErrors();
                        const translated = this.$t(`global.entities.${assignment}`, 0).toLowerCase();

                        this.createNotificationError({
                            message: this.$t('sw-sales-channel.detail.foreignKeyDelete', {
                                assignment: translated,
                            }),
                        });

                        return false;
                    }

                    throw error;
                });
        },

        extractFkInfo(detail = '') {
            if (!detail.includes('Integrity constraint violation: 1451')) return null;

            // matches e.g. "CONSTRAINT `fk.customer."
            const match = detail.match(/CONSTRAINT `fk\.([^.]+)\./);

            if (!match) return null;

            // returns e.g. "customer"
            return match[1];
        },

        async copyToClipboard() {
            try {
                await domUtils.copyStringToClipboard(this.salesChannel.accessKey);
                this.createNotificationSuccess({
                    message: this.$t('global.sw-field.notification.notificationCopySuccessMessage'),
                });
            } catch (_err) {
                this.createNotificationError({
                    title: this.$t('global.default.error'),
                    message: this.$t('global.sw-field.notification.notificationCopyFailureMessage'),
                });
            }
        },

        onStorefrontSelectionChange(storefrontSalesChannelId) {
            this.productExport.salesChannelDomainId = null;
            this.productExport.salesChannelDomain = null;
            this.loadStorefrontDomains(storefrontSalesChannelId);

            const criteria = new Criteria(1, 1);
            criteria.addAssociation('language');

            this.salesChannelRepository.get(storefrontSalesChannelId, Context.api, criteria).then((entity) => {
                if (!entity) {
                    return;
                }

                this.salesChannel.languageId = entity.languageId;
                this.salesChannel.currencyId = entity.currencyId;
                this.salesChannel.paymentMethodId = entity.paymentMethodId;
                this.salesChannel.shippingMethodId = entity.shippingMethodId;
                this.salesChannel.countryId = entity.countryId;
                this.salesChannel.navigationCategoryId = entity.navigationCategoryId;
                this.salesChannel.navigationCategoryVersionId = entity.navigationCategoryVersionId;
                this.salesChannel.customerGroupId = entity.customerGroupId;

                this.addLanguageToSalesChannel(entity.language);
            });
        },

        /**
         * The server-side SalesChannelValidator rejects a languageId that is
         * not part of the sales channel's language list, so the adopted
         * storefront language has to be added to the language association.
         */
        addLanguageToSalesChannel(language) {
            if (!language || this.salesChannel.languages?.has(language.id) !== false) {
                return;
            }

            this.salesChannel.languages.add(language);
        },

        onStorefrontDomainSelectionChange(storefrontSalesChannelDomainId) {
            this.globalDomainRepository.get(storefrontSalesChannelDomainId).then((entity) => {
                this.productExport.salesChannelDomain = entity;
                this.productExport.currencyId = entity.currencyId;
                this.$emit('domain-changed');
            });
        },

        loadStorefrontDomains(storefrontSalesChannelId) {
            const criteria = new Criteria(1, 25);

            criteria.addFilter(Criteria.equals('salesChannelId', storefrontSalesChannelId));

            this.globalDomainRepository.search(criteria).then((searchResult) => {
                this.storefrontDomains = searchResult;
            });
        },

        onChangeFileName() {
            this.isFileNameChecking = true;
            this.onChangeFileNameDebounce();
        },

        onChangeFileNameDebounce: utils.debounce(function executeChange() {
            if (!this.productExport) {
                return;
            }

            if (typeof this.productExport.fileName !== 'string' || this.productExport.fileName.trim() === '') {
                this.invalidFileName = false;
                this.isFileNameChecking = false;
                return;
            }

            const criteria = new Criteria(1, 1);
            criteria.setTotalCountMode(0);
            criteria.addFilter(
                Criteria.multi('AND', [
                    Criteria.equals('fileName', this.productExport.fileName),
                    Criteria.not('AND', [Criteria.equals('id', this.productExport.id)]),
                ]),
            );

            this.productExportRepository
                .searchIds(criteria)
                .then(({ data }) => {
                    this.invalidFileName = data.length > 0;
                    this.isFileNameChecking = false;
                })
                .catch(() => {
                    this.invalidFileName = true;
                    this.isFileNameChecking = false;
                });
        }, 500),

        changeInterval(value) {
            this.productExport.interval = value;

            this.disableGenerateByCronjob = this.productExport.interval === 0;
            this.productExport.generateByCronjob = !this.disableGenerateByCronjob;
        },

        createCategoryCollections() {
            if (!this.salesChannel) {
                return;
            }

            this.createCategoriesCollection(this.mainCategoryCriteria, 'mainCategoriesCollection');
            this.createCategoriesCollection(this.footerCategoryCriteria, 'footerCategoriesCollection');
            this.createCategoriesCollection(this.serviceCategoryCriteria, 'serviceCategoriesCollection');
        },

        async createCategoriesCollection(criteria, collectionName) {
            this[collectionName] = await this.categoryRepository.search(criteria, Shopware.Context.api);
        },

        onMainSelectionAdd(item) {
            this.salesChannel.navigationCategoryId = item.id;
        },

        onMainSelectionRemove() {
            this.salesChannel.navigationCategoryId = null;
        },

        onFooterSelectionAdd(item) {
            this.salesChannel.footerCategoryId = item.id;
        },

        onFooterSelectionRemove() {
            this.salesChannel.footerCategoryId = null;
        },

        onServiceSelectionAdd(item) {
            this.salesChannel.serviceCategoryId = item.id;
        },

        onServiceSelectionRemove() {
            this.salesChannel.serviceCategoryId = null;
        },

        buildDisabledPaymentAlert(snippet, collection, property = 'name') {
            const route = { name: 'sw.settings.payment.overview' };
            const routeData = this.$router.resolve(route);

            const data = {
                separatedList: collection
                    .map((item) => `<span>${item.translated[property].replaceAll('|', '&vert;')}</span>`)
                    .join(', '),
                paymentSettingsLink: routeData.href,
            };

            return this.$t(snippet, data, collection.length);
        },

        buildDisabledShippingAlert(snippet, collection, property = 'name') {
            const data = {
                name: collection.first().translated[property].replaceAll('|', '&vert;'),
                addition:
                    collection.length > 2
                        ? this.$t('sw-sales-channel.detail.warningDisabledAddition', { amount: collection.length - 1 }, 1)
                        : collection.last().translated[property].replaceAll('|', '&vert;'),
            };

            return this.$t(snippet, data, collection.length);
        },

        buildUnservedLanguagesAlert(snippet, collection, property = 'name') {
            const data = {
                list: collection.map((item) => item[property]).join(', '),
            };

            return this.$t(snippet, data, collection.length);
        },

        onClickCreateDomainForUnservedLanguage() {
            if (typeof this.$refs.salesChannelDomains?.onClickOpenCreateDomainModal !== 'function') {
                return;
            }

            this.$refs.salesChannelDomains.onClickOpenCreateDomainModal({
                languageId: this.primaryUnservedLanguage?.id,
                currencyId: this.salesChannel.currencyId,
            });

            this.$nextTick(() => {
                this.$refs.salesChannelDomains?.$el?.scrollIntoView?.({
                    behavior: 'smooth',
                    block: 'center',
                });
            });
        },

        isFavorite() {
            return this.salesChannelFavoritesService.isFavorite(this.salesChannel.id);
        },

        validateMaintenanceIpCidr(term) {
            return utils.string.isValidIp(term) || utils.string.isValidCidr(term);
        },

        /** @deprecated tag:v6.8.0 - Will be removed */
        getAgenticCommerceExportElementBind(element) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail-base.getAgenticCommerceExportElementBind() is deprecated. Will be removed.',
            );

            const bind = objectHelper.deepCopyObject(element);

            if (['single-select', 'multi-select'].includes(bind.type)) {
                bind.config.labelProperty = 'name';
                bind.config.valueProperty = 'id';
            }

            if (bind.type === 'text-editor') {
                bind.config.componentName = 'sw-text-editor';
            }

            return bind;
        },

        /** @deprecated tag:v6.8.0 - Will be removed */
        getAgenticCommerceExportCardTitle(configEntry) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail-base.getAgenticCommerceExportCardTitle() is deprecated. Will be removed.',
            );

            if (configEntry?.titleSnippet) {
                return this.$t(configEntry.titleSnippet);
            }

            return configEntry?.provider ?? '';
        },

        /** @deprecated tag:v6.8.0 - Will be removed */
        getAgenticCommerceExportCardPositionIdentifier(configEntry) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail-base.getAgenticCommerceExportCardPositionIdentifier() is deprecated. Will be removed.',
            );

            if (configEntry?.positionIdentifier) {
                return configEntry.positionIdentifier;
            }
            return 'sw-sales-channel-detail-base-agentic-commerce-export-config-provider';
        },

        /** @deprecated tag:v6.8.0 - Will be removed */
        onAgenticCommerceExportFieldUpdate(configEntry, fieldName, value) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail-base.onAgenticCommerceExportFieldUpdate() is deprecated. Will be removed.',
            );

            configEntry.values[fieldName] = value;

            if (configEntry.errors?.[fieldName]) {
                delete configEntry.errors[fieldName];
            }
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `getAgenticCommerceExportElementBind`
         *
         * Calls `getAgenticCommerceExportElementBind` for the template with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedGetAgenticCommerceExportElementBind(element) {
            return Shopware.Feature.silence('V6_8_0_0', () => this.getAgenticCommerceExportElementBind(element));
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `getAgenticCommerceExportCardTitle`
         *
         * Calls `getAgenticCommerceExportCardTitle` for the template with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedGetAgenticCommerceExportCardTitle(configEntry) {
            return Shopware.Feature.silence('V6_8_0_0', () => this.getAgenticCommerceExportCardTitle(configEntry));
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `onAgenticCommerceExportFieldUpdate`
         *
         * Calls `onAgenticCommerceExportFieldUpdate` for the template with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedOnAgenticCommerceExportFieldUpdate(configEntry, fieldName, value) {
            Shopware.Feature.silence('V6_8_0_0', () => {
                this.onAgenticCommerceExportFieldUpdate(configEntry, fieldName, value);
            });
        },

        onTrackingConfigChange(config) {
            this.salesChannel.configuration = config;
        },
    },
};
