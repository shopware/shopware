import template from './sw-tax-rule-card.html.twig';
import './sw-tax-rule-card.scss';

/**
 * @sw-package checkout
 */

const { Mixin } = Shopware;
const { Criteria } = Shopware.Data;

const SHIPPED_RATE_TOLERANCE = 0.0005;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: ['repositoryFactory', 'acl'],

    mixins: [Mixin.getByName('notification')],

    props: {
        tax: {
            type: Object,
            required: true,
        },
        isLoading: {
            type: Boolean,
            required: true,
        },
        disabled: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    data() {
        return {
            taxRulesLoading: false,
            cardLoading: false,
            taxRules: [],
            showModal: false,
            showDeleteModal: false,
            currentRule: null,
            term: '',
            page: 1,
            limit: 25,
            sortBy: 'country.name',
            sortDirection: 'ASC',
            total: undefined,
        };
    },

    computed: {
        taxRuleRepository() {
            return this.repositoryFactory.create('tax_rule');
        },

        taxRulesEmpty() {
            return this.taxRules.length === 0 && !this.term;
        },

        taxRuleCardClasses() {
            return {
                'sw-tax-rule-card--is-empty': this.taxRulesEmpty,
            };
        },

        taxRuleCriteria() {
            const criteria = new Criteria(this.page, this.limit);

            criteria.addSorting(Criteria.sort(this.sortBy, this.sortDirection));

            criteria.addAssociation('type');
            criteria.addAssociation('country');
            criteria.addFilter(Criteria.equals('taxId', this.tax.id));

            if (this.term) {
                criteria.addFilter(
                    Criteria.multi('OR', [
                        Criteria.contains('taxRate', this.term),
                        Criteria.contains('type.technicalName', this.term),
                        Criteria.contains('type.typeName', this.term),
                        Criteria.contains('country.name', this.term),
                    ]),
                );
            }

            return criteria;
        },

        getColumns() {
            return [
                {
                    property: 'country.name',
                    dataIndex: 'country.name',
                    label: 'sw-settings-tax.taxRuleCard.labelCountryName',
                    primary: true,
                },
                {
                    property: 'type.typeName',
                    dataIndex: 'type.typeName',
                    label: 'sw-settings-tax.taxRuleCard.labelAppliesOn',
                },
                {
                    property: 'taxRate',
                    dataIndex: 'taxRate',
                    label: 'sw-settings-tax.taxRuleCard.labelTaxRate',
                },
                {
                    property: 'activeFrom',
                    dataIndex: 'activeFrom',
                    label: 'sw-settings-tax.taxRuleCard.labelActiveFrom',
                },
                {
                    property: 'origin',
                    label: 'sw-settings-tax.taxRuleCard.labelOrigin',
                    sortable: false,
                },
            ];
        },

        /** @deprecated tag:v6.8.0 - Will be removed, use Shopware.Filter.getByName('asset') instead. */
        assetFilter() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                "sw-tax-rule-card.assetFilter is deprecated. Use Shopware.Filter.getByName('asset') instead.",
            );

            return Shopware.Filter.getByName('asset');
        },

        dateFilter() {
            return Shopware.Filter.getByName('date');
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.getList();
        },

        getList() {
            this.taxRulesLoading = true;

            return this.taxRuleRepository.search(this.taxRuleCriteria).then((response) => {
                this.total = response.total;
                this.taxRules = response;
                this.taxRulesLoading = false;
                return Promise.resolve();
            });
        },

        paginate({ page, limit }) {
            this.page = page;
            this.limit = limit;
            this.getList();
        },

        onColumnSort(column) {
            if (this.sortDirection === 'ASC' && column.dataIndex === this.sortBy) {
                this.sortDirection = 'DESC';
            } else {
                this.sortDirection = 'ASC';
            }

            this.sortBy = column.dataIndex;
            this.getList();
        },

        onSearchTermChange(searchTerm) {
            this.term = searchTerm;
            this.getList();
        },

        onModalClose() {
            this.showModal = false;
            this.currentRule = null;
            this.$nextTick(() => this.getList());
        },

        showRuleModal(taxRule) {
            this.currentRule = taxRule;
            this.showModal = true;
        },

        onDelete(id) {
            this.showDeleteModal = id;
        },

        onCloseDeleteModal() {
            this.showDeleteModal = false;
        },

        onConfirmDelete(id) {
            this.showDeleteModal = false;

            return this.taxRuleRepository.delete(id).then(() => {
                this.getList();
            });
        },

        getOrigin(taxRule) {
            if (taxRule.shippedTaxRate === null || taxRule.shippedTaxRate === undefined) {
                return 'yours';
            }

            return Math.abs(taxRule.taxRate - taxRule.shippedTaxRate) < SHIPPED_RATE_TOLERANCE ? 'shopware' : 'modified';
        },

        isModified(taxRule) {
            return this.getOrigin(taxRule) === 'modified';
        },

        needsReview(taxRule) {
            if (!this.isModified(taxRule)) {
                return false;
            }

            if (!taxRule.shippedReviewedAt) {
                return true;
            }

            return new Date(taxRule.shippedReviewedAt) < new Date(taxRule.shippedAt);
        },

        onResetToShopwareRate(taxRule) {
            return this.saveRule(taxRule.id, (rule) => {
                rule.taxRate = rule.shippedTaxRate;
            });
        },

        onKeepMyRate(taxRule) {
            return this.saveRule(taxRule.id, (rule) => {
                // never earlier than shippedAt, so a slow client clock cannot leave the change unacknowledged
                const reviewedAt = Math.max(Date.now(), new Date(rule.shippedAt).getTime() || 0);

                rule.shippedReviewedAt = new Date(reviewedAt).toISOString();
            });
        },

        /**
         * Applies the change to a freshly loaded entity, so the grid row stays untouched if the save fails.
         */
        saveRule(id, applyChange) {
            this.cardLoading = true;

            return this.taxRuleRepository
                .get(id)
                .then((rule) => {
                    applyChange(rule);

                    return this.taxRuleRepository.save(rule);
                })
                .catch(() => {
                    this.createNotificationError({
                        message: this.$t('sw-settings-tax.taxRuleCard.messageSaveError'),
                    });
                })
                .then(() => this.getList())
                .finally(() => {
                    this.cardLoading = false;
                });
        },

        hasTypeCellComponent(taxRule) {
            const subComponentName = `sw-settings-tax-rule-type-${taxRule.type.technicalName.replace(/_/g, '-')}-cell`;

            return Shopware.Component.getComponentRegistry().has(subComponentName);
        },

        getTypeCellComponent(taxRule) {
            return `sw-settings-tax-rule-type-${taxRule.type.technicalName.replace(/_/g, '-')}-cell`;
        },
    },
};
