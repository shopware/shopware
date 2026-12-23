import template from './sw-category-detail-products.html.twig';
import './sw-category-detail-products.scss';

const { Criteria } = Shopware.Data;
const { mapPropertyErrors } = Shopware.Component.getComponentHelper();
const ShopwareError = Shopware.Classes.ShopwareError;

/**
 * @sw-package discovery
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: ['repositoryFactory', 'acl'],

    mixins: ['placeholder'],

    props: {
        isLoading: {
            type: Boolean,
            required: true,
        },
    },

    data() {
        return {
            productStreamFilter: null,
            productStreamInvalid: false,
            manualAssignedProductsCount: 0,
            parentProducts: [],
        };
    },

    computed: {
        category() {
            return Shopware.Store.get('swCategoryDetail').category;
        },

        categoryIds() {
            const parentIds = this.category.path?.split('|').filter(Boolean) ?? [];

            return [...parentIds, this.category.id];
        },

        previewSalesChannelId() {
            const { previewSalesChannel } = Shopware.Store.get('swCategoryDetail');

            return previewSalesChannel?.categoryId === this.category.id ? previewSalesChannel?.id : null;
        },

        productStreamRepository() {
            return this.repositoryFactory.create('product_stream');
        },

        productRepository() {
            return this.repositoryFactory.create('product');
        },

        productColumns() {
            return [
                {
                    property: 'name',
                    label: this.$t('sw-category.base.products.columnNameLabel'),
                    dataIndex: 'name',
                    routerLink: 'sw.product.detail',
                    sortable: false,
                },
                {
                    property: 'manufacturer.name',
                    label: this.$t('sw-category.base.products.columnManufacturerLabel'),
                    routerLink: 'sw.manufacturer.detail',
                    sortable: false,
                },
            ];
        },

        manufacturerColumn() {
            return 'column-manufacturer.name';
        },

        nameColumn() {
            return 'column-name';
        },

        productCriteria() {
            return new Criteria(1, 10).addAssociation('options.group').addAssociation('manufacturer');
        },

        productStreamCriteria() {
            const criteria = new Criteria();
            criteria.addFilter(Criteria.equals('internal', false));
            return criteria;
        },

        productStreamInvalidError() {
            if (this.productStreamInvalid) {
                return new ShopwareError({
                    code: 'PRODUCT_STREAM_INVALID',
                    detail: this.$t('sw-category.base.products.dynamicProductGroupInvalidMessage'),
                });
            }
            return null;
        },

        ...mapPropertyErrors('category', ['productStreamId', 'productAssignmentType']),

        productAssignmentTypes() {
            return [
                {
                    value: 'product',
                    label: this.$t('sw-category.base.products.productAssignmentTypeManualLabel'),
                },
                {
                    value: 'product_stream',
                    label: this.$t('sw-category.base.products.productAssignmentTypeStreamLabel'),
                },
            ];
        },

        dynamicProductGroupHelpText() {
            const link = {
                name: 'sw.product.stream.index',
            };

            const helpText = this.$t(
                'sw-category.base.products.dynamicProductGroupHelpText.label',
                {
                    link: `<sw-internal-link
                           :router-link=${JSON.stringify(link)}
                           :inline="true">
                           ${this.$t('sw-category.base.products.dynamicProductGroupHelpText.linkText')}
                       </sw-internal-link>`,
                },
                0,
            );

            try {
                new URL(this.$t('sw-category.base.products.dynamicProductGroupHelpText.videoUrl'));
            } catch {
                return helpText;
            }

            return `${helpText}
                    <br>
                    <sw-external-link
                        href="${this.$t('sw-category.base.products.dynamicProductGroupHelpText.videoUrl')}">
                        ${this.$t('sw-category.base.products.dynamicProductGroupHelpText.videoLink')}
                    </sw-external-link>`;
        },

        assetFilter() {
            return Shopware.Filter.getByName('asset');
        },
    },

    watch: {
        'category.productStreamId'(id) {
            if (!id) {
                this.productStreamFilter = null;
                return;
            }
            this.loadProductStreamPreview();
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            if (!this.category.productStreamId) {
                return;
            }
            this.loadProductStreamPreview();
        },

        loadProductStreamPreview() {
            this.productStreamRepository
                .get(this.category.productStreamId)
                .then((response) => {
                    this.productStreamFilter = response.apiFilter;
                    this.productStreamInvalid = response.invalid;
                })
                .catch(() => {
                    this.productStreamFilter = null;
                    this.productStreamInvalid = true;
                });
        },

        onPaginateManualProductAssignment(assignment) {
            this.getParentProducts(assignment);

            this.manualAssignedProductsCount = assignment.total;
        },

        getParentProducts(products) {
            const parentIds = products.map((product) => product.parentId).filter((id) => id !== null);

            if (parentIds.length > 0) {
                const criteria = new Criteria(1, parentIds.length)
                    .addAssociation('manufacturer')
                    .addFilter(Criteria.equalsAny('id', parentIds));

                this.productRepository.search(criteria).then((parentProducts) => {
                    this.parentProducts = parentProducts;
                });
            }
        },

        getItemName(product) {
            const name = product.name ? product.name : product.translated.name;
            if (name) {
                return name;
            }

            const parent = this.parentProducts.find((parentProduct) => {
                return parentProduct.id === product.parentId;
            });

            if (parent) {
                return parent.name ? parent.name : product.translated.name;
            }

            return null;
        },

        getManufacturer(product) {
            if (product.manufacturerId) {
                return product.manufacturer;
            }

            const parent = this.parentProducts.find((parentProduct) => {
                return parentProduct.id === product.parentId;
            });

            if (parent && parent.manufacturerId) {
                return parent.manufacturer;
            }

            return null;
        },

        onPreviewSalesChannelChange(id) {
            Shopware.Store.get('swCategoryDetail').previewSalesChannel = { categoryId: this.category.id, id };
        },

        onUpdateProductAssignmentType(value) {
            if (value === 'product') {
                this.category.productStreamId = null;
            }
        },
    },
};
