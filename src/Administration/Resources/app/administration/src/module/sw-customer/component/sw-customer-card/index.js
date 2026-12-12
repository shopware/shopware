import template from './sw-customer-card.html.twig';
import './sw-customer-card.scss';
import errorConfig from '../../error-config.json';
import ApiService from '../../../../core/service/api.service';

/**
 * @sw-package checkout
 */

const { Mixin, Defaults } = Shopware;
const { mapPropertyErrors } = Shopware.Component.getComponentHelper();
const { Criteria } = Shopware.Data;
const { CUSTOMER } = Shopware.Constants;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'acl',
        'contextStoreService',
        'repositoryFactory',
        'customerVatIdService',
    ],

    mixins: [Mixin.getByName('notification'), Mixin.getByName('salutation')],

    props: {
        companyNamesRequired: {
            type: Boolean,
            required: false,
            default: true,
        },

        customer: {
            type: Object,
            required: true,
        },
        title: {
            type: String,
            required: true,
        },
        editMode: {
            type: Boolean,
            required: false,
            default: false,
        },
        isLoading: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    data() {
        return {
            showImitateCustomerModal: false,
            showConvertCustomerModal: false,
            euVatIdPatterns: null,
        };
    },

    computed: {
        avatarName() {
            return Shopware.Utils.string.avatarName(this.customer);
        },

        hasActionSlot() {
            return !!this.$slots.actions?.[0];
        },

        hasAdditionalDataSlot() {
            return !!this.$slots['data-additional']?.[0];
        },

        hasSummarySlot() {
            return !!this.$slots.summary?.[0];
        },

        moduleColor() {
            if (!this.$route.meta.$module) {
                return '';
            }
            return this.$route.meta.$module.color;
        },

        fullName() {
            const hasContactPerson = `${this.customer.firstName ?? ''}${this.customer.lastName ?? ''}`.trim() !== '';

            if (!hasContactPerson) {
                return this.customer.displayName || this.salutation(this.customer);
            }

            return [
                this.salutation(this.customer),
                (this.customer.company ?? '').trim(),
            ]
                .filter((part) => part !== '')
                .join(' - ');
        },

        salutationCriteria() {
            const criteria = new Criteria(1, 25);

            criteria.addFilter(Criteria.not('or', [Criteria.equals('id', Defaults.defaultSalutationId)]));

            return criteria;
        },

        ...mapPropertyErrors('customer', [...errorConfig['sw.customer.detail.base'].customer]),

        accountTypeOptions() {
            return [
                {
                    value: CUSTOMER.ACCOUNT_TYPE_PRIVATE,
                    label: this.$t('sw-customer.customerType.labelPrivate'),
                },
                {
                    value: CUSTOMER.ACCOUNT_TYPE_BUSINESS,
                    label: this.$t('sw-customer.customerType.labelBusiness'),
                },
            ];
        },

        isBusinessAccountType() {
            return this.customer?.accountType === CUSTOMER.ACCOUNT_TYPE_BUSINESS;
        },

        contactPersonRequired() {
            return !this.isBusinessAccountType || this.companyNamesRequired;
        },

        billingCountry() {
            return this.customerVatIdService.getBillingCountry(this.customer);
        },

        isVatIdRequired() {
            return this.customerVatIdService.isVatIdRequired(this.customer, this.billingCountry);
        },

        vatIdIssue() {
            return this.customerVatIdService.getVatIdIssue(
                this.isBusinessAccountType,
                this.customer?.vatIds,
                this.billingCountry,
                this.euVatIdPatterns,
            );
        },

        vatIdWarning() {
            if (this.vatIdIssue === 'required') {
                return this.$t('sw-customer.card.warningVatIdRequired');
            }

            if (this.vatIdIssue !== 'format') {
                return null;
            }

            return this.customerVatIdService.isBlockingVatIdIssue(this.vatIdIssue, this.billingCountry)
                ? this.$t('sw-customer.card.warningVatIdFormatNotCorrect')
                : this.$t('sw-customer.card.warningVatIdFormatUnusual');
        },

        canUseCustomerImitation() {
            if (this.customer.guest) {
                return false;
            }

            if (!this.customer.active) {
                return false;
            }

            if (this.customer.boundSalesChannel) {
                if (!this.customer.boundSalesChannel.active) {
                    return false;
                }

                if (this.customer.boundSalesChannel.typeId !== Defaults.storefrontSalesChannelTypeId) {
                    return false;
                }

                if (!this.customer.boundSalesChannel.domains?.length) {
                    return false;
                }
            }

            return this.acl.can('api_proxy_imitate-customer');
        },

        canUseConvertCustomer() {
            return this.customer.guest && this.acl.can('customer.editor');
        },

        customerImitationWarning() {
            if (this.customer.guest) {
                return this.$t('sw-customer.card.tooltipImitateCustomerGuest');
            }

            if (!this.customer.active) {
                return this.$t('sw-customer.card.tooltipImitateCustomerInactive');
            }

            if (this.customer.boundSalesChannel) {
                if (!this.customer.boundSalesChannel.active) {
                    return this.$t('sw-customer.card.tooltipImitateCustomerInactiveSalesChannel');
                }

                if (this.customer.boundSalesChannel.typeId !== Defaults.storefrontSalesChannelTypeId) {
                    return this.$t('sw-customer.card.tooltipImitateCustomerNoStorefront');
                }

                if (!this.customer.boundSalesChannel.domains?.length) {
                    return this.$t('sw-customer.card.tooltipImitateCustomerNoDomain');
                }
            }

            return this.$t('sw-privileges.tooltip.warning');
        },

        hasSingleBoundSalesChannelUrl() {
            return this.customer.boundSalesChannel?.domains?.length === 1;
        },

        currentUser() {
            return Shopware.Store.get('session').currentUser;
        },

        emailIdnFilter() {
            return Shopware.Filter.getByName('decode-idn-email');
        },
    },

    watch: {
        'customer.accountType'(value) {
            if (value === CUSTOMER.ACCOUNT_TYPE_BUSINESS || !this.customerCompanyError) {
                return;
            }

            Shopware.Store.get('error').removeApiError(`customer.${this.customer.id}.company`);
        },

        'customer.vatIds': {
            deep: true,
            handler() {
                if (!this.customerVatIdsError) {
                    return;
                }

                Shopware.Store.get('error').removeApiError(`customer.${this.customer.id}.vatIds`);
            },
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        async createdComponent() {
            this.euVatIdPatterns = await this.customerVatIdService.loadEuVatIdPatterns();
        },

        getMailTo(mail) {
            return `mailto:${mail}`;
        },

        async onImitateCustomer() {
            if (this.hasSingleBoundSalesChannelUrl) {
                this.contextStoreService
                    .generateImitateCustomerToken(this.customer.id, this.customer.boundSalesChannel.id)
                    .then((response) => {
                        const handledResponse = ApiService.handleResponse(response);

                        this.contextStoreService.redirectToSalesChannelUrl(
                            this.customer.boundSalesChannel.domains.first().url,
                            handledResponse.token,
                            this.customer.id,
                            this.currentUser?.id,
                        );
                    })
                    .catch(() => {
                        this.createNotificationError({
                            message: this.$t('sw-customer.detail.notificationImitateCustomerErrorMessage'),
                        });
                    });
                return;
            }

            this.showImitateCustomerModal = true;
        },

        onCloseImitateCustomerModal() {
            this.showImitateCustomerModal = false;
        },

        onOpenConvertCustomerModal() {
            this.showConvertCustomerModal = true;
        },

        onCloseConvertCustomerModal() {
            this.showConvertCustomerModal = false;
        },
    },
};
