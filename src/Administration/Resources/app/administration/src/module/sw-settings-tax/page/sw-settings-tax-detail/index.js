import { SHIPPED_TAX_NAMES } from '../../constant/sw-settings-tax.constant';
import template from './sw-settings-tax-detail.html.twig';
import './sw-settings-tax-detail.scss';

/**
 * @sw-package checkout
 */

const { Mixin } = Shopware;
const { mapPropertyErrors } = Shopware.Component.getComponentHelper();

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'repositoryFactory',
        'acl',
        'customFieldDataProviderService',
        'systemConfigApiService',
    ],

    mixins: [Mixin.getByName('notification')],

    shortcuts: {
        'SYSTEMKEY+S': {
            active() {
                return this.allowSave;
            },
            method: 'onSave',
        },
        ESCAPE: 'onCancel',
    },

    props: {
        taxId: {
            type: String,
            required: false,
            default: null,
        },
    },

    data() {
        return {
            tax: {},
            isLoading: false,
            isSaveSuccessful: false,
            customFieldSets: null,
            defaultTaxRateId: null,
            changeDefaultTaxRate: false,
            formerDefaultTaxName: '',
            config: {},
            isDefault: false,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(this.identifier),
        };
    },

    computed: {
        identifier() {
            return this.tax.name || '';
        },

        taxRepository() {
            return this.repositoryFactory.create('tax');
        },

        ...mapPropertyErrors('tax', ['name', 'taxRate']),

        isNewTax() {
            return this.tax.isNew === 'function' ? this.tax.isNew() : false;
        },

        allowSave() {
            return this.isNewTax ? this.acl.can('tax.creator') : this.acl.can('tax.editor');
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

        isShopwareDefaultTax() {
            return !!this.tax?.technicalName;
        },

        hasShippedName() {
            return this.isShopwareDefaultTax && SHIPPED_TAX_NAMES.includes(this.tax.name);
        },

        label() {
            return this.hasShippedName ? this.$t(`global.tax-rates.${this.tax.name}`) : this.tax.name;
        },

        showCustomFields() {
            return this.customFieldSets && this.customFieldSets.length > 0;
        },

        isDefaultTaxRate() {
            if (!this.defaultTaxRateId) {
                return false;
            }
            return this.taxId === this.defaultTaxRateId;
        },
    },

    watch: {
        taxId() {
            if (this.taxId !== this.tax.id) {
                // a pending default tax rate change belongs to the previous tax
                this.config = {};
                this.createdComponent();
            }
        },
        isDefaultTaxRate() {
            this.isDefault = this.isDefaultTaxRate;
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.isLoading = true;
            if (this.taxId) {
                this.taxRepository.get(this.taxId).then((tax) => {
                    this.tax = tax;
                    this.isLoading = false;
                });
                this.loadCustomFieldSets();
                this.reloadDefaultTaxRate();

                return;
            }

            this.tax = this.taxRepository.create();
            this.isLoading = false;
        },

        loadCustomFieldSets() {
            this.customFieldDataProviderService.getCustomFieldSets('tax').then((sets) => {
                this.customFieldSets = sets;
            });
        },

        onSave() {
            this.isSaveSuccessful = false;
            this.isLoading = true;

            return this.taxRepository
                .save(this.tax)
                .then(() => {
                    this.isSaveSuccessful = true;
                    if (!this.taxId) {
                        this.$router.push({
                            name: 'sw.settings.tax.detail',
                            params: { id: this.tax.id },
                        });
                    }

                    return this.taxRepository.get(this.tax.id);
                })
                .then((updatedTax) => {
                    this.tax = updatedTax;

                    return this.systemConfigApiService.saveValues(this.config);
                })
                .then(() => {
                    this.defaultTaxRateId = this.tax.id;
                    this.reloadDefaultTaxRate();
                    this.invalidateTaxCaches();
                    this.isLoading = false;
                })
                .catch(() => {
                    this.createNotificationError({
                        message: this.$t('sw-settings-tax.detail.messageSaveError'),
                    });
                    this.isLoading = false;
                });
        },

        onCancel() {
            this.$router.push({ name: 'sw.settings.tax.index' });
        },

        invalidateTaxCaches() {
            const cacheService = Shopware.Service('cacheService');

            cacheService.invalidateCaches({
                cacheKey: ['shared-data', 'taxes'],
            });
            cacheService.invalidateCaches({
                cacheKey: ['shared-data', 'default-tax-rate-id'],
            });
        },

        abortOnLanguageChange() {
            return this.taxRepository.hasChanges(this.tax);
        },

        saveOnLanguageChange() {
            return this.onSave();
        },

        onChangeLanguage(languageId) {
            Shopware.Store.get('context').api.languageId = languageId;
            this.createdComponent();
        },

        changeName(name) {
            this.tax.name = name;
        },

        reloadDefaultTaxRate() {
            this.systemConfigApiService
                .getValues('core.tax')
                .then((response) => {
                    this.defaultTaxRateId = response['core.tax.defaultTaxRate'] ?? null;
                })
                .then(() => {
                    if (this.defaultTaxRateId) {
                        this.taxRepository.get(this.defaultTaxRateId).then((tax) => {
                            this.formerDefaultTaxName = tax.name;
                        });
                    }
                })
                .catch(() => {
                    this.defaultTaxRateId = null;
                });
        },

        onChangeDefaultTaxRate() {
            const newDefaultTax = !this.isDefaultTaxRate ? this.taxId : '';

            this.config['core.tax.defaultTaxRate'] = newDefaultTax;
            this.changeDefaultTaxRate = false;
        },
    },
};
