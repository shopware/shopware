import './sw-settings-customer-group-detail.scss';
import template from './sw-settings-customer-group-detail.html.twig';

/**
 * @sw-package discovery
 */
const { Mixin } = Shopware;
const { Criteria } = Shopware.Data;
const { mapPropertyErrors } = Shopware.Component.getComponentHelper();
const { ShopwareError } = Shopware.Classes;
const types = Shopware.Utils.types;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'repositoryFactory',
        'acl',
        'customFieldDataProviderService',
        'feature',
    ],

    mixins: [
        Mixin.getByName('notification'),
        Mixin.getByName('placeholder'),
        Mixin.getByName('discard-detail-page-changes')('customerGroup'),
    ],

    props: {
        customerGroupId: {
            type: String,
            required: false,
            default: null,
        },
    },

    shortcuts: {
        'SYSTEMKEY+S': {
            active() {
                return this.allowSave;
            },
            method: 'onSave',
        },

        ESCAPE: 'onCancel',
    },

    data() {
        return {
            isLoading: false,
            customerGroup: null,
            isSaveSuccessful: false,
            openSeoModal: false,
            registrationTitleError: null,
            seoUrls: [],
            customFieldSets: null,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(this.identifier),
        };
    },

    computed: {
        identifier() {
            return this.placeholder(this.customerGroup, 'name', '');
        },

        customerGroupRepository() {
            return this.repositoryFactory.create('customer_group');
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement.
         */
        seoUrlRepository() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-settings-customer-group-detail.seoUrlRepository is deprecated. Will be removed without replacement.',
            );

            return this.repositoryFactory.create('seo_url');
        },

        customerGroupCriteria() {
            const criteria = new Criteria(1, 1);

            criteria
                .addAssociation('registrationSalesChannels')
                .getAssociation('registrationSalesChannels')
                .addAssociation('domains')
                .addAssociation('seoUrls');

            criteria
                .getAssociation('registrationSalesChannels')
                .getAssociation('seoUrls')
                .addFilter(Criteria.equals('foreignKey', this.customerGroupId))
                .addFilter(Criteria.equals('pathInfo', `/customer-group-registration/${this.customerGroupId}`))
                .addFilter(Criteria.equals('isCanonical', true))
                .addAssociation('language');

            return criteria;
        },

        registrationSalesChannelCriteria() {
            const criteria = new Criteria(1, 25);

            criteria
                .addAssociation('domains')
                .addAssociation('seoUrls')
                .getAssociation('seoUrls')
                .addFilter(Criteria.equals('foreignKey', this.customerGroupId))
                .addFilter(Criteria.equals('pathInfo', `/customer-group-registration/${this.customerGroupId}`))
                .addFilter(Criteria.equals('isCanonical', true))
                .addAssociation('language');

            return criteria;
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement.
         */
        seoUrlCriteria() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-settings-customer-group-detail.seoUrlCriteria is deprecated. Will be removed without replacement.',
            );

            const criteria = new Criteria(1, 25);

            if (this.customerGroup?.registrationSalesChannels?.length) {
                const salesChannelIds = this.customerGroup.registrationSalesChannels?.getIds();

                criteria.addFilter(Criteria.equalsAny('salesChannelId', salesChannelIds));
            }

            criteria.addFilter(Criteria.equals('pathInfo', `/customer-group-registration/${this.customerGroupId}`));
            criteria.addFilter(Criteria.equals('languageId', Shopware.Context.api.languageId));
            criteria.addFilter(Criteria.equals('isCanonical', true));
            criteria.addAssociation('salesChannel.domains');
            criteria.addGroupField('seoPathInfo');
            criteria.addGroupField('salesChannelId');

            return criteria;
        },

        taxDisplayOptions() {
            return [
                {
                    value: true,
                    name: this.$t('sw-settings-customer-group.detail.taxDisplay.grossLabel'),
                    description: this.$t('sw-settings-customer-group.detail.taxDisplay.grossDescription'),
                },
                {
                    value: false,
                    name: this.$t('sw-settings-customer-group.detail.taxDisplay.netLabel'),
                    description: this.$t('sw-settings-customer-group.detail.taxDisplay.netDescription'),
                },
            ];
        },

        priceBasisOptions() {
            return [
                {
                    value: 'gross',
                    name: this.$t('sw-settings-customer-group.detail.priceBasis.grossLabel'),
                    description: this.$t('sw-settings-customer-group.detail.priceBasis.grossDescription'),
                },
                {
                    value: 'net',
                    name: this.$t('sw-settings-customer-group.detail.priceBasis.netLabel'),
                    description: this.$t('sw-settings-customer-group.detail.priceBasis.netDescription'),
                },
            ];
        },

        entityDescription() {
            return this.placeholder(
                this.customerGroup,
                'name',
                this.$t('sw-settings-customer-group.detail.placeholderNewCustomerGroup'),
            );
        },

        tooltipSave() {
            if (!this.allowSave) {
                return {
                    message: this.$t('sw-privileges.tooltip.warning'),
                    disabled: this.allowSave,
                    showOnDisabledElements: true,
                };
            }

            const systemKey = this.$device.getSystemKey();

            return {
                message: `${systemKey} + S`,
                appearance: 'light',
            };
        },

        tooltipCancel() {
            return {
                message: 'ESC',
                appearance: 'light',
            };
        },

        hasRegistration: {
            get() {
                return this.customerGroup && this.customerGroup.registration !== undefined;
            },
            set(value) {
                if (value) {
                    this.customerGroup.registration = this.customerGroupRegistrationRepository.create();
                } else {
                    this.customerGroup.registration = null;
                }
            },
        },

        technicalUrl() {
            return `<domain-url>/customer-group-registration/${this.customerGroupId}#`;
        },

        ...mapPropertyErrors('customerGroup', ['name']),

        allowSave() {
            return this.customerGroup && this.customerGroup.isNew()
                ? this.acl.can('customer_groups.creator')
                : this.acl.can('customer_groups.editor');
        },

        showCustomFields() {
            return this.customerGroup && this.customFieldSets && this.customFieldSets.length > 0;
        },
    },

    watch: {
        customerGroupId() {
            this.registrationTitleError = null;
            this.createdComponent();
        },
        'customerGroup.registrationTitle'() {
            this.registrationTitleError = null;
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.isLoading = true;
            if (!this.customerGroupId) {
                this.createNotificationError({
                    message: this.$t('global.notification.notificationLoadingDataErrorMessage'),
                });

                this.isLoading = true;
                return;
            }

            this.loadCustomFieldSets();
            this.loadCustomerGroup();
        },

        async loadCustomerGroup() {
            this.isLoading = true;

            try {
                this.customerGroup = await this.customerGroupRepository.get(
                    this.customerGroupId,
                    Shopware.Context.api,
                    this.customerGroupCriteria,
                );
            } finally {
                this.isLoading = false;
            }
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement.
         */
        async loadSeoUrls() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-settings-customer-group-detail.loadSeoUrls() is deprecated. Will be removed without replacement.',
            );

            if (!this.customerGroup?.registrationSalesChannels?.length) {
                this.seoUrls = [];
                return;
            }
            this.seoUrls = await this.seoUrlRepository.search(this.seoUrlCriteria);
        },

        loadCustomFieldSets() {
            this.customFieldDataProviderService.getCustomFieldSets('customer_group').then((sets) => {
                this.customFieldSets = sets;
            });
        },

        onChangeLanguage() {
            this.createdComponent();
        },

        onCancel() {
            this.$router.push({ name: 'sw.settings.customer.group.index' });
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement. Seo URLs are now constructed in the template.
         */
        getSeoUrl(seoUrl) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-settings-customer-group-detail.getSeoUrl() is deprecated. Will be removed without replacement. Seo URLs are now constructed in the template.',
            );

            let shopUrl = '';

            seoUrl.salesChannel.domains.forEach((domain) => {
                if (domain.languageId === seoUrl.languageId) {
                    shopUrl = domain.url;
                }
            });

            return `${shopUrl}/${seoUrl.seoPathInfo}`;
        },

        validateSaveRequest() {
            if (
                Shopware.Context.api.languageId === Shopware.Context.api.systemLanguageId &&
                this.customerGroup.registrationActive &&
                types.isEmpty(this.customerGroup.registrationTitle)
            ) {
                this.createNotificationError({
                    message: this.$t('global.notification.notificationSaveErrorMessageRequiredFieldsInvalid'),
                });

                this.registrationTitleError = new ShopwareError({
                    code: 'CUSTOMER_GROUP_REGISTERATION_MISSING_TITLE',
                    detail: this.$t('global.notification.notificationSaveErrorMessageRequiredFieldsInvalid'),
                });

                this.isLoading = false;
                this.isSaveSuccessful = false;
                return false;
            }

            return true;
        },

        async onSave() {
            this.isSaveSuccessful = false;
            this.isLoading = true;

            if (!this.validateSaveRequest()) {
                return;
            }

            try {
                await this.customerGroupRepository
                    .save(this.customerGroup)
                    .then((response) => (response !== undefined ? this.loadCustomerGroup() : Promise.resolve()));

                this.isSaveSuccessful = true;
            } catch (_err) {
                this.createNotificationError({
                    message: this.$t('sw-settings-customer-group.detail.notificationErrorMessage'),
                });
            } finally {
                this.isLoading = false;
            }
        },
    },
};
