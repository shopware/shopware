import template from './sw-customer-create.html.twig';
import EntityValidationService from 'src/app/service/entity-validation.service';

/**
 * @sw-package checkout
 */

const { mapPropertyErrors } = Shopware.Component.getComponentHelper();
const { ShopwareError } = Shopware.Classes;
const { Mixin } = Shopware;
const { Criteria } = Shopware.Data;
const { CUSTOMER } = Shopware.Constants;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'repositoryFactory',
        'numberRangeService',
        'systemConfigApiService',
        'customerValidationService',
        'companyAccountNameFieldsService',
        'customFieldDataProviderService',
        'customerVatIdService',
    ],

    mixins: [Mixin.getByName('notification')],

    data() {
        return {
            companyNamesRequired: true,
            customer: null,
            address: null,
            customerNumberPreview: '',
            isSaveSuccessful: false,
            isLoading: false,
            customerCustomFieldSets: null,
            billingCountry: null,
        };
    },

    computed: {
        ...mapPropertyErrors('address', ['company']),

        customerRepository() {
            return this.repositoryFactory.create('customer');
        },

        validCompanyField() {
            if (this.customer.accountType !== CUSTOMER.ACCOUNT_TYPE_BUSINESS) {
                return true;
            }

            return this.resolvedCompany !== '';
        },

        resolvedCompany() {
            return this.customer.company?.trim() || this.address.company?.trim() || '';
        },

        contactPersonRequired() {
            return this.customer?.accountType !== CUSTOMER.ACCOUNT_TYPE_BUSINESS || this.companyNamesRequired;
        },

        validContactPersonFields() {
            if (!this.contactPersonRequired) {
                return true;
            }

            return Boolean(this.customer.firstName?.trim().length && this.customer.lastName?.trim().length);
        },

        countryRepository() {
            return this.repositoryFactory.create('country');
        },

        isVatIdRequired() {
            return this.customer?.accountType === CUSTOMER.ACCOUNT_TYPE_BUSINESS && !!this.billingCountry?.vatIdRequired;
        },

        languageRepository() {
            return this.repositoryFactory.create('language');
        },

        languageCriteria() {
            const criteria = new Criteria();
            criteria.setLimit(1);

            if (this.customer?.salesChannelId) {
                criteria.addFilter(Criteria.equals('salesChannelDefaultAssignments.id', this.customer.salesChannelId));
            }

            return criteria;
        },

        languageId() {
            return this.loadLanguage(this.customer?.salesChannelId);
        },

        salutationRepository() {
            return this.repositoryFactory.create('salutation');
        },

        salutationCriteria() {
            const criteria = new Criteria(1, 1);

            criteria.addFilter(Criteria.equals('salutationKey', 'not_specified'));

            return criteria;
        },

        salutationFilter() {
            return Shopware.Filter.getByName('salutation');
        },

        showCustomFieldSets() {
            return !!this.customer && this.customerCustomFieldSets?.length > 0;
        },
    },

    watch: {
        async 'address.countryId'(countryId) {
            this.billingCountry = countryId ? await this.countryRepository.get(countryId) : null;
        },

        'customer.salesChannelId'(salesChannelId) {
            this.loadCompanyNamesRequired();

            this.systemConfigApiService.getValues('core.systemWideLoginRegistration').then((response) => {
                if (response['core.systemWideLoginRegistration.isCustomerBoundToSalesChannel']) {
                    this.customer.boundSalesChannelId = salesChannelId;
                }
            });

            const currentSalesChannelId = salesChannelId;

            this.loadLanguage(currentSalesChannelId)
                .then((languageId) => {
                    if (!this.customer || this.customer.salesChannelId !== currentSalesChannelId) {
                        return;
                    }

                    this.customer.languageId = languageId || Shopware.Context.api.languageId;
                })
                .catch(() => {
                    if (this.customer && this.customer.salesChannelId === currentSalesChannelId) {
                        this.customer.languageId = Shopware.Context.api.languageId;
                    }
                });
        },

        'customer.accountType'(value) {
            if (value === CUSTOMER.ACCOUNT_TYPE_BUSINESS || !this.addressCompanyError) {
                return;
            }

            Shopware.Store.get('error').removeApiError(`customer_address.${this.address.id}.company`);
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        async loadCompanyNamesRequired() {
            const salesChannelId = this.customer?.salesChannelId;

            this.companyNamesRequired = true;

            const required = await this.companyAccountNameFieldsService.isContactPersonRequired(salesChannelId);

            if (this.customer?.salesChannelId !== salesChannelId) {
                return;
            }

            this.companyNamesRequired = required;
        },

        async createdComponent() {
            this.loadCustomFieldSets();

            const defaultSalutationId = await this.getDefaultSalutation();

            Shopware.Store.get('context').resetLanguageToDefault();
            this.customer = this.customerRepository.create();

            const addressRepository = this.repositoryFactory.create(
                this.customer.addresses.entity,
                this.customer.addresses.source,
            );

            this.customer.accountType = CUSTOMER.ACCOUNT_TYPE_PRIVATE;
            this.address = addressRepository.create();

            this.customer.addresses.add(this.address);
            this.customer.defaultBillingAddressId = this.address.id;
            this.customer.defaultShippingAddressId = this.address.id;
            this.customer.password = '';
            this.customer.vatIds = [];
            this.customer.salutationId = defaultSalutationId;
            this.customer.languageId = Shopware.Context.api.languageId;
            this.address.salutationId = defaultSalutationId;

            await this.loadCompanyNamesRequired();
        },

        loadCustomFieldSets() {
            return this.customFieldDataProviderService.getCustomFieldSets('customer').then((customFieldSets) => {
                this.customerCustomFieldSets = customFieldSets;
            });
        },

        saveFinish() {
            this.isSaveSuccessful = false;
            this.$router.push({
                name: 'sw.customer.detail',
                params: { id: this.customer.id },
            });
        },

        validateEmail() {
            const { id, email, boundSalesChannelId } = this.customer;

            if (!email) {
                return Promise.resolve({ isValid: true });
            }

            return this.customerValidationService
                .checkCustomerEmail({
                    id,
                    email,
                    boundSalesChannelId,
                })
                .then((emailIsValid) => {
                    return emailIsValid;
                })
                .catch((exception) => {
                    Shopware.Store.get('error').addApiError({
                        expression: `customer.${this.customer.id}.email`,
                        error: new ShopwareError(exception.response.data.errors[0]),
                    });
                });
        },

        async onSave() {
            this.isLoading = true;

            let hasError = false;
            const res = await this.validateEmail();
            if (!res || !res.isValid) {
                hasError = true;
            }

            this.isSaveSuccessful = false;
            let numberRangePromise = Promise.resolve();
            if (this.customerNumberPreview === this.customer.customerNumber) {
                numberRangePromise = this.numberRangeService
                    .reserve('customer', this.customer.salesChannelId)
                    .then((response) => {
                        this.customerNumberPreview = 'reserved';
                        this.customer.customerNumber = response.number;
                    });
            }

            if (!this.validCompanyField) {
                this.createErrorMessageForCompanyField();
                hasError = true;
            }

            if (!this.validContactPersonFields) {
                this.createErrorMessageForContactPerson();
                hasError = true;
            }

            if (!(await this.validVatIdField())) {
                hasError = true;
            }

            if (hasError) {
                this.createNotificationError({
                    message: this.$t('sw-customer.detail.messageSaveError'),
                });
                this.isLoading = false;
                return false;
            }

            if (this.customer.accountType === CUSTOMER.ACCOUNT_TYPE_BUSINESS) {
                this.customer.company = this.resolvedCompany;
                this.address.company = this.resolvedCompany;
            }

            if (!this.contactPersonRequired) {
                this.customer.firstName ??= '';
                this.customer.lastName ??= '';
                this.address.firstName ??= '';
                this.address.lastName ??= '';
            }

            if (this.customer.vatIds) {
                this.customer.vatIds = this.customerVatIdService.normalizeVatIds(this.customer.vatIds);
            }

            const languageId = await this.languageId;
            const context = { ...Shopware.Context.api, ...{ languageId } };

            return numberRangePromise.then(() => {
                return this.customerRepository
                    .save(this.customer, context)
                    .then((response) => {
                        this.isLoading = false;
                        this.isSaveSuccessful = true;

                        return response;
                    })
                    .catch((exception) => {
                        this.createNotificationError({
                            message: this.$t('sw-customer.detail.messageSaveError'),
                        });
                        this.isLoading = false;
                        throw exception;
                    });
            });
        },

        onChangeSalesChannel(salesChannelId) {
            this.customer.salesChannelId = salesChannelId;
            this.numberRangeService.reserve('customer', salesChannelId, true).then((response) => {
                this.customerNumberPreview = response.number;
                this.customer.customerNumber = response.number;
            });
        },

        createErrorMessageForContactPerson() {
            this.isLoading = false;

            [
                'firstName',
                'lastName',
            ].forEach((field) => {
                if (this.customer[field]?.trim().length) {
                    return;
                }

                Shopware.Store.get('error').addApiError({
                    expression: `customer.${this.customer.id}.${field}`,
                    error: new ShopwareError({
                        code: EntityValidationService.ERROR_CODE_REQUIRED,
                    }),
                });
            });
        },

        async validVatIdField() {
            const country = this.address.countryId ? await this.countryRepository.get(this.address.countryId) : null;

            return this.customerVatIdService.validateVatIds(this.customer, country);
        },

        createErrorMessageForCompanyField() {
            this.isLoading = false;
            [
                `customer.${this.customer.id}.company`,
                `customer_address.${this.address.id}.company`,
            ].forEach((expression) => {
                Shopware.Store.get('error').addApiError({
                    expression,
                    error: new Shopware.Classes.ShopwareError({
                        code: EntityValidationService.ERROR_CODE_REQUIRED,
                    }),
                });
            });

            this.createNotificationError({
                message: this.$t('sw-customer.error.COMPANY_IS_REQUIRED'),
            });
        },

        async loadLanguage(salesChannelId) {
            const languageId = Shopware.Context.api.languageId;

            if (!salesChannelId) {
                return languageId;
            }

            const res = await this.languageRepository.searchIds(this.languageCriteria);

            if (!res?.data) {
                return languageId;
            }

            return res.data[0];
        },

        async getDefaultSalutation() {
            const res = await this.salutationRepository.searchIds(this.salutationCriteria);

            return res.data?.[0];
        },
    },
};
