import EntityValidationService from 'src/app/service/entity-validation.service';
import template from './sw-order-new-customer-modal.html.twig';
import './sw-order-new-customer-modal.scss';

/**
 * @sw-package checkout
 */

const { Mixin } = Shopware;
const { Criteria } = Shopware.Data;
const { mapPageErrors } = Shopware.Component.getComponentHelper();
const { CUSTOMER } = Shopware.Constants;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'repositoryFactory',
        'numberRangeService',
        'systemConfigApiService',
        'customerValidationService',
        'customerVatIdService',
        'feature',
        'companyAccountNameFieldsService',
    ],

    emits: ['on-select-existing-customer', 'close'],

    mixins: [Mixin.getByName('notification')],

    data() {
        return {
            customer: null,
            isLoading: false,
            customerNumberPreview: '',
            defaultSalutationId: null,
            activeTab: 'details',
            companyNamesRequired: true,
            billingCountry: null,
        };
    },

    computed: {
        ...mapPageErrors({
            'sw.order.new.customer.detail': {
                customer: [
                    'firstName',
                    'lastName',
                    'email',
                    'salesChannelId',
                    'customerNumber',
                    'groupId',
                ],
            },

            'sw.order.new.customer.address': {
                customer_address: [
                    'firstName',
                    'lastName',
                    'street',
                    'city',
                    'countryId',
                ],
            },
        }),

        customerRepository() {
            return this.repositoryFactory.create('customer');
        },

        addressRepository() {
            return this.repositoryFactory.create('customer_address');
        },

        newCustomerModalTabs() {
            return [
                {
                    label: this.$t('sw-order.newCustomerModal.labelDetails'),
                    name: 'details',
                    hasError: this.swOrderNewCustomerDetailError,
                },
                {
                    label: this.$t('sw-order.createBase.detailsBody.labelBillingAddress'),
                    name: 'billingAddress',
                    hasError: this.swOrderNewCustomerAddressError,
                },
                {
                    label: this.$t('sw-order.createBase.detailsBody.labelShippingAddress'),
                    name: 'shippingAddress',
                    hasError: !this.isSameBilling && this.swOrderNewCustomerAddressError,
                },
            ];
        },

        shippingAddress() {
            if (this.isSameBilling) {
                return this.billingAddress;
            }

            return this.customer !== null ? this.customer.addresses.get(this.customer.defaultShippingAddressId) : null;
        },

        billingAddress() {
            return this.customer !== null ? this.customer.addresses.get(this.customer.defaultBillingAddressId) : null;
        },

        isVatIdRequired() {
            return this.customer?.accountType === CUSTOMER.ACCOUNT_TYPE_BUSINESS && !!this.billingCountry?.vatIdRequired;
        },

        isSameBilling: {
            get() {
                if (this.customer === null) {
                    return true;
                }

                return this.customer.defaultBillingAddressId === this.customer.defaultShippingAddressId;
            },

            set(newValue) {
                if (newValue === this.isSameBilling) {
                    return;
                }

                if (newValue === true) {
                    this.customer.defaultShippingAddressId = this.customer.defaultBillingAddressId;

                    // remove all addresses but default billing...
                    if (this.customer.isNew()) {
                        this.customer.addresses = this.customer.addresses.filter((address) => {
                            return address.id === this.customer.defaultBillingAddressId;
                        });
                    }

                    return;
                }

                const shippingAddress = this.addressRepository.create();
                shippingAddress.salutationId = this.defaultSalutationId;

                this.customer.addresses.add(shippingAddress);
                this.customer.defaultShippingAddressId = shippingAddress.id;
            },
        },

        contactPersonRequired() {
            return this.customer?.accountType !== CUSTOMER.ACCOUNT_TYPE_BUSINESS || this.companyNamesRequired;
        },

        validCompanyField() {
            return this.customer?.accountType === CUSTOMER.ACCOUNT_TYPE_BUSINESS
                ? this.customer?.company?.trim().length
                : true;
        },

        validContactPersonFields() {
            if (!this.contactPersonRequired) {
                return true;
            }

            return Boolean(this.customer?.firstName?.trim().length && this.customer?.lastName?.trim().length);
        },

        countryRepository() {
            return this.repositoryFactory.create('country');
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
            return this.loadLanguage(this.customer.salesChannelId);
        },

        salutationRepository() {
            return this.repositoryFactory.create('salutation');
        },

        salutationCriteria() {
            const criteria = new Criteria(1, 1);

            criteria.addFilter(Criteria.equals('salutationKey', 'not_specified'));

            return criteria;
        },
    },

    watch: {
        async 'billingAddress.countryId'(countryId) {
            this.billingCountry = countryId ? await this.countryRepository.get(countryId) : null;
        },

        'customer.salesChannelId'(salesChannelId) {
            this.systemConfigApiService.getValues('core.systemWideLoginRegistration').then((response) => {
                if (response['core.systemWideLoginRegistration.isCustomerBoundToSalesChannel']) {
                    this.customer.boundSalesChannelId = salesChannelId;
                }
            });
        },

        'customer.accountType'(value) {
            if (value === CUSTOMER.ACCOUNT_TYPE_BUSINESS) {
                return;
            }

            Shopware.Store.get('error').removeApiError(`customer_address.${this.billingAddress?.id}.company`);
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        async createdComponent() {
            this.loadCompanyNamesRequired();
            this.customer = this.customerRepository.create();

            this.defaultSalutationId = await this.getDefaultSalutationId();

            const billingAddress = this.addressRepository.create();
            billingAddress.salutationId = this.defaultSalutationId;

            this.customer.addresses.add(billingAddress);

            this.customer.defaultShippingAddressId = billingAddress.id;
            this.customer.defaultBillingAddressId = billingAddress.id;
            this.customer.accountType = CUSTOMER.ACCOUNT_TYPE_PRIVATE;
            this.customer.vatIds = [];
            this.customer.salutationId = this.defaultSalutationId;
        },

        async onSave() {
            let hasError = false;

            const res = await this.validateEmail();

            if (!res || !res.isValid) {
                hasError = true;
            }

            if (!this.validCompanyField) {
                this.createErrorMessageForCompanyField();
                hasError = true;
            }

            if (!this.validContactPersonFields) {
                this.createErrorMessageForContactPerson();
                hasError = true;
            }

            if (this.customer.accountType === CUSTOMER.ACCOUNT_TYPE_PRIVATE) {
                this.customer.vatIds = [];
            } else if (this.customer.vatIds) {
                this.customer.vatIds = this.customerVatIdService.normalizeVatIds(this.customer.vatIds);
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

            let numberRangePromise = Promise.resolve();
            if (this.customerNumberPreview === this.customer.customerNumber) {
                numberRangePromise = this.numberRangeService
                    .reserve('customer', this.customer.salesChannelId)
                    .then((response) => {
                        this.customerNumberPreview = response.number;
                        this.customer.customerNumber = response.number;
                    });
            }

            return numberRangePromise.then(() => {
                return this.saveCustomer();
            });
        },

        allowBlankContactPerson() {
            if (this.contactPersonRequired) {
                return;
            }

            this.customer.firstName ??= '';
            this.customer.lastName ??= '';

            this.customer.addresses.forEach((address) => {
                address.firstName ??= '';
                address.lastName ??= '';

                if (!address.company?.trim()) {
                    address.company = this.customer.company;
                }
            });
        },

        async loadCompanyNamesRequired() {
            const salesChannelId = this.customer?.salesChannelId;

            this.companyNamesRequired = true;

            const required = await this.companyAccountNameFieldsService.isContactPersonRequired(salesChannelId);

            if (this.customer?.salesChannelId !== salesChannelId) {
                return;
            }

            this.companyNamesRequired = required;
        },

        async saveCustomer() {
            this.allowBlankContactPerson();

            const languageId = await this.languageId;

            const context = { ...Shopware.Context.api, ...{ languageId } };

            return this.customerRepository
                .save(this.customer, context)
                .then((response) => {
                    this.$emit('on-select-existing-customer', this.customer.id);
                    this.isLoading = false;

                    this.onClose();

                    return response;
                })
                .catch(() => {
                    this.createNotificationError({
                        message: this.$t('sw-customer.detail.messageSaveError'),
                    });
                    this.isLoading = false;
                });
        },

        async validVatIdField() {
            const countryId = this.billingAddress?.countryId;
            const country = countryId ? await this.countryRepository.get(countryId) : null;

            return this.customerVatIdService.validateVatIds(this.customer, country);
        },

        onChangeSalesChannel(salesChannelId) {
            this.customer.salesChannelId = salesChannelId;
            this.loadCompanyNamesRequired();
            this.numberRangeService.reserve('customer', salesChannelId, true).then((response) => {
                this.customerNumberPreview = response.number;
                this.customer.customerNumber = response.number;
            });
        },

        onClose() {
            this.clearOwnApiErrors();

            this.$emit('close');
        },

        clearOwnApiErrors() {
            const errorStore = Shopware.Store.get('error');

            [this.billingAddress?.id, this.shippingAddress?.id].forEach((addressId) => {
                if (!addressId) {
                    return;
                }

                errorStore.removeApiError(`customer_address.${addressId}.company`);
            });

            if (this.customer?.id) {
                errorStore.removeApiError(`customer.${this.customer.id}.email`);
                errorStore.removeApiError(`customer.${this.customer.id}.firstName`);
                errorStore.removeApiError(`customer.${this.customer.id}.lastName`);
            }
        },

        createErrorMessageForContactPerson() {
            [
                'firstName',
                'lastName',
            ].forEach((field) => {
                if (this.customer[field]?.trim().length) {
                    return;
                }

                Shopware.Store.get('error').addApiError({
                    expression: `customer.${this.customer.id}.${field}`,
                    error: new Shopware.Classes.ShopwareError({
                        code: EntityValidationService.ERROR_CODE_REQUIRED,
                    }),
                });
            });
        },

        createErrorMessageForCompanyField() {
            Shopware.Store.get('error').addApiError({
                expression: `customer_address.${this.billingAddress.id}.company`,
                error: new Shopware.Classes.ShopwareError({
                    code: EntityValidationService.ERROR_CODE_REQUIRED,
                }),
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
                    if (!exception) {
                        return;
                    }

                    Shopware.Store.get('error').addApiError({
                        expression: `customer.${this.customer.id}.email`,
                        error: exception?.response?.data?.errors[0],
                    });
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

        async getDefaultSalutationId() {
            const res = await this.salutationRepository.searchIds(this.salutationCriteria);

            return res.data?.[0];
        },
    },
};
