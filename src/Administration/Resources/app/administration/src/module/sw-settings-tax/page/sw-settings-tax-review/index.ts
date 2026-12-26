import type Repository from 'src/core/data/repository.data';
import type CriteriaType from 'src/core/data/criteria.data';
import {
    applyKeepMyRate,
    applyResetToShopwareRate,
    createShippedRulesCriteria,
    isModified,
    needsReview,
    saveReloaded,
} from '../../service/shipped-tax-rate.service';
import type { ShippedRateRule } from '../../service/shipped-tax-rate.service';
import { SHIPPED_TAX_NAMES } from '../../constant/sw-settings-tax.constant';
import template from './sw-settings-tax-review.html.twig';

const { Component, Mixin } = Shopware;
const { Criteria } = Shopware.Data;

type ReviewTax = { name: string; technicalName?: string | null };

/**
 * @sw-package checkout
 *
 * @private
 */
export default Component.wrapComponentConfig({
    template,

    inject: ['repositoryFactory', 'acl'],

    mixins: [Mixin.getByName('notification')],

    data(): {
        rules: Entity<'tax_rule'>[];
        isLoading: boolean;
        loadFailed: boolean;
    } {
        return {
            rules: [],
            isLoading: false,
            loadFailed: false,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    computed: {
        taxRuleRepository(): Repository<'tax_rule'> {
            return this.repositoryFactory.create('tax_rule');
        },

        taxRuleCriteria(): CriteriaType {
            const criteria = createShippedRulesCriteria();

            criteria.addAssociation('country');
            criteria.addAssociation('tax');
            criteria.addAssociation('type');
            criteria.addSorting(Criteria.sort('country.name', 'ASC'));

            return criteria;
        },

        columns(): { property: string; label: string; primary?: boolean; sortable: boolean; align?: string }[] {
            return [
                {
                    property: 'country.name',
                    label: 'sw-settings-tax.review.columnCountry',
                    primary: true,
                    sortable: false,
                },
                {
                    property: 'tax.name',
                    label: 'sw-settings-tax.review.columnTaxGroup',
                    sortable: false,
                },
                {
                    property: 'type.typeName',
                    label: 'sw-settings-tax.review.columnRuleType',
                    sortable: false,
                },
                {
                    property: 'activeFrom',
                    label: 'sw-settings-tax.review.columnActiveFrom',
                    sortable: false,
                },
                {
                    property: 'taxRate',
                    label: 'sw-settings-tax.review.columnInstalledRate',
                    sortable: false,
                },
                {
                    property: 'shippedTaxRate',
                    label: 'sw-settings-tax.review.columnShopwareRate',
                    sortable: false,
                },
                {
                    property: 'status',
                    label: 'sw-settings-tax.review.columnStatus',
                    sortable: false,
                },
                {
                    property: 'actions',
                    label: '',
                    sortable: false,
                    align: 'right',
                },
            ];
        },

        dateFilter() {
            return Shopware.Filter.getByName('date');
        },
    },

    created() {
        void this.createdComponent();
    },

    methods: {
        createdComponent(): Promise<void> {
            return this.getList();
        },

        getList(): Promise<void> {
            this.isLoading = true;

            return this.taxRuleRepository
                .search(this.taxRuleCriteria)
                .then((rules) => {
                    this.loadFailed = false;
                    this.rules = rules.filter((rule) => isModified(rule));
                })
                .catch(() => {
                    this.loadFailed = true;
                    this.rules = [];
                    this.createNotificationError({
                        message: this.$t('sw-settings-tax.review.messageLoadError'),
                    });
                })
                .finally(() => {
                    this.isLoading = false;
                });
        },

        needsReview(rule: ShippedRateRule): boolean {
            return needsReview(rule);
        },

        getTaxLabel(tax: ReviewTax | null | undefined): string {
            if (!tax) {
                return '';
            }

            return tax.technicalName && SHIPPED_TAX_NAMES.includes(tax.name)
                ? this.$t(`global.tax-rates.${tax.name}`)
                : tax.name;
        },

        onResetToShopwareRate(rule: ShippedRateRule): Promise<void> {
            return this.saveRule(rule.id, applyResetToShopwareRate);
        },

        onKeepMyRate(rule: ShippedRateRule): Promise<void> {
            return this.saveRule(rule.id, applyKeepMyRate);
        },

        saveRule(id: string, applyChange: (rule: ShippedRateRule) => void): Promise<void> {
            this.isLoading = true;

            return saveReloaded(this.taxRuleRepository, id, applyChange)
                .catch(() => {
                    this.createNotificationError({
                        message: this.$t('sw-settings-tax.review.messageSaveError'),
                    });
                })
                .then(() => this.getList());
        },
    },
});
