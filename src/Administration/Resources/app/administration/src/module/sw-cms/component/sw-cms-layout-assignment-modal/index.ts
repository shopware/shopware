/* eslint-disable @typescript-eslint/prefer-promise-reject-errors */
import EntityCollection from '@shopware-ag/meteor-admin-sdk/es/_internals/data/EntityCollection';
import difference from 'lodash-es/difference';
import template from './sw-cms-layout-assignment-modal.html.twig';
import './sw-cms-layout-assignment-modal.scss';

const { cloneDeep } = Shopware.Utils.object;
const { Criteria } = Shopware.Data;
const { CMS } = Shopware.Constants;

/**
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: [
        'repositoryFactory',
        'systemConfigApiService',
        'acl',
        'feature',
    ],

    emits: ['modal-close'],

    mixins: [Shopware.Mixin.getByName('notification')],

    props: {
        page: {
            type: Object as PropType<Entity<'cms_page'>>,
            required: true,
        },
    },

    data() {
        return {
            shopPageSalesChannelId: null as string | null,
            previousCategoryIds: [] as string[],
            previousLandingPages: [] as Entity<'landing_page'>[],
            previousLandingPageIds: [] as string[],
            showConfirmChangesModal: false,
            isLoading: false,
            isLoadingProducts: false,
            selectedShopPages: {} as Record<string, string[] | null>,
            previousShopPages: {} as Record<string, string[] | null>,
            confirmedCategories: false,
            confirmedShopPages: false,
            confirmedProducts: false,
            confirmedLandingPages: false,
            hasDeletedCategories: false,
            hasDeletedShopPages: false,
            hasDeletedProducts: false,
            hasDeletedLandingPages: false,
            hasCategoriesWithAssignedLayouts: false,
            hasProductsWithAssignedLayouts: false,
            hasLandingPagesWithAssignedLayouts: false,
            previousProducts: [] as Entity<'product'>[],
            previousProductIds: [] as string[],
            removedCategoryIds: [] as string[],
            categoryIndex: 1,
            isCategoriesLoading: false,
            activeTab: 'categories',
        };
    },

    computed: {
        systemConfigDomain() {
            return 'core.basicInformation';
        },

        layoutAssignmentTabs() {
            const tabs: Array<{
                label: string;
                name: string;
                disabled?: boolean;
            }> = [];

            if (this.page.type === CMS.PAGE_TYPES.SHOP || this.page.type === CMS.PAGE_TYPES.LANDING) {
                tabs.push({
                    label: this.$t('sw-cms.components.cmsLayoutAssignmentModal.tabCategories'),
                    name: 'categories',
                });
            }

            if (this.page.type === CMS.PAGE_TYPES.SHOP) {
                tabs.push({
                    label: this.$t('sw-cms.components.cmsLayoutAssignmentModal.tabShopPages'),
                    name: 'shop_pages',
                    disabled: !this.acl.can('system.system_config'),
                });
            }

            if (this.page.type === CMS.PAGE_TYPES.LANDING) {
                tabs.push({
                    label: this.$t('sw-cms.components.cmsLayoutAssignmentModal.tabLandingPages'),
                    name: 'landing_pages',
                });
            }

            return tabs;
        },

        shopPages() {
            return [
                {
                    label: this.$t('sw-cms.components.cmsLayoutAssignmentModal.shopPages.tosPage'),
                    value: 'core.basicInformation.tosPage',
                },
                {
                    label: this.$t('sw-cms.components.cmsLayoutAssignmentModal.shopPages.revocationPage'),
                    value: 'core.basicInformation.revocationPage',
                },
                {
                    label: this.$t('sw-cms.components.cmsLayoutAssignmentModal.shopPages.shippingPaymentInfoPage'),
                    value: 'core.basicInformation.shippingPaymentInfoPage',
                },
                {
                    label: this.$t('sw-cms.components.cmsLayoutAssignmentModal.shopPages.privacyPage'),
                    value: 'core.basicInformation.privacyPage',
                },
                {
                    label: this.$t('sw-cms.components.cmsLayoutAssignmentModal.shopPages.imprintPage'),
                    value: 'core.basicInformation.imprintPage',
                },
                {
                    label: this.$t('sw-cms.components.cmsLayoutAssignmentModal.shopPages.404Page'),
                    value: 'core.basicInformation.404Page',
                },
                {
                    label: this.$t('sw-cms.components.cmsLayoutAssignmentModal.shopPages.maintenancePage'),
                    value: 'core.basicInformation.maintenancePage',
                },
                {
                    label: this.$t('sw-cms.components.cmsLayoutAssignmentModal.shopPages.contactPage'),
                    value: 'core.basicInformation.contactPage',
                },
                {
                    label: this.$t('sw-cms.components.cmsLayoutAssignmentModal.shopPages.revocationRequestPage'),
                    value: 'core.basicInformation.revocationRequestPage',
                },
                {
                    label: this.$t('sw-cms.components.cmsLayoutAssignmentModal.shopPages.newsletterPage'),
                    value: 'core.basicInformation.newsletterPage',
                },
            ];
        },

        productColumns() {
            return [
                {
                    property: 'name',
                    label: this.$t('sw-cms.components.cmsLayoutAssignmentModal.products.columnNameLabel'),
                    dataIndex: 'name',
                    routerLink: 'sw.product.detail',
                    sortable: false,
                },
                {
                    property: 'manufacturer.name',
                    label: this.$t('sw-cms.components.cmsLayoutAssignmentModal.products.columnManufacturerLabel'),
                    routerLink: 'sw.manufacturer.detail',
                    sortable: false,
                },
            ];
        },

        productCriteria() {
            const productCriteria = new Criteria(1, 5);
            productCriteria.addAssociation('options.group').addAssociation('manufacturer');
            return productCriteria;
        },

        isProductDetailPage() {
            return this.page.type === CMS.PAGE_TYPES.PRODUCT_DETAIL;
        },

        /** @deprecated tag:v6.8.0 - Will be removed, use Shopware.Filter.getByName('asset') instead. */
        assetFilter() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                "sw-cms-layout-assignment-modal.assetFilter is deprecated. Use Shopware.Filter.getByName('asset') instead.",
            );

            return Shopware.Filter.getByName('asset');
        },

        categoryRepository() {
            return this.repositoryFactory.create('category');
        },

        productRepository() {
            return this.repositoryFactory.create('product');
        },

        isModalLoading() {
            return this.isLoading || this.isLoadingProducts;
        },

        allowedCategoryTypes() {
            return ['page'];
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.previousCategoryIds = [...this.page.getOrigin().categories!.getIds()];

            this.previousLandingPages = [...this.page.landingPages!];
            this.previousLandingPageIds = this.page.landingPages!.getIds();

            this.previousProducts = [...this.page.products!];
            this.previousProductIds = this.page.products!.getIds();

            void this.loadProductsWithInheritance();

            void this.loadSystemConfig();
        },

        async loadProductsWithInheritance() {
            const products = this.page.products;

            if (!products?.getIds().length) {
                return;
            }

            const hasMissingVariantNames = [...products].some(
                (product) => product.parentId && (!product.translated?.name || !product.variation?.length),
            );

            if (!hasMissingVariantNames) {
                return;
            }

            this.isLoadingProducts = true;

            const criteria = new Criteria(1, products.getIds().length);
            criteria.setIds(products.getIds());
            criteria.addAssociation('options.group');
            criteria.addAssociation('manufacturer');

            const context = {
                ...Shopware.Context.api,
                inheritance: true,
            };

            this.page.products = await this.productRepository
                .search(criteria, context)
                .finally(() => (this.isLoadingProducts = false));
        },

        onModalClose(saveAfterClose = false) {
            this.$emit('modal-close', saveAfterClose);
        },

        saveShopPages() {
            if (this.page.type !== CMS.PAGE_TYPES.SHOP || !this.acl.can('system.system_config')) {
                return Promise.resolve();
            }

            const shopPages: Record<string, Record<string, string | null>> = {};
            let deletions = 0;

            Object.keys(this.selectedShopPages).forEach((salesChannelId) => {
                shopPages[salesChannelId] = {};

                if (this.selectedShopPages[salesChannelId] === null) {
                    return;
                }

                this.selectedShopPages[salesChannelId].forEach((name) => {
                    shopPages[salesChannelId][name] = this.page.id;
                });
            });

            // Set deleted items to null for API request
            Object.keys(this.previousShopPages).forEach((salesChannelId) => {
                if (this.previousShopPages[salesChannelId] === null) {
                    return;
                }

                this.previousShopPages[salesChannelId].forEach((name) => {
                    if (shopPages[salesChannelId][name] === undefined) {
                        shopPages[salesChannelId][name] = null;
                        deletions += 1;
                    }
                });
            });

            if (!this.confirmedShopPages && deletions > 0) {
                this.hasDeletedShopPages = true;
                this.openConfirmChangesModal();
                return Promise.reject();
            }

            return this.systemConfigApiService.batchSave(shopPages).catch(() => {
                this.createNotificationError({
                    message: this.$t('sw-cms.components.cmsLayoutAssignmentModal.shopPagesSaveError'),
                });
            });
        },

        loadSystemConfig() {
            if (this.page.type !== CMS.PAGE_TYPES.SHOP || !this.acl.can('system.system_config')) {
                return false;
            }

            if (this.selectedShopPages.hasOwnProperty(this.shopPageSalesChannelId!)) {
                return false;
            }

            this.isLoading = true;

            return this.systemConfigApiService
                .getValues(this.systemConfigDomain, this.shopPageSalesChannelId as null)
                .then((values: { [key: string]: unknown }) => {
                    const pages: string[] = [];

                    Object.keys(values).forEach((key) => {
                        const found = this.shopPages.find((item) => {
                            return item.value === key;
                        });

                        if (found && values[key] === this.page.id) {
                            pages.push(key);
                        }
                    });

                    if (pages.length > 0) {
                        this.selectedShopPages[this.shopPageSalesChannelId!] = pages;
                    } else this.selectedShopPages[this.shopPageSalesChannelId!] = null;

                    // Only set the baseline of the loaded scope, changes in other scopes must still be saved
                    const loadedSalesChannelId = this.shopPageSalesChannelId as string;
                    this.previousShopPages[loadedSalesChannelId] = cloneDeep(this.selectedShopPages[loadedSalesChannelId]);
                })
                .catch(() => {
                    this.createNotificationError({
                        message: this.$t('sw-cms.components.cmsLayoutAssignmentModal.shopPagesLoadError'),
                    });
                })
                .finally(() => {
                    this.isLoading = false;
                });
        },

        validateCategories() {
            // Skip validation when user has confirmed changes
            if (this.confirmedCategories) {
                return Promise.resolve();
            }

            const currentCategoryIds = this.page.categories!.getIds();
            const categoryDiff = difference(currentCategoryIds, this.previousCategoryIds);

            if (
                this.previousCategoryIds.length > currentCategoryIds.length ||
                (this.previousCategoryIds.length === currentCategoryIds.length && categoryDiff.length)
            ) {
                this.hasDeletedCategories = true;
                this.openConfirmChangesModal();
                return Promise.reject();
            }

            // Search for categories which already have a different layout
            const foundCategoriesWithAssignedLayouts = this.page.categories!.find((category) => {
                return (
                    category.hasOwnProperty('cmsPageId') &&
                    category.cmsPageId !== null &&
                    category.cmsPageId !== this.page.id
                );
            });

            if (foundCategoriesWithAssignedLayouts) {
                this.hasCategoriesWithAssignedLayouts = true;
                this.openConfirmChangesModal();
                return Promise.reject();
            }

            return Promise.resolve();
        },

        validateLandingPages() {
            // Skip validation when user has confirmed changes
            if (this.confirmedLandingPages) {
                return Promise.resolve();
            }

            const currentLandingPageIds = this.page.landingPages!.getIds();
            const landingPageDiff = difference(currentLandingPageIds, this.previousLandingPageIds);

            if (
                this.previousLandingPageIds.length > currentLandingPageIds.length ||
                (this.previousLandingPageIds.length === currentLandingPageIds.length && landingPageDiff.length)
            ) {
                this.hasDeletedLandingPages = true;
                this.openConfirmChangesModal();
                return Promise.reject();
            }

            // Search for categories which already have a different layout
            const foundLandingPagesWithAssignedLayouts = this.page.landingPages!.find((landingPage) => {
                return (
                    landingPage.hasOwnProperty('cmsPageId') &&
                    landingPage.cmsPageId !== null &&
                    landingPage.cmsPageId !== this.page.id
                );
            });

            if (foundLandingPagesWithAssignedLayouts) {
                this.hasLandingPagesWithAssignedLayouts = true;
                this.openConfirmChangesModal();
                return Promise.reject();
            }

            return Promise.resolve();
        },

        validateProducts() {
            // Skip validation when user has confirmed changes
            if (this.confirmedProducts) {
                return Promise.resolve();
            }

            const currentProductIds = this.page.products!.getIds();
            const productDiff = difference(currentProductIds, this.previousProductIds);

            if (
                this.previousProductIds.length > currentProductIds.length ||
                (this.previousProductIds.length === currentProductIds.length && productDiff.length)
            ) {
                this.hasDeletedProducts = true;
                this.openConfirmChangesModal();
                return Promise.reject();
            }

            const foundProductsWithAssignedLayouts = this.page.products!.find((product) => {
                return (
                    product.hasOwnProperty('cmsPageId') && product.cmsPageId !== null && product.cmsPageId !== this.page.id
                );
            });

            if (foundProductsWithAssignedLayouts) {
                this.hasProductsWithAssignedLayouts = true;
                this.openConfirmChangesModal();
                return Promise.reject();
            }

            return Promise.resolve();
        },

        onConfirm() {
            this.isLoading = true;

            Promise.all([
                this.validateCategories(),
                this.saveShopPages(),
                this.validateProducts(),
                this.validateLandingPages(),
            ])
                .then(() => {
                    this.onModalClose(true);
                })
                .catch(() => {
                    this.isLoading = false;
                });
        },

        openConfirmChangesModal() {
            this.showConfirmChangesModal = true;
        },

        closeConfirmChangesModal() {
            this.showConfirmChangesModal = false;
        },

        async onDiscardChanges() {
            this.discardCategoryChanges();
            this.discardShopPageChanges();
            this.discardProductChanges();
            this.discardLandingPageChanges();

            this.closeConfirmChangesModal();

            // Wait until "confirm changes" modal is closed
            await this.$nextTick();

            this.onModalClose();
        },

        discardCategoryChanges() {
            this.page.categories = new EntityCollection(
                this.page.categories!.source,
                this.page.categories!.entity,
                Shopware.Context.api,
                null,
                [...this.page.getOrigin().categories!],
            );
            this.removedCategoryIds = [];
        },

        discardLandingPageChanges() {
            this.page.landingPages = new EntityCollection(
                this.page.landingPages!.source,
                this.page.landingPages!.entity,
                Shopware.Context.api,
                null,
                this.previousLandingPages ?? [],
            );
        },

        discardShopPageChanges() {
            if (this.page.type !== CMS.PAGE_TYPES.SHOP) {
                return;
            }

            this.selectedShopPages = this.previousShopPages;
        },

        discardProductChanges() {
            this.page.products = new EntityCollection(
                this.page.products!.source,
                this.page.products!.entity,
                Shopware.Context.api,
                null,
                this.previousProducts,
            );
        },

        onAbort() {
            this.discardCategoryChanges();
            this.discardShopPageChanges();
            this.discardProductChanges();
            this.discardLandingPageChanges();

            this.onModalClose();
        },

        onKeepEditing() {
            this.closeConfirmChangesModal();
        },

        async onConfirmChanges() {
            this.closeConfirmChangesModal();

            this.confirmedCategories = true;
            this.confirmedLandingPages = true;
            this.confirmedShopPages = true;
            this.confirmedProducts = true;

            // Wait until "confirm changes" modal is closed
            await this.$nextTick();

            this.onConfirm();
        },

        onInputSalesChannelSelect() {
            void this.loadSystemConfig();
        },

        onCategoryAdd(category: Entity<'category'>) {
            this.removedCategoryIds = this.removedCategoryIds.filter((id) => id !== category.id);
        },

        onCategoryRemove(category: Entity<'category'>) {
            if (!this.removedCategoryIds.includes(category.id)) {
                this.removedCategoryIds.push(category.id);
            }

            const originCategories = this.page.getOrigin().categories!;

            if (category.cmsPageId === this.page.id && !originCategories.has(category.id)) {
                originCategories.add(category);
            }

            const categories = this.page.categories!;
            const removedCategoryIds = new Set(this.removedCategoryIds);

            originCategories.forEach((item) => {
                if (!removedCategoryIds.has(item.id) && !categories.has(item.id)) {
                    categories.add(item);
                }
            });
            this.previousCategoryIds = [...originCategories.getIds()];
        },

        async onExtraCategories() {
            this.isCategoriesLoading = true;
            this.categoryIndex += 1;

            const criteria = new Criteria(this.categoryIndex, 25);

            criteria.addFilter(Criteria.equals('cmsPageId', this.page.id));

            const result = await this.categoryRepository.search(criteria);

            if (result?.length > 0) {
                const categories = this.page.categories!;
                const originCategories = this.page.getOrigin().categories!;

                result.forEach((category) => {
                    if (!this.removedCategoryIds.includes(category.id) && !categories.has(category.id)) {
                        categories.add(category);
                    }

                    if (!originCategories.has(category.id)) {
                        originCategories.add(category);
                    }
                });

                this.previousCategoryIds = [...originCategories.getIds()];
            }

            this.isCategoriesLoading = false;
        },
    },
});
