import template from './sw-settings-tax-rule-modal.html.twig';
import { createSiblingRulesCriteria, needsSchedulingGuard } from '../../service/tax-rule-scheduling-guard.service';

/**
 * @sw-package checkout
 */

const { Context, Mixin } = Shopware;
const { Criteria } = Shopware.Data;
const { mapPropertyErrors } = Shopware.Component.getComponentHelper();

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: ['repositoryFactory'],

    mixins: [Mixin.getByName('notification')],

    emits: ['modal-close'],

    props: {
        tax: {
            type: Object,
            required: true,
        },
        currentRule: {
            type: Object,
            required: false,
            default: null,
        },
    },

    data() {
        return {
            showModal: false,
            taxRule: null,
            currentTaxRuleType: null,
            showSchedulingGuard: false,
            isCheckingSiblings: false,
            isClosed: false,
        };
    },

    computed: {
        taxRuleRepository() {
            return this.repositoryFactory.create('tax_rule');
        },
        taxRuleTypeRepository() {
            return this.repositoryFactory.create('tax_rule_type');
        },
        additionalComponent() {
            if (!this.currentTaxRuleType) {
                return null;
            }

            const subComponentName = this.currentTaxRuleType.technicalName.replace(/_/g, '-');
            return `sw-settings-tax-rule-type-${subComponentName}`;
        },
        taxRuleTypeCriteria() {
            const criteria = new Criteria(1, 25);
            criteria.addSorting(Criteria.sort('position', 'ASC'));

            return criteria;
        },
        countryCriteria() {
            const criteria = new Criteria(1, 25);
            criteria.addSorting(Criteria.sort('name', 'ASC', false));

            return criteria;
        },

        ...mapPropertyErrors('taxRule', [
            'taxRuleTypeId',
            'countryId',
            'taxRate',
            'activeFrom',
        ]),
    },

    created() {
        this.createdComponent();
    },

    methods: {
        changeRuleType(id) {
            this.taxRuleTypeRepository.get(id, Context.api).then((item) => {
                this.currentTaxRuleType = item;
            });
        },
        createdComponent() {
            if (this.currentRule) {
                this.taxRule = this.currentRule;
                if (this.taxRule.taxRuleTypeId) {
                    this.changeRuleType(this.taxRule.taxRuleTypeId);
                }
            } else {
                this.taxRule = this.taxRuleRepository.create();
                this.taxRule.taxId = this.tax.id;
            }
        },

        onClose() {
            this.isClosed = true;
            this.$emit('modal-close');
        },

        onConfirm() {
            this.confirmWithSchedulingGuard();
        },

        async confirmWithSchedulingGuard() {
            if (this.isCheckingSiblings) {
                return;
            }

            this.isCheckingSiblings = true;
            let decision;

            try {
                decision = await this.getSchedulingDecision();
            } finally {
                this.isCheckingSiblings = false;
            }

            if (this.isClosed) {
                return;
            }

            if (decision === 'guard') {
                this.showSchedulingGuard = true;
            } else if (decision === 'save') {
                this.saveTaxRule();
            }
        },

        saveTaxRule() {
            return this.taxRuleRepository
                .save(this.taxRule, Context.api)
                .then(() => {
                    this.isSaveSuccessful = true;

                    this.$emit('modal-close');
                })
                .catch(() => {
                    this.isLoading = false;
                });
        },

        async getSchedulingDecision() {
            const edit = {
                isNew: this.taxRule.isNew(),
                activeFrom: this.taxRule.activeFrom,
                storedActiveFrom: this.taxRule._origin?.activeFrom,
                now: new Date(),
            };

            if (!needsSchedulingGuard(edit, 0)) {
                return 'save';
            }

            try {
                const siblings = await this.taxRuleRepository.search(
                    createSiblingRulesCriteria({
                        id: this.taxRule.id,
                        // the stored country is the one that loses its rule
                        taxId: this.taxRule._origin?.taxId ?? this.taxRule.taxId,
                        countryId: this.taxRule._origin?.countryId ?? this.taxRule.countryId,
                    }),
                    Context.api,
                );

                return needsSchedulingGuard(edit, siblings.total) ? 'guard' : 'save';
            } catch {
                // fail closed: an unchecked edit could silently deactivate the country
                this.createNotificationError({
                    message: this.$t('sw-settings-tax.taxRuleCard.messageSiblingCheckError'),
                });

                return 'error';
            }
        },

        formatActiveFrom() {
            return Shopware.Utils.format.date(this.taxRule.activeFrom);
        },

        onSchedulingGuardCancel() {
            this.showSchedulingGuard = false;
        },

        onSchedulingGuardSaveAnyway() {
            this.showSchedulingGuard = false;

            return this.saveTaxRule();
        },

        onSchedulingGuardAddRule() {
            this.showSchedulingGuard = false;

            // the edited original is never saved, so it keeps its stored values
            const rule = this.taxRuleRepository.create(Context.api);
            rule.taxId = this.taxRule.taxId;
            rule.countryId = this.taxRule.countryId;
            rule.taxRuleTypeId = this.taxRule.taxRuleTypeId;
            rule.data = this.taxRule.data;
            rule.taxRate = this.taxRule.taxRate;
            rule.activeFrom = this.taxRule.activeFrom;

            return this.taxRuleRepository
                .save(rule, Context.api)
                .then(() => {
                    this.$emit('modal-close');
                })
                .catch(() => {
                    this.isLoading = false;
                    this.createNotificationError({
                        message: this.$t('sw-settings-tax.taxRuleCard.messageSaveError'),
                    });
                });
        },
    },
};
