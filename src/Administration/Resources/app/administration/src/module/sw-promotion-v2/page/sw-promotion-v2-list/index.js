/**
 * @sw-package checkout
 */
import { createListingLoads } from 'src/app/helper/listing-load.helper';
import template from './sw-promotion-v2-list.html.twig';
import './sw-promotion-v2-list.scss';

const { Mixin, Context } = Shopware;
const { Criteria } = Shopware.Data;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: ['repositoryFactory', 'acl'],

    mixins: [Mixin.getByName('listing'), Mixin.getByName('notification')],

    data() {
        return {
            isLoading: true,
            promotions: null,
            total: 0,
            showDeleteModal: false,
            sortBy: 'createdAt',
            sortDirection: 'DESC',
            searchConfigEntity: 'promotion',
            refetchOnChangeOf: 'promotion',
            /** @private */
            listingLoads: createListingLoads(this, 'listing'),
            /** @private */
            isDuplicating: false,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    computed: {
        promotionRepository() {
            return this.repositoryFactory.create('promotion');
        },

        promotionCriteria() {
            return new Criteria(this.page, this.limit)
                .setTerm(this.term)
                .addSorting(Criteria.sort(this.sortBy, this.sortDirection));
        },

        promotionColumns() {
            return this.getPromotionColumns();
        },

        addButtonTooltip() {
            return {
                message: this.$t('sw-privileges.tooltip.warning'),
                disabled: this.acl.can('promotion.creator'),
                showOnDisabledElements: true,
                position: 'bottom',
            };
        },

        dateFilter() {
            return Shopware.Filter.getByName('date');
        },

        allowBulkDelete() {
            return !this.selectionArray.some((item) => item.orderCount > 0);
        },

        adminEsEnable() {
            if (!Shopware.Feature.isActive('ENABLE_OPENSEARCH_FOR_ADMIN_API')) {
                return false;
            }

            return Context.app.adminEsEnable ?? false;
        },
    },

    methods: {
        /**
         * A silent load leaves the loading state alone, so the grid keeps its rows and swaps them in place.
         */
        async getList({ silent = false } = {}) {
            const load = this.listingLoads.start({ silent });

            try {
                let criteria;
                if (this.adminEsEnable) {
                    criteria = this.promotionCriteria;
                    criteria.setTerm(this.term);
                } else {
                    criteria = await this.addQueryScores(this.term, this.promotionCriteria);
                }
                if (!this.entitySearchable) {
                    await load.end(() => (this.total = 0));

                    return false;
                }

                const searchResult = await this.promotionRepository.search(criteria);
                await load.end(() => {
                    this.total = searchResult.total;
                    this.promotions = searchResult;
                });

                return this.promotions;
            } catch (error) {
                load.fail();
                throw error;
            }
        },

        onChangeLanguage() {
            this.getList();
        },

        getPromotionColumns() {
            return [
                {
                    property: 'name',
                    label: 'sw-promotion-v2.list.columnName',
                    routerLink: 'sw.promotion.v2.detail',
                    inlineEdit: 'string',
                    allowResize: true,
                    primary: true,
                },
                {
                    property: 'active',
                    label: 'sw-promotion-v2.list.columnActive',
                    inlineEdit: 'boolean',
                    allowResize: true,
                    align: 'center',
                },
                {
                    property: 'validFrom',
                    label: 'sw-promotion-v2.list.columnValidFrom',
                    inlineEdit: 'date',
                    allowResize: true,
                    align: 'left',
                },
                {
                    property: 'validUntil',
                    label: 'sw-promotion-v2.list.columnValidUntil',
                    inlineEdit: 'date',
                    allowResize: true,
                    align: 'left',
                },
            ];
        },

        updateTotal({ total }) {
            this.total = total;
        },

        async onDuplicatePromotion(referencePromotion) {
            // A reload that finishes meanwhile shows the rows again, but it must not start a second copy.
            if (this.isDuplicating) return;
            this.isDuplicating = true;

            try {
                const behavior = {
                    overwrites: {
                        name: `${referencePromotion.name} ${this.$t('global.default.copy')}`,
                        code: null,
                        useCodes: false,
                        useIndividualCodes: false,
                        individualCodePattern: '',
                        individualCodes: null,
                        active: false,
                    },
                };
                const clone = await this.promotionRepository.clone(referencePromotion.id, behavior, Shopware.Context.api);

                this.$nextTick(() => {
                    this.$router.push({
                        name: 'sw.promotion.v2.detail',
                        params: { id: clone.id },
                    });
                });

                this.createNotificationInfo({
                    message: this.$t('sw-promotion-v2.list.duplicatePromotionInfo'),
                });
            } catch (error) {
                throw new Error(error);
            } finally {
                this.isDuplicating = false;
            }
        },

        deleteDisabledTooltip(promotion) {
            return {
                showDelay: 300,
                message: this.$t('sw-promotion-v2.list.deleteDisabledToolTip'),
                disabled: promotion.orderCount === 0,
            };
        },
    },
};
