import template from './sw-media-quickinfo-usage.html.twig';
import './sw-media-quickinfo-usage.scss';
import { canReadMediaUsageArea, getUnreadableMediaUsageAreas } from '../../../helper/media-usage-areas';

const { Application } = Shopware;
const types = Shopware.Utils.types;
const { Criteria } = Shopware.Data;

/**
 * @sw-package discovery
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'repositoryFactory',
        'acl',
    ],

    props: {
        item: {
            required: true,
            type: Object,
            validator(value) {
                return value.getEntityName() === 'media';
            },
        },
        routerLinkTarget: {
            required: false,
            type: String,
            default: '',
        },
        /**
         * Renders the `sw-media-quickinfo-usage` component section and publishes the
         * `sw-media-quickinfo-usage__mediaId` dataset. Turn it off where the parent offers its own
         * extension point for the media, as `sw-media-modal-delete` does, so apps render only once.
         */
        showExtensionPoint: {
            required: false,
            type: Boolean,
            default: true,
        },
    },

    data() {
        return {
            products: [],
            categories: [],
            manufacturers: [],
            mailTemplates: [],
            documentBaseConfigs: [],
            avatarUsers: [],
            paymentMethods: [],
            shippingMethods: [],
            layouts: [],
            landingPages: [],
            isLoading: false,
            usageRequestId: 0,
        };
    },

    computed: {
        productRepository() {
            return this.repositoryFactory.create('product');
        },

        landingPageRepository() {
            return this.repositoryFactory.create('landing_page');
        },

        categoryRepository() {
            return this.repositoryFactory.create('category');
        },

        cmsPageRepository() {
            return this.repositoryFactory.create('cms_page');
        },

        moduleFactory() {
            return Application.getContainer('factory').module;
        },

        slotConfigCriteria() {
            const criteria = new Criteria();

            criteria.setLimit(5);
            criteria.addFilter(Criteria.contains('slotConfig.*.media.value', this.item.id));
            criteria.addFields('name');

            return criteria;
        },

        productUsageCriteria() {
            const criteria = new Criteria(1, 10);
            criteria.addFilter(
                Criteria.multi('OR', [
                    Criteria.contains('slotConfig.*.media.value', this.item.id),
                    Criteria.equals('documents.translations.mediaId', this.item.id),
                ]),
            );
            criteria.addFields('name');
            criteria.addSorting(Criteria.sort('createdAt', 'DESC'));

            return criteria;
        },

        cmsPageBlockConfigCriteria() {
            const criteria = new Criteria();

            criteria.setLimit(5);
            criteria.addFilter(Criteria.equals('sections.blocks.slots.config.media.value', this.item.id));
            criteria.addFields('name');

            return criteria;
        },

        getUsages() {
            const usages = [];
            this.products.forEach(({ product }) => {
                usages.push(this.getProductUsage(product));
            });

            this.categories.forEach((category) => {
                usages.push(this.getCategoryUsage(category));
            });

            this.manufacturers.forEach((manufacturer) => {
                usages.push(this.getManufacturerUsage(manufacturer));
            });

            this.mailTemplates.forEach(({ mailTemplate }) => {
                if (!usages.some((usage) => usage.link.id === mailTemplate.id)) {
                    usages.push(this.getMailTemplateUsage(mailTemplate));
                }
            });

            this.documentBaseConfigs.forEach((documentBaseConfig) => {
                usages.push(this.getDocumentBaseConfigUsage(documentBaseConfig));
            });

            this.paymentMethods.forEach((paymentMethod) => {
                usages.push(this.getPaymentMethodUsage(paymentMethod));
            });

            this.shippingMethods.forEach((shippingMethod) => {
                usages.push(this.getShippingMethodUsage(shippingMethod));
            });

            this.layouts.forEach((layout) => {
                usages.push(this.getLayoutUsage(layout));
            });

            if (!types.isEmpty(this.avatarUsers)) {
                this.avatarUsers.forEach((avatarUser) => {
                    usages.push(this.getAvatarUserUsage(avatarUser));
                });
            }

            this.landingPages.forEach((landingPage) => {
                usages.push(this.getLandingPageUsage(landingPage));
            });

            return usages;
        },

        emptyStateText() {
            return this.uncheckedAreaLabels.length > 0
                ? this.$t('sw-media.sidebar.usage.labelMediaNotUsedInReadableAreas')
                : this.$t('sw-media.sidebar.usage.labelMediaNotUsed');
        },

        uncheckedAreaLabels() {
            return getUnreadableMediaUsageAreas(this.acl).map((area) => area.label);
        },

        isNotUsed() {
            return this.getUsages.length === 0;
        },

        mediaId() {
            return this.item.id;
        },
    },

    watch: {
        item() {
            return this.createdComponent();
        },
    },

    created() {
        if (this.showExtensionPoint) {
            Shopware.ExtensionAPI.publishData({
                id: 'sw-media-quickinfo-usage__mediaId',
                path: 'mediaId',
                scope: this,
            });
        }

        return this.createdComponent();
    },

    methods: {
        async createdComponent() {
            this.loadProductAssociations();
            this.loadCategoryAssociations();
            this.loadManufacturerAssociations();
            this.loadMailTemplateAssociations();
            this.loadDocumentBaseConfigAssociations();
            this.loadAvatarUserAssociations();
            this.loadPaymentMethodAssociations();
            this.loadShippingMethodAssociations();
            this.loadLayoutAssociations();
            await this.loadSlotConfigAssociations();
        },

        async loadSlotConfigAssociations() {
            this.usageRequestId += 1;
            const requestId = this.usageRequestId;
            this.isLoading = true;

            const canRead = (key) => canReadMediaUsageArea(this.acl, key);
            const emptyResult = Promise.resolve([]);

            try {
                const [
                    foundInProducts,
                    foundInLandingPages,
                    foundInCategories,
                    foundInCmsPages,
                ] = await Promise.all([
                    canRead('products') ? this.productRepository.search(this.productUsageCriteria) : emptyResult,
                    canRead('landingPages') ? this.landingPageRepository.search(this.slotConfigCriteria) : emptyResult,
                    canRead('categories') ? this.categoryRepository.search(this.slotConfigCriteria) : emptyResult,
                    canRead('layouts') ? this.cmsPageRepository.search(this.cmsPageBlockConfigCriteria) : emptyResult,
                ]);

                if (requestId !== this.usageRequestId) {
                    return;
                }

                foundInProducts.forEach((foundInProduct) => {
                    if (
                        this.products &&
                        !this.products.some((productMedia) => productMedia.product.id === foundInProduct.id)
                    ) {
                        this.products.push({ product: foundInProduct });
                    }
                });

                this.landingPages = foundInLandingPages;

                foundInCategories.forEach((foundInCategory) => {
                    if (this.categories && !this.categories.some((category) => category.id === foundInCategory.id)) {
                        this.categories.push(foundInCategory);
                    }
                });

                foundInCmsPages.forEach((foundInCmsPage) => {
                    if (this.layouts && !this.layouts.some((layout) => layout.id === foundInCmsPage.id)) {
                        this.layouts.push(foundInCmsPage);
                    }
                });
            } finally {
                if (requestId === this.usageRequestId) {
                    this.isLoading = false;
                }
            }
        },

        loadProductAssociations() {
            this.products = [...(this.item.productMedia ?? [])];
        },

        loadCategoryAssociations() {
            this.categories = [...(this.item.categories ?? [])];
        },

        loadManufacturerAssociations() {
            this.manufacturers = this.item.productManufacturers ?? [];
        },

        loadMailTemplateAssociations() {
            this.mailTemplates = this.item.mailTemplateMedia ?? [];
        },

        loadDocumentBaseConfigAssociations() {
            this.documentBaseConfigs = this.item.documentBaseConfigs ?? [];
        },

        loadAvatarUserAssociations() {
            this.avatarUsers = this.item.avatarUsers ?? [];
        },

        loadPaymentMethodAssociations() {
            this.paymentMethods = this.item.paymentMethods ?? [];
        },

        loadShippingMethodAssociations() {
            this.shippingMethods = this.item.shippingMethods ?? [];
        },

        loadLayoutAssociations() {
            this.layouts = [];
            (this.item.cmsBlocks ?? []).forEach((layout) => {
                if (!this.isExistedCmsMedia(layout.section.pageId)) {
                    this.layouts.push({
                        id: layout.section.pageId,
                        name: layout.section.page.translated.name,
                    });
                }
            });

            (this.item.cmsSections ?? []).forEach((layout) => {
                if (!this.isExistedCmsMedia(layout.pageId)) {
                    this.layouts.push({
                        id: layout.pageId,
                        name: layout.page.translated.name,
                    });
                }
            });

            (this.item.cmsPages ?? []).forEach((layout) => {
                if (!this.isExistedCmsMedia(layout.id)) {
                    this.layouts.push({
                        id: layout.id,
                        name: layout.translated.name,
                    });
                }
            });
        },

        isExistedCmsMedia(id) {
            return this.layouts.some((layout) => {
                return layout.id === id;
            });
        },

        getProductUsage(product) {
            return {
                name: product.translated.name,
                tooltip: this.$t('sw-media.sidebar.usage.tooltipFoundInProducts'),
                link: {
                    name: 'sw.product.detail',
                    id: product.id,
                },
                icon: this.getIconForModule('sw-product'),
            };
        },

        getCategoryUsage(category) {
            return {
                name: category.translated.name,
                tooltip: this.$t('sw-media.sidebar.usage.tooltipFoundInCategories'),
                link: {
                    name: 'sw.category.detail',
                    id: category.id,
                },
                icon: this.getIconForModule('sw-category'),
            };
        },

        getManufacturerUsage(manufacturer) {
            return {
                name: manufacturer.translated.name,
                tooltip: this.$t('sw-media.sidebar.usage.tooltipFoundInManufacturers'),
                link: {
                    name: 'sw.manufacturer.detail',
                    id: manufacturer.id,
                },
                icon: this.getIconForModule('sw-manufacturer'),
            };
        },

        getMailTemplateUsage(mailTemplate) {
            return {
                name: mailTemplate.translated.description,
                tooltip: this.$t('sw-media.sidebar.usage.tooltipFoundInMailTemplate'),
                link: {
                    name: 'sw.mail.template.detail',
                    id: mailTemplate.id,
                },
                icon: this.getIconForModule('sw-mail-template'),
            };
        },

        getDocumentBaseConfigUsage(document) {
            return {
                name: document.name,
                tooltip: this.$t('sw-media.sidebar.usage.tooltipFoundInDocument'),
                link: {
                    name: 'sw.settings.document.detail',
                    id: document.id,
                },
                icon: this.getIconForModule('sw-settings-document'),
            };
        },

        getAvatarUserUsage(user) {
            return {
                name: user.username,
                tooltip: this.$t('sw-media.sidebar.usage.tooltipFoundInUser'),
                link: {
                    name: 'sw.users.permissions.user.detail',
                    id: user.id,
                },
                icon: this.getIconForModule('sw-users-permissions'),
            };
        },

        getPaymentMethodUsage(paymentMethod) {
            return {
                name: paymentMethod.translated.distinguishableName,
                tooltip: this.$t('sw-media.sidebar.usage.tooltipFoundInPayment'),
                link: {
                    name: 'sw.settings.payment.detail',
                    id: paymentMethod.id,
                },
                icon: this.getIconForModule('sw-settings-payment'),
            };
        },

        getShippingMethodUsage(shippingMethod) {
            return {
                name: shippingMethod.translated.name,
                tooltip: this.$t('sw-media.sidebar.usage.tooltipFoundShipping'),
                link: {
                    name: 'sw.settings.shipping.detail',
                    id: shippingMethod.id,
                },
                icon: this.getIconForModule('sw-settings-shipping'),
            };
        },

        getLayoutUsage(layout) {
            return {
                name: layout.name,
                tooltip: this.$t('sw-media.sidebar.usage.tooltipFoundLayout'),
                link: {
                    name: 'sw.cms.detail',
                    id: layout.id,
                },
                icon: this.getIconForModule('sw-cms'),
            };
        },

        getLandingPageUsage(landingPage) {
            return {
                name: landingPage.translated.name,
                tooltip: this.$t('sw-media.sidebar.usage.tooltipFoundInLandingPages'),
                link: {
                    name: 'sw.category.landingPageDetail',
                    id: landingPage.id,
                },
                icon: this.getIconForModule('sw-category'),
            };
        },

        getIconForModule(name) {
            const module = this.moduleFactory.getModuleRegistry().get(name);
            return {
                name: module.manifest.icon,
            };
        },
    },
};
