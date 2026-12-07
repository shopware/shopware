/**
 * @sw-package inventory
 */
import template from './sw-settings-number-range-create.html.twig';

const utils = Shopware.Utils;

const {
    Data: { Criteria },
} = Shopware;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    data() {
        return {
            hasProductNumberRange: false,
            isShowProductWarning: false,
        };
    },

    beforeRouteEnter(to, from, next) {
        if (to.name.includes('sw.settings.number.range.create') && !to.params.id) {
            to.params.id = utils.createId();
        }

        next();
    },

    computed: {
        productNumberRangeCriteria() {
            const criteria = new Criteria(1, 1);

            criteria.setTotalCountMode(0);
            criteria.addFilter(
                Criteria.multi('and', [
                    Criteria.equals('type.global', true),
                    Criteria.equals('type.technicalName', 'product'),
                ]),
            );

            return criteria;
        },

        numberRangeTypeCriteria() {
            const criteria = new Criteria(1, 25);

            if (this.hasProductNumberRange) {
                criteria.addFilter(Criteria.equals('global', false));
            }

            criteria.addSorting(Criteria.sort('typeName', 'ASC'));

            return criteria;
        },

        disableNumberRangeTypeSelect() {
            return false;
        },

        showNumberRangeStateFields() {
            return false;
        },
    },

    methods: {
        async createdComponent() {
            await this.getProductNumberRanges();
            if (!Shopware.Store.get('context').isSystemDefaultLanguage) {
                Shopware.Store.get('context').resetLanguageToDefault();
            }

            if (this.$route.params.id) {
                this.numberRange = this.numberRangeRepository.create(Shopware.Context.api, this.$route.params.id);
            } else {
                this.numberRange = this.numberRangeRepository.create();
            }
            this.numberRangeId = this.numberRange.id;
            this.numberRange.start = 1;
            this.numberRange.global = false;
            this.numberRange.pattern = '';
            this.numberRange.isLoading = true;
            this.numberRange.type = this.numberRangeTypeRepository.create();
            this.numberRange.type.global = this.hasProductNumberRange;

            this.$super('createdComponent');
            this.splitPattern();
            this.onChangePattern();
            this.numberRange.isLoading = false;
        },

        saveFinish() {
            this.isSaveSuccessful = false;
            this.$router.push({
                name: 'sw.settings.number.range.detail',
                params: { id: this.numberRange.id },
            });
        },

        onSave() {
            this.$super('onSave');
        },

        checkPatternCollision() {
            return Promise.resolve();
        },

        async getProductNumberRanges() {
            this.numberRangeRepository.searchIds(this.productNumberRangeCriteria).then((items) => {
                this.hasProductNumberRange = items.data.length > 0;
            });
        },

        onChangeType(id, numberRange) {
            this.isShowProductWarning = numberRange && numberRange.technicalName === 'product';
            this.numberRange.global = this.isShowProductWarning;

            // @deprecated tag:v6.8.0 - Will be removed, `loadSalesChannels()` is replaced by `buildSelectedSalesChannelsCollection()`
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                Shopware.Feature.silence('V6_8_0_0', () => {
                    this.loadSalesChannels();
                });
                return;
            }

            this.buildSelectedSalesChannelsCollection();
        },
    },
};
