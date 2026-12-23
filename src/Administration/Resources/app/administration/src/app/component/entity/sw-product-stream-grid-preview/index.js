/**
 * @sw-package inventory
 */

import template from './sw-product-stream-grid-preview.html.twig';
import './sw-product-stream-grid-preview.scss';

const { Context, Defaults } = Shopware;
const { Criteria } = Shopware.Data;

/**
 * @private
 */
export default {
    template,

    inject: ['repositoryFactory', 'productStreamPreviewService'],

    emits: ['selection-change', 'sales-channel-change'],

    props: {
        /**
         * The apiFilter of a loaded product stream
         */
        filters: {
            required: true,
        },
        columns: {
            required: false,
            type: Array,
            default() {
                return [];
            },
        },
        criteria: {
            required: false,
            type: Object,
            default() {
                return new Criteria(1, 10);
            },
        },
        showSelection: {
            required: false,
            type: Boolean,
            default: false,
        },
        /**
         * Whether matching variants are grouped, mirroring the product stream's "display as group" setting.
         */
        displayAsGroup: {
            required: false,
            type: Boolean,
            default: true,
        },
        /**
         * Ids of the category and its parents. Preselects a sales channel that uses one of them as main navigation.
         */
        categoryIds: {
            required: false,
            type: Array,
            default() {
                return [];
            },
        },
        /**
         * The sales channel to start with. Without it, a matching one is preselected.
         */
        salesChannelId: {
            required: false,
            type: String,
            default: null,
        },
    },

    data() {
        return {
            products: [],
            selectedSalesChannel: this.salesChannelId,
            systemCurrency: null,
            searchTerm: '',
            page: 1,
            total: 0,
            limit: 10,
            isLoading: false,
        };
    },

    computed: {
        productRepository() {
            return this.repositoryFactory.create('product');
        },

        salesChannelRepository() {
            return this.repositoryFactory.create('sales_channel');
        },

        salesChannelCriteria() {
            return new Criteria(1, 100)
                .addFilter(Criteria.not('OR', [Criteria.equals('typeId', Defaults.productComparisonTypeId)]))
                .addSorting(Criteria.sort('name', 'ASC'));
        },

        defaultColumns() {
            return [
                {
                    property: 'name',
                    label: this.$t('sw-product-stream.filter.values.product'),
                    type: 'text',
                    routerLink: 'sw.product.detail',
                },
                {
                    property: 'manufacturer.name',
                    label: this.$t('sw-product-stream.filter.values.manufacturer'),
                },
                {
                    property: 'active',
                    label: this.$t('sw-product-stream.filter.values.active'),
                    align: 'center',
                    type: 'bool',
                },
                {
                    property: 'price',
                    label: this.$t('sw-product-stream.filter.values.price'),
                },
                {
                    property: 'stock',
                    label: this.$t('sw-product-stream.filter.values.stock'),
                    align: 'right',
                },
            ];
        },

        productColumns() {
            if (this.columns.length) {
                return this.columns;
            }

            return this.defaultColumns;
        },

        emptyStateMessage() {
            if (!this.filters) {
                return this.$t('global.entity-components.productStreamPreview.emptyMessageNoStream');
            }

            if (this.searchTerm.length) {
                return this.$t('global.entity-components.productStreamPreview.emptyMessageNoSearchResults', {
                    term: this.searchTerm,
                });
            }

            return this.$t('global.entity-components.productStreamPreview.emptyMessageNoProducts');
        },

        assetFilter() {
            return Shopware.Filter.getByName('asset');
        },

        currencyFilter() {
            return Shopware.Filter.getByName('currency');
        },
    },

    watch: {
        async filters(filtersValue) {
            if (!filtersValue) {
                this.total = 0;
                this.selectedSalesChannel = null;
                this.$emit('sales-channel-change', null);
                return;
            }

            this.isLoading = true;
            this.systemCurrency = await this.loadSystemDefaultCurrency();
            this.loadProducts();
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        onSearchTermChange(searchTerm) {
            this.searchTerm = searchTerm;
            this.page = 1;
            this.loadProducts();
        },
        async createdComponent() {
            if (!this.filters) {
                return;
            }

            this.isLoading = true;
            this.systemCurrency = await this.loadSystemDefaultCurrency();
            this.loadProducts();
        },

        loadSystemDefaultCurrency() {
            return this.repositoryFactory
                .create('currency')
                .get(Shopware.Context.app.systemCurrencyId, Shopware.Context.api, {
                    cacheKey: [
                        'shared-data',
                        'system-currency',
                        Shopware.Context.app.systemCurrencyId,
                        Shopware.Context.api.languageId ?? 'default',
                    ],
                    ttl: 5 * 60 * 1000,
                });
        },

        async preselectSalesChannel() {
            const criteria = new Criteria(1, 100)
                .addFilter(Criteria.not('OR', [Criteria.equals('typeId', Defaults.productComparisonTypeId)]))
                .addSorting(Criteria.sort('createdAt', 'ASC'));
            const salesChannels = await this.salesChannelRepository.search(criteria);
            const categorySalesChannels = salesChannels.filter(({ navigationCategoryId }) => {
                return this.categoryIds.includes(navigationCategoryId);
            });
            const candidates = categorySalesChannels.length ? categorySalesChannels : salesChannels;

            // Products are often visible in the storefront only, a headless sales channel would show an empty preview
            const salesChannel =
                candidates.find(({ typeId }) => typeId === Defaults.storefrontSalesChannelTypeId) ?? candidates.at(0);

            this.selectedSalesChannel = salesChannel?.id ?? null;
        },

        onSalesChannelChange() {
            this.$emit('sales-channel-change', this.selectedSalesChannel);
            this.page = 1;
            this.isLoading = true;
            this.loadProducts();
        },

        async loadProducts() {
            if (!this.selectedSalesChannel) {
                await this.preselectSalesChannel();
            }

            this.criteria.term = this.searchTerm || null;
            this.criteria.filters = [...this.filters];
            this.criteria.limit = this.limit;
            this.criteria.setPage(this.page);
            this.criteria.addAssociation('manufacturer');
            this.criteria.addAssociation('options.group');

            const result = await this.productStreamPreviewService.preview(
                this.selectedSalesChannel,
                this.criteria,
                [],
                {
                    'sw-currency-id': Context.app.systemCurrencyId,
                    'sw-inheritance': true,
                },
                this.displayAsGroup,
            );

            this.products = Object.values(result.elements);
            this.total = result.total;
            this.isLoading = false;
        },

        onPageChange({ page = 1, limit = 25 }) {
            this.page = page;
            this.limit = limit;
            this.isLoading = true;

            this.loadProducts();
        },

        getPriceForDefaultCurrency(product) {
            const price = product.price.find((productPrice) => {
                return productPrice.currencyId === this.systemCurrency.id;
            });

            return price ? price.gross : '-';
        },

        onSelectionChange(products) {
            this.$emit('selection-change', products);
        },
    },
};
