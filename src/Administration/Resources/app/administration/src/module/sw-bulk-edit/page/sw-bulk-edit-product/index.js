import template from './sw-bulk-edit-product.html.twig';
import './sw-bulk-edit-product.scss';
import '../../../sw-product/page/sw-product-detail/store';

const { Context } = Shopware;
const { Criteria, EntityCollection } = Shopware.Data;
const { types } = Shopware.Utils;
const { chunk } = Shopware.Utils.array;
const { cloneDeep } = Shopware.Utils.object;
const { convert } = Shopware.Utils.unitConversion;

/**
 * @sw-package inventory
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'feature',
        'bulkEditApiFactory',
        'repositoryFactory',
        'customFieldDataProviderService',
    ],

    data() {
        return {
            isLoading: false,
            isLoadedData: false,
            isSaveSuccessful: false,
            displayAdvancePricesModal: false,
            /**
             * @deprecated tag:v6.8.0 - will be removed without replacement
             */
            isDisabledListPrice: true,
            /**
             * @deprecated tag:v6.8.0 - will be removed without replacement
             */
            isDisabledRegulationPrice: true,
            bulkEditProduct: {},
            bulkEditSelected: [],
            taxRate: {},
            currency: {},
            customFieldSets: [],
            processStatus: '',
            rules: [],
            parentProductFrozen: null,
            isComponentMounted: true,
            lengthUnit: 'mm',
            weightUnit: 'kg',
            preferenceUnits: null,
            /** @private */
            productsWithDocumentsCount: null,
            /** @private */
            hasVariantDocumentCopies: false,
            /** @private */
            applyDocumentsToVariantCopies: true,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    computed: {
        product() {
            return Shopware.Store.get('swProductDetail').product;
        },

        parentProduct() {
            return Shopware.Store.get('swProductDetail').parentProduct;
        },

        taxes() {
            return Shopware.Store.get('swProductDetail').taxes;
        },

        defaultCurrency() {
            return Shopware.Store.get('swProductDetail').defaultCurrency;
        },

        defaultPrice() {
            return Shopware.Store.get('swProductDetail').defaultPrice;
        },

        selectedIds() {
            return Shopware.Store.get('swBulkEdit').selectedIds;
        },

        /** @private */
        currentLocale() {
            return Shopware.Store.get('session').currentLocale;
        },

        /** @private */
        taxRateFormatter() {
            return new Intl.NumberFormat(this.currentLocale, {
                style: 'percent',
                maximumFractionDigits: 3,
            });
        },

        // @deprecated tag:v6.8.0 - Use customFieldDataProviderService instead.
        customFieldSetRepository() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-bulk-edit-product.customFieldSetRepository is deprecated. Use customFieldDataProviderService instead.',
            );

            return this.repositoryFactory.create('custom_field_set');
        },

        currencyRepository() {
            return this.repositoryFactory.create('currency');
        },

        taxRepository() {
            return this.repositoryFactory.create('tax');
        },

        productRepository() {
            return this.repositoryFactory.create('product');
        },

        hasSelectedChanges() {
            return Object.values(this.bulkEditProduct).some((field) => field.isChanged) || this.bulkEditSelected.length > 0;
        },

        // @deprecated tag:v6.8.0 - Use customFieldDataProviderService instead.
        customFieldSetCriteria() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-bulk-edit-product.customFieldSetCriteria is deprecated. Use customFieldDataProviderService instead.',
            );

            const criteria = new Criteria(1, null);

            criteria.addFilter(Criteria.equals('relations.entityName', 'product'));

            return criteria;
        },

        taxCriteria() {
            const criteria = new Criteria(1, 500);
            criteria.addSorting(Criteria.sort('position'));

            return criteria;
        },

        productCriteria() {
            const criteria = new Criteria(1, 25);

            criteria.getAssociation('media').addSorting(Criteria.sort('position', 'ASC'));

            criteria.getAssociation('documents').addSorting(Criteria.sort('position', 'ASC'));
            criteria.addAssociation('documents.translations.media');

            criteria.getAssociation('properties').addSorting(Criteria.sort('name', 'ASC', true));

            criteria
                .getAssociation('prices')
                .addSorting(Criteria.sort('quantityStart', 'ASC', true))
                .addAssociation('rule');

            criteria.getAssociation('tags').addSorting(Criteria.sort('name', 'ASC'));

            criteria.getAssociation('seoUrls').addFilter(Criteria.equals('isCanonical', true));

            criteria
                .getAssociation('crossSellings')
                .addSorting(Criteria.sort('position', 'ASC'))
                .getAssociation('assignedProducts')
                .addSorting(Criteria.sort('position', 'ASC'))
                .addAssociation('product')
                .getAssociation('product')
                .addAssociation('options.group');

            criteria
                .addAssociation('cover')
                .addAssociation('categories')
                .addAssociation('visibilities.salesChannel')
                .addAssociation('options')
                .addAssociation('configuratorSettings.option')
                .addAssociation('unit')
                .addAssociation('productReviews')
                .addAssociation('seoUrls')
                .addAssociation('mainCategories')
                .addAssociation('options.group')
                .addAssociation('customFieldSets')
                .addAssociation('featureSet')
                .addAssociation('cmsPage')
                .addAssociation('featureSet');

            criteria.getAssociation('manufacturer').addAssociation('media');

            return criteria;
        },

        isChild() {
            return this.$route.params.parentId !== 'null';
        },

        restrictedFields() {
            let restrictedFields = [];
            const includesDigital = this.$route.params.includesDigital;

            if (includesDigital === '1' || includesDigital === '2') {
                restrictedFields = [
                    'isCloseout',
                    'restockTime',
                    'shippingFree',
                ];
            }
            if (includesDigital === '1') {
                restrictedFields.push('stock');
            }

            return restrictedFields;
        },

        generalFormFields() {
            return [
                {
                    name: 'description',
                    type: 'html',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'sw-bulk-edit-product-description',
                        changeLabel: this.$t('sw-bulk-edit.product.generalInformation.description.changeLabel'),
                        disabled: this.bulkEditProduct?.description?.isInherited,
                    },
                },
                {
                    name: 'manufacturerId',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'sw-entity-single-select',
                        entity: 'product_manufacturer',
                        changeLabel: this.$t('sw-bulk-edit.product.generalInformation.manufacturer.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.generalInformation.manufacturer.placeholderManufacturer'),
                        disabled: this.bulkEditProduct?.manufacturerId?.isInherited,
                    },
                },
                {
                    name: 'active',
                    type: 'bool',
                    canInherit: this.isChild,
                    config: {
                        type: 'switch',
                        label: this.$t('sw-bulk-edit.product.generalInformation.active.switchLabel'),
                        changeLabel: this.$t('sw-bulk-edit.product.generalInformation.active.changeLabel'),
                        disabled: this.bulkEditProduct?.active?.isInherited,
                    },
                },
                {
                    name: 'markAsTopseller',
                    type: 'bool',
                    canInherit: this.isChild,
                    config: {
                        type: 'switch',
                        label: this.$t('sw-bulk-edit.product.generalInformation.productPromotion.switchLabel'),
                        changeLabel: this.$t('sw-bulk-edit.product.generalInformation.productPromotion.changeLabel'),
                        disabled: this.bulkEditProduct?.markAsTopseller?.isInherited,
                    },
                },
            ];
        },

        pricesFormFields() {
            const fields = [
                {
                    name: 'taxId',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'sw-entity-single-select',
                        entity: 'tax',
                        changeLabel: this.$t('sw-bulk-edit.product.prices.taxRate.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.prices.taxRate.placeholderTax'),
                        // @deprecated tag:v6.8.0 - Remove the condition; the label always contains the tax rate.
                        labelCallback: this.feature.isActive('V6_8_0_0') ? this.getTaxLabel : undefined,
                        disabled: this.bulkEditProduct?.taxId?.isInherited,
                    },
                },
                {
                    name: 'price',
                    config: {
                        componentName: 'sw-price-field',
                        price: this.product?.price,
                        taxRate: this.taxRate,
                        currency: this.currency,
                        changeLabel: this.isChild
                            ? this.$t('sw-bulk-edit.product.prices.price.label')
                            : this.$t('sw-bulk-edit.product.prices.price.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.prices.price.placeholderPrice'),
                        disabled: this.isChild ? this.bulkEditProduct?.isPriceInherited?.isInherited : false,
                    },
                },
                {
                    name: 'listPrice',
                    config: {
                        componentName: 'sw-price-field',
                        price: this.product?.listPrice,
                        taxRate: this.taxRate,
                        currency: this.currency,
                        changeLabel: this.isChild
                            ? this.$t('sw-bulk-edit.product.prices.listPrice.label')
                            : this.$t('sw-bulk-edit.product.prices.listPrice.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.prices.listPrice.placeholderListPrice'),
                        disabled: this.isChild ? this.bulkEditProduct?.isPriceInherited?.isInherited : false,
                    },
                },
                {
                    name: 'regulationPrice',
                    config: {
                        componentName: 'sw-price-field',
                        price: this.product?.regulationPrice,
                        taxRate: this.taxRate,
                        currency: this.currency,
                        changeLabel: this.isChild
                            ? this.$t('sw-bulk-edit.product.prices.regulationPrice.label')
                            : this.$t('sw-bulk-edit.product.prices.regulationPrice.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.prices.regulationPrice.placeholderRegulationPrice'),
                        disabled: this.isChild ? this.bulkEditProduct?.isPriceInherited?.isInherited : false,
                    },
                },
            ];

            // @deprecated tag:v6.8.0 - Remove the condition; the purchase price is always the last price field.
            fields.splice(this.feature.isActive('V6_8_0_0') ? fields.length : 2, 0, {
                name: 'purchasePrices',
                config: {
                    componentName: 'sw-price-field',
                    price: this.product?.purchasePrices,
                    taxRate: this.taxRate,
                    currency: this.currency,
                    changeLabel: this.isChild
                        ? this.$t('sw-bulk-edit.product.prices.purchasePrices.label')
                        : this.$t('sw-bulk-edit.product.prices.purchasePrices.changeLabel'),
                    placeholder: this.$t('sw-bulk-edit.product.prices.purchasePrices.placeholderPurchasePrices'),
                    disabled: this.isChild ? this.bulkEditProduct?.isPriceInherited?.isInherited : false,
                },
            });

            if (this.isChild) {
                const isPriceInherited = {
                    name: 'isPriceInherited',
                    canInherit: this.isChild,
                    config: {
                        componentName: '',
                        changeLabel: this.$t('sw-bulk-edit.product.prices.isPriceInherited.changeLabel'),
                    },
                };
                fields.splice(1, 0, isPriceInherited);
            }

            return fields;
        },

        advancedPricesFormFields() {
            return [
                {
                    name: 'prices',
                    canInherit: this.isChild,
                    config: {
                        allowOverwrite: true,
                        allowClear: true,
                        allowAdd: true,
                        allowRemove: true,
                        changeLabel: this.$t('sw-bulk-edit.product.advancedPrices.changeLabel'),
                    },
                },
            ];
        },

        propertyFormFields() {
            return [
                {
                    name: 'properties',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'sw-product-properties',
                        allowOverwrite: true,
                        allowClear: true,
                        allowAdd: true,
                        allowRemove: true,
                        changeLabel: this.$t('sw-bulk-edit.product.property.changeLabel'),
                        emptyStateTitle: this.$t('sw-bulk-edit.product.property.titleEmptyState'),
                        emptyStateDescription: this.$t('sw-bulk-edit.product.property.descriptionEmptyState'),
                        disabled: this.bulkEditProduct?.properties?.isInherited,
                        isAssociation: false,
                        showInheritanceSwitcher: false,
                    },
                },
            ];
        },

        deliverabilityFormFields() {
            const fields = [
                {
                    name: 'stock',
                    type: 'int',
                    canInherit: false,
                    config: {
                        componentName: 'mt-number-field',
                        changeLabel: this.$t('sw-bulk-edit.product.deliverability.stock.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.deliverability.stock.placeholderStock'),
                        numberType: 'int',
                        allowEmpty: true,
                        allowOverwrite: true,
                        allowClear: true,
                    },
                },
                {
                    name: 'isCloseout',
                    type: 'bool',
                    canInherit: this.isChild,
                    config: {
                        type: 'switch',
                        label: this.$t('sw-bulk-edit.product.deliverability.isCloseout.switchLabel'),
                        changeLabel: this.$t('sw-bulk-edit.product.deliverability.isCloseout.changeLabel'),
                        disabled: this.bulkEditProduct?.isCloseout?.isInherited,
                    },
                },
                {
                    name: 'deliveryTimeId',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'sw-entity-single-select',
                        entity: 'delivery_time',
                        changeLabel: this.$t('sw-bulk-edit.product.deliverability.deliveryTime.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.deliverability.deliveryTime.placeholderDeliveryTime'),
                        disabled: this.bulkEditProduct?.deliveryTimeId?.isInherited,
                    },
                },
                {
                    name: 'restockTime',
                    type: 'int',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-number-field',
                        changeLabel: this.$t('sw-bulk-edit.product.deliverability.restockTime.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.deliverability.restockTime.placeholderRestockTime'),
                        numberType: 'int',
                        allowEmpty: true,
                        allowOverwrite: true,
                        allowClear: true,
                        min: 0,
                        disabled: this.bulkEditProduct?.restockTime?.isInherited,
                    },
                },
                {
                    name: 'shippingFree',
                    type: 'bool',
                    canInherit: this.isChild,
                    config: {
                        type: 'switch',
                        label: this.$t('sw-bulk-edit.product.deliverability.freeShipping.switchLabel'),
                        changeLabel: this.$t('sw-bulk-edit.product.deliverability.freeShipping.changeLabel'),
                        disabled: this.bulkEditProduct?.shippingFree?.isInherited,
                    },
                },
                {
                    name: 'minPurchase',
                    type: 'int',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-number-field',
                        changeLabel: this.$t('sw-bulk-edit.product.deliverability.minOrderQuantity.changeLabel'),
                        placeholder: this.$t(
                            'sw-bulk-edit.product.deliverability.minOrderQuantity.placeholderMinOrderQuantity',
                        ),
                        numberType: 'int',
                        allowOverwrite: true,
                        allowClear: true,
                        allowEmpty: true,
                        min: 1,
                        disabled: this.bulkEditProduct?.minPurchase?.isInherited,
                    },
                },
                {
                    name: 'purchaseSteps',
                    type: 'int',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-number-field',
                        changeLabel: this.$t('sw-bulk-edit.product.deliverability.purchaseSteps.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.deliverability.purchaseSteps.placeholderPurchaseSteps'),
                        numberType: 'int',
                        allowOverwrite: true,
                        allowClear: true,
                        allowEmpty: true,
                        min: 1,
                        disabled: this.bulkEditProduct?.purchaseSteps?.isInherited,
                    },
                },
                {
                    name: 'maxPurchase',
                    type: 'int',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-number-field',
                        changeLabel: this.$t('sw-bulk-edit.product.deliverability.maxOrderQuantity.changeLabel'),
                        placeholder: this.$t(
                            'sw-bulk-edit.product.deliverability.maxOrderQuantity.placeholderMaxOrderQuantity',
                        ),
                        numberType: 'int',
                        allowOverwrite: true,
                        allowClear: true,
                        allowEmpty: true,
                        min: 0,
                        disabled: this.bulkEditProduct?.maxPurchase?.isInherited,
                    },
                },
            ];

            return fields.filter((field) => {
                return !this.restrictedFields.includes(field.name);
            });
        },

        assignmentFormFields() {
            return [
                {
                    name: 'visibilities',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'sw-bulk-edit-product-visibility',
                        bulkEditProduct: this.bulkEditProduct,
                        allowOverwrite: true,
                        allowClear: true,
                        allowAdd: true,
                        allowRemove: true,
                        changeLabel: this.$t('sw-bulk-edit.product.assignment.visibilities.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.assignment.visibilities.placeholder'),
                        disabled: this.bulkEditProduct?.visibilities?.isInherited,
                    },
                },
                {
                    name: 'categories',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'sw-category-tree-field',
                        categoriesCollection: this.product?.categories,
                        allowOverwrite: true,
                        allowClear: true,
                        allowAdd: true,
                        allowRemove: true,
                        changeLabel: this.$t('sw-bulk-edit.product.assignment.categories.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.assignment.categories.placeholder'),
                        disabled: this.bulkEditProduct?.categories?.isInherited,
                    },
                },
                {
                    name: 'tags',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'sw-entity-tag-select',
                        entityCollection: this.product?.tags,
                        entityName: 'tag',
                        allowOverwrite: true,
                        allowClear: true,
                        allowAdd: true,
                        allowRemove: true,
                        changeLabel: this.$t('sw-bulk-edit.product.assignment.tags.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.assignment.tags.placeholder'),
                        disabled: this.bulkEditProduct?.tags?.isInherited,
                    },
                },
                {
                    name: 'searchKeywords',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'sw-multi-tag-select',
                        value: this.product?.searchKeywords,
                        allowOverwrite: true,
                        allowClear: true,
                        allowAdd: false,
                        allowRemove: false,
                        changeLabel: this.$t('sw-bulk-edit.product.assignment.searchKeywords.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.assignment.searchKeywords.placeholder'),
                        disabled: this.bulkEditProduct?.searchKeywords?.isInherited,
                    },
                },
            ];
        },

        mediaFormFields() {
            return [
                {
                    name: 'media',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'sw-bulk-edit-product-media',
                        allowOverwrite: true,
                        allowClear: true,
                        allowAdd: true,
                        changeLabel: this.$t('sw-bulk-edit.product.media.changeLabel'),
                        disabled: this.bulkEditProduct?.media?.isInherited,
                    },
                },
            ];
        },

        /**
         * @private
         *
         * Selected products that have documents, own or inherited.
         */
        productsWithDocumentsCriteria() {
            const criteria = new Criteria(1, 1);
            criteria.addFilter(Criteria.equalsAny('id', this.selectedIds));
            criteria.addFilter(Criteria.not('AND', [Criteria.equals('documents.id', null)]));

            return criteria;
        },

        /** @private */
        documentsFormFields() {
            return [
                {
                    name: 'documents',
                    canInherit: this.isChild,
                    config: {
                        allowOverwrite: this.isSystemDefaultLanguage,
                        allowClear: true,
                        allowAdd: this.isSystemDefaultLanguage,
                        changeLabel: this.$t('sw-bulk-edit.product.documents.changeLabel'),
                        // The count is about documents, not about the names and files of other languages.
                        changeSubLabel:
                            this.productsWithDocumentsCount === null || !this.isSystemDefaultLanguage
                                ? ''
                                : this.$t(
                                      'sw-bulk-edit.product.documents.changeSubLabel',
                                      { withDocuments: this.productsWithDocumentsCount, total: this.selectedIds.length },
                                      this.productsWithDocumentsCount,
                                  ),
                    },
                },
            ];
        },

        /** @private */
        isSystemDefaultLanguage() {
            return Shopware.Store.get('context').isSystemDefaultLanguage;
        },

        /**
         * @private
         *
         * Copies are matched by their default language name, so only a default language change can reach them.
         */
        canReachVariantDocumentCopies() {
            return this.hasVariantDocumentCopies && this.isSystemDefaultLanguage;
        },

        /**
         * @private
         *
         * A blank document name would make the whole save fail, so saving waits until every name is filled in.
         */
        hasBlankDocumentTitle() {
            const documents = this.bulkEditProduct.documents;
            if (!documents?.isChanged || documents.isInherited || documents.type === 'clear') {
                return false;
            }

            return !!this.product?.documents?.some((document) => !document.title?.trim());
        },

        /**
         * @private
         *
         * The documents list is editable once the card is switched on and the documents are not inherited.
         */
        isDocumentsListDisabled() {
            const documents = this.bulkEditProduct.documents;

            return !documents.isChanged || !!documents.isInherited;
        },

        labellingFormFields() {
            return [
                {
                    name: 'releaseDate',
                    type: 'datetime',
                    canInherit: this.isChild,
                    config: {
                        type: 'date',
                        dateType: 'datetime-local',
                        changeLabel: this.$t('sw-bulk-edit.product.labelling.releaseDate.changeLabel'),
                        disabled: this.bulkEditProduct?.releaseDate?.isInherited,
                    },
                },
            ];
        },

        guaranteeFormFields() {
            return [
                {
                    name: 'guaranteeMonths',
                    type: 'int',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-number-field',
                        numberType: 'int',
                        min: 30,
                        max: 600,
                        step: 6,
                        allowEmpty: true,
                        changeLabel: this.$t('sw-bulk-edit.product.guarantee.guaranteeMonths.changeLabel'),
                        helpText: this.$t('sw-bulk-edit.product.guarantee.guaranteeMonths.helpText'),
                        placeholder: this.$t('sw-bulk-edit.product.guarantee.guaranteeMonths.placeholder'),
                        disabled: this.bulkEditProduct?.guaranteeMonths?.isInherited,
                    },
                },
                {
                    name: 'guaranteeConfirmed',
                    type: 'bool',
                    canInherit: this.isChild,
                    config: {
                        type: 'switch',
                        label: this.$t('sw-bulk-edit.product.guarantee.guaranteeConfirmed.label'),
                        helpText: this.$t('sw-bulk-edit.product.guarantee.guaranteeConfirmed.helpText'),
                        changeLabel: this.$t('sw-bulk-edit.product.guarantee.guaranteeConfirmed.changeLabel'),
                        disabled: this.bulkEditProduct?.guaranteeConfirmed?.isInherited,
                    },
                },
                {
                    name: 'guaranteeTermsMediaId',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'sw-media-field',
                        fileAccept: 'application/pdf',
                        defaultFolder: 'product',
                        changeLabel: this.$t('sw-bulk-edit.product.guarantee.guaranteeTermsMedia.changeLabel'),
                        disabled: this.bulkEditProduct?.guaranteeTermsMediaId?.isInherited,
                    },
                },
                {
                    name: 'guaranteeTermsUrl',
                    type: 'text',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-text-field',
                        changeLabel: this.$t('sw-bulk-edit.product.guarantee.guaranteeTermsUrl.changeLabel'),
                        placeholder: 'https://',
                        disabled: this.bulkEditProduct?.guaranteeTermsUrl?.isInherited,
                    },
                },
            ];
        },

        seoFormFields() {
            return [
                {
                    name: 'metaTitle',
                    type: 'text',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-text-field',
                        changeLabel: this.$t('sw-bulk-edit.product.seo.metaTitle.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.seo.metaTitle.placeholderMetaTitle'),
                        disabled: this.bulkEditProduct?.metaTitle?.isInherited,
                    },
                },
                {
                    name: 'metaDescription',
                    type: 'text',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-textarea',
                        changeLabel: this.$t('sw-bulk-edit.product.seo.metaDescription.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.seo.metaDescription.placeholderMetaDescription'),
                        disabled: this.bulkEditProduct?.metaDescription?.isInherited,
                    },
                },
                {
                    name: 'keywords',
                    type: 'text',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-text-field',
                        changeLabel: this.$t('sw-bulk-edit.product.seo.seoKeywords.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.seo.seoKeywords.placeholderSeoKeywords'),
                        disabled: this.bulkEditProduct?.keywords?.isInherited,
                    },
                },
            ];
        },

        measuresPackagingFields() {
            return [
                {
                    name: 'width',
                    type: 'float',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-unit-field',
                        changeLabel: this.$t('sw-bulk-edit.product.measurements.width.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.measurements.width.placeholder'),
                        numberType: 'float',
                        defaultUnit: this.lengthUnit,
                        measurementType: 'length',
                        fieldName: 'width',
                        digits: 3,
                        min: 0,
                        disabled: this.bulkEditProduct?.width?.isInherited,
                    },
                },
                {
                    name: 'height',
                    type: 'float',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-unit-field',
                        changeLabel: this.$t('sw-bulk-edit.product.measurements.height.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.measurements.height.placeholder'),
                        numberType: 'float',
                        defaultUnit: this.lengthUnit,
                        measurementType: 'length',
                        fieldName: 'height',
                        digits: 3,
                        min: 0,
                        disabled: this.bulkEditProduct?.height?.isInherited,
                    },
                },
                {
                    name: 'length',
                    type: 'float',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-unit-field',
                        changeLabel: this.$t('sw-bulk-edit.product.measurements.length.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.measurements.length.placeholder'),
                        numberType: 'float',
                        defaultUnit: this.lengthUnit,
                        measurementType: 'length',
                        fieldName: 'length',
                        digits: 3,
                        min: 0,
                        disabled: this.bulkEditProduct?.length?.isInherited,
                    },
                },
                {
                    name: 'weight',
                    type: 'float',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-unit-field',
                        changeLabel: this.$t('sw-bulk-edit.product.measurements.weight.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.measurements.weight.placeholder'),
                        numberType: 'float',
                        defaultUnit: this.weightUnit,
                        measurementType: 'mass',
                        fieldName: 'weight',
                        digits: 3,
                        min: 0,
                        disabled: this.bulkEditProduct?.weight?.isInherited,
                    },
                },
            ];
        },

        sellingPackagingFields() {
            return [
                {
                    name: 'purchaseUnit',
                    type: 'float',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-number-field',
                        numberType: 'float',
                        min: 0,
                        digits: 3,
                        changeLabel: this.$t('sw-bulk-edit.product.sellingPackaging.purchaseUnit.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.sellingPackaging.purchaseUnit.placeholder'),
                        disabled: this.bulkEditProduct?.purchaseUnit?.isInherited,
                    },
                },
                {
                    name: 'unitId',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'sw-entity-single-select',
                        entity: 'unit',
                        changeLabel: this.$t('sw-bulk-edit.product.sellingPackaging.unitId.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.sellingPackaging.unitId.placeholder'),
                        disabled: this.bulkEditProduct?.unitId?.isInherited,
                    },
                },
                {
                    name: 'referenceUnit',
                    type: 'float',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-number-field',
                        numberType: 'float',
                        min: 0,
                        digits: 3,
                        changeLabel: this.$t('sw-bulk-edit.product.sellingPackaging.referenceUnit.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.sellingPackaging.referenceUnit.placeholder'),
                        disabled: this.bulkEditProduct?.referenceUnit?.isInherited,
                    },
                },
                {
                    name: 'packUnit',
                    type: 'text',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-text-field',
                        changeLabel: this.$t('sw-bulk-edit.product.sellingPackaging.packUnit.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.sellingPackaging.packUnit.placeholder'),
                        disabled: this.bulkEditProduct?.packUnit?.isInherited,
                    },
                },
                {
                    name: 'packUnitPlural',
                    type: 'text',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'mt-text-field',
                        changeLabel: this.$t('sw-bulk-edit.product.sellingPackaging.packUnitPlural.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.sellingPackaging.packUnitPlural.placeholder'),
                        disabled: this.bulkEditProduct?.packUnitPlural?.isInherited,
                    },
                },
            ];
        },

        essentialCharacteristicsFormFields() {
            return [
                {
                    name: 'featureSetId',
                    canInherit: this.isChild,
                    config: {
                        componentName: 'sw-entity-single-select',
                        entity: 'product_feature_set',
                        changeLabel: this.$t('sw-bulk-edit.product.featureSets.changeLabel'),
                        placeholder: this.$t('sw-bulk-edit.product.featureSets.placeholder'),
                        disabled: this.bulkEditProduct?.featureSetId?.isInherited,
                    },
                },
            ];
        },

        ruleRepository() {
            return this.repositoryFactory.create('rule');
        },

        priceRepository() {
            if (!this.product?.prices) {
                return null;
            }

            return this.repositoryFactory.create(this.product?.prices.entity, this.product?.prices.source);
        },

        ruleCriteria() {
            const criteria = new Criteria(1, 500);
            criteria.addFilter(
                Criteria.multi('OR', [
                    Criteria.contains('rule.moduleTypes.types', 'price'),
                    Criteria.equals('rule.moduleTypes', null),
                ]),
            );

            return criteria;
        },

        priceRuleGroups() {
            if (!this.product?.prices) {
                return {};
            }

            return this.product?.prices.reduce((r, a) => {
                r[a.ruleId] = [...(r[a.ruleId] || []), a];
                return r;
            }, {});
        },

        selectedPriceRules() {
            const collection = new EntityCollection(this.ruleRepository.route, this.ruleRepository.entityName, Context.api);

            if (!this.product?.prices?.length) {
                return collection;
            }

            const seen = new Set();
            this.product.prices.forEach((price) => {
                if (!price.ruleId || seen.has(price.ruleId)) {
                    return;
                }
                seen.add(price.ruleId);

                const rule = this.rules?.find?.((r) => r.id === price.ruleId) ?? price.rule;
                if (rule) {
                    collection.push(rule);
                    return;
                }

                collection.push({
                    id: price.ruleId,
                    name: price.ruleName,
                    ruleName: price.ruleName,
                });
            });

            return collection;
        },

        hasPreferenceUnitsChanged() {
            return this.preferenceUnits.length !== this.lengthUnit || this.preferenceUnits.weight !== this.weightUnit;
        },
    },

    watch: {
        async isSystemDefaultLanguage(isSystemDefaultLanguage) {
            // Reset first, so a save during the reload cannot send the other language's clear.
            this.setDocumentsChangeTypeByLanguage();

            if (isSystemDefaultLanguage) {
                await this.reloadDocumentsInDefaultLanguage();
            }
        },

        'bulkEditProduct.prices.type'(type) {
            if (!this.product?.prices?.length || type !== 'remove') {
                return;
            }

            const ids = this.product?.prices?.getIds();
            ids.forEach((id) => this.product?.prices.remove(id));
        },
        'product.visibilities': {
            handler(productVisibilities) {
                if (!this.isChild) {
                    return;
                }

                this.bulkEditProduct.visibilities.value = productVisibilities;
            },
        },
        'bulkEditProduct.isPriceInherited.isChanged': {
            handler(isChanged) {
                if (!this.isChild) {
                    return;
                }

                this.bulkEditProduct.price.isChanged = isChanged;
                this.bulkEditProduct.purchasePrices.isChanged = isChanged;
                this.bulkEditProduct.listPrice.isChanged = isChanged;
                this.bulkEditProduct.regulationPrice.isChanged = isChanged;
            },
        },
        'bulkEditProduct.isPriceInherited.isInherited': {
            handler(isInherited) {
                if (!this.isChild) {
                    return;
                }

                this.bulkEditProduct.price.isInherited = isInherited;
                this.bulkEditProduct.purchasePrices.isInherited = isInherited;
                this.bulkEditProduct.listPrice.isInherited = isInherited;
                this.bulkEditProduct.regulationPrice.isInherited = isInherited;
            },
        },
        'product.listPrice': {
            deep: true,
            handler(listPrice) {
                if (!this.isChild) {
                    return;
                }
                if (!this.bulkEditProduct?.price?.value?.length) {
                    return;
                }
                if (this.bulkEditProduct?.price?.value[0]?.listPrice) {
                    return;
                }

                this.bulkEditProduct.price.value[0].listPrice = listPrice[0];
            },
        },
        'product.regulationPrice': {
            deep: true,
            handler(regulationPrice) {
                if (!this.isChild) {
                    return;
                }
                if (!this.bulkEditProduct?.price?.value?.length) {
                    return;
                }
                if (this.bulkEditProduct?.price?.value[0]?.regulationPrice) {
                    return;
                }

                this.bulkEditProduct.price.value[0].regulationPrice = regulationPrice[0];
            },
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        async createdComponent() {
            this.setRouteMetaModule();
            this.isLoading = true;

            if (this.isChild) {
                await this.getParentProduct();
            }

            this.checkExistingDocuments();

            const promises = [
                this.loadCurrencies(),
                this.loadTaxes(),
                this.loadCustomFieldSets(),
                this.loadDefaultCurrency(),
                this.loadRules(),
                this.loadPreferenceUnits(),
            ];

            Promise.all(promises).then(() => {
                const product = this.isChild ? this.parentProduct : this.productRepository.create();
                Shopware.Store.get('swProductDetail').product = product;

                this.loadBulkEditData();
                this.setDocumentsChangeTypeByLanguage();
                this.setDefaultBooleanProductValues();
                this.definePricesBulkEdit();

                if (this.isChild) {
                    this.setBulkEditProductValue();
                }

                this.isLoading = false;
                this.isLoadedData = true;
            });
        },

        setRouteMetaModule() {
            this.$route.meta.$module.color = 'var(--sw-color-module-green-default)';
            this.$route.meta.$module.icon = 'regular-products';
        },

        setBulkEditProductValue() {
            Object.keys(this.bulkEditProduct).forEach((key) => {
                this.bulkEditProduct[key].value = cloneDeep(this.parentProduct?.[key]);

                if (key === 'searchKeywords') {
                    this.setProductSearchKeywords();
                }
            });
        },

        getParentProduct() {
            return this.productRepository
                .get(this.$route.params.parentId, Shopware.Context.api, this.productCriteria)
                .then((parentProduct) => {
                    parentProduct.stock = null;
                    Shopware.Store.get('swProductDetail').parentProduct = parentProduct;
                    this.parentProductFrozen = JSON.stringify(parentProduct);
                })
                .catch(() => {
                    Shopware.Store.get('swProductDetail').parentProduct = {};
                });
        },

        /**
         * @private
         *
         * Counts the selected products that have documents, own or inherited, and asks the handler whether
         * their variants hold copies of the parent's documents. Copies are matched by name, so the lookup only
         * runs in the default language, the one the documents are bulk edited in.
         */
        async checkExistingDocuments() {
            if (!this.selectedIds.length) {
                return;
            }

            try {
                const { total } = await this.productRepository.searchIds(this.productsWithDocumentsCriteria, {
                    ...Shopware.Context.api,
                    inheritance: true,
                });
                this.productsWithDocumentsCount = total;
                this.hasVariantDocumentCopies =
                    !this.isChild &&
                    this.isSystemDefaultLanguage &&
                    total > 0 &&
                    (await this.bulkEditApiFactory.getHandler('product').hasVariantDocumentCopies(this.selectedIds));
            } catch {
                // The summary only adds hints to the card, so it keeps its last known values.
            }
        },

        /**
         * @private
         *
         * Document names and files are translated. When bulk edit was opened in another language,
         * the loaded documents belong to that language, so they are loaded again in the default language.
         */
        async reloadDocumentsInDefaultLanguage() {
            this.checkExistingDocuments();

            if (!this.isChild || !this.product?.documents) {
                return;
            }

            await this.getParentProduct();
            if (!this.parentProduct?.documents) {
                return;
            }

            this.setProductAssociation('documents', this.parentProduct);
            this.bulkEditProduct.documents.isInherited = true;
        },

        loadDefaultCurrency() {
            return this.currencyRepository.get(Context.app.systemCurrencyId).then((currency) => {
                this.currency = currency;
            });
        },

        defineBulkEditData(name, value = null, type = 'overwrite', isChanged = false) {
            if (this.bulkEditProduct[name]) {
                return;
            }

            if (name === 'stock') {
                this.bulkEditProduct[name] = {
                    value,
                    type,
                    isChanged,
                    isInherited: false,
                };
                return;
            }

            this.bulkEditProduct[name] = {
                isChanged: isChanged,
                type: type,
                value: value,
                isInherited: this.isChild,
            };
        },

        /**
         * @private
         *
         * Documents are overwritten or added in the default language only. Another language can only clear
         * its own names and files, so switching the language starts the card over with the language's type.
         */
        setDocumentsChangeTypeByLanguage() {
            const documents = this.bulkEditProduct.documents;
            if (!documents) {
                return;
            }

            documents.isChanged = false;
            documents.type = this.isSystemDefaultLanguage ? 'overwrite' : 'clear';
        },

        loadBulkEditData() {
            this.getBulkEditFormGroups().forEach((bulkEditForms) => {
                bulkEditForms.forEach((bulkEditForm) => {
                    this.defineBulkEditData(bulkEditForm.name);
                });
            });
        },

        getBulkEditFormGroups() {
            return [
                this.generalFormFields,
                this.deliverabilityFormFields,
                this.pricesFormFields,
                this.advancedPricesFormFields,
                this.propertyFormFields,
                this.assignmentFormFields,
                this.mediaFormFields,
                this.documentsFormFields,
                this.labellingFormFields,
                this.guaranteeFormFields,
                this.seoFormFields,
                this.measuresPackagingFields,
                this.sellingPackagingFields,
                this.essentialCharacteristicsFormFields,
            ];
        },

        setDefaultBooleanProductValues() {
            if (this.isChild) {
                return;
            }

            this.getBulkEditFormGroups().forEach((bulkEditForms) => {
                bulkEditForms.forEach((bulkEditForm) => {
                    if (bulkEditForm.type !== 'bool') {
                        return;
                    }

                    this.product[bulkEditForm.name] ??= false;
                    this.bulkEditProduct[bulkEditForm.name].value ??= false;
                });
            });
        },

        loadCustomFieldSets() {
            return this.customFieldDataProviderService.getCustomFieldSets('product', false, null).then((res) => {
                this.customFieldSets = res;
            });
        },

        loadTaxes() {
            return this.taxRepository.search(this.taxCriteria).then((taxes) => {
                this.taxRate = this.isChild ? this.parentProduct?.tax : taxes[0];
                Shopware.Store.get('swProductDetail').setTaxes(taxes);
            });
        },

        getTaxLabel(tax) {
            if (!tax) {
                return '';
            }

            const translationKey = `global.tax-rates.${tax.name}`;
            const label = this.$te(translationKey) ? this.$t(translationKey) : tax.name;

            return `${label} (${this.taxRateFormatter.format(tax.taxRate / 100)})`;
        },

        productTaxRate() {
            if (!this.taxes) {
                return {};
            }

            return this.taxes.find((tax) => {
                return tax.id === this.product?.taxId;
            });
        },

        loadCurrencies() {
            return this.currencyRepository.search(new Criteria(1, 500)).then((res) => {
                Shopware.Store.get('swProductDetail').currencies = res;
            });
        },

        definePricesBulkEdit() {
            if (!this.isComponentMounted) {
                return;
            }

            if (this.isChild && !types.isEmpty(this.parentProduct)) {
                this.product.price = this.parentProduct.price;
                this.product.purchasePrices = this.parentProduct.purchasePrices ?? [
                    {
                        currencyId: this.currency.id,
                        net: null,
                        linked: true,
                        gross: null,
                    },
                ];
                this.setProductPrice('listPrice');
                this.setProductPrice('regulationPrice');

                return;
            }

            this.product.price ??= [
                {
                    currencyId: this.currency.id,
                    net: null,
                    linked: true,
                    gross: null,
                },
            ];

            this.product.purchasePrices ??= [
                {
                    currencyId: this.currency.id,
                    net: null,
                    linked: true,
                    gross: null,
                },
            ];

            this.product.listPrice = [
                {
                    currencyId: this.currency.id,
                    net: null,
                    linked: true,
                    gross: null,
                },
            ];

            this.product.regulationPrice = [
                {
                    currencyId: this.currency.id,
                    net: null,
                    linked: true,
                    gross: null,
                },
            ];
        },

        setProductPrice(price) {
            const emptyPrice = [
                {
                    currencyId: this.currency.id,
                    net: null,
                    linked: true,
                    gross: null,
                },
            ];

            if (!types.isEmpty(this.parentProduct.price?.[0][price])) {
                this.product[price] = [this.parentProduct.price[0][price]];
            } else {
                this.product[price] = emptyPrice;
            }
        },

        onChangePrices(item, value = null) {
            if (item === 'taxId') {
                this.taxRate = this.productTaxRate();
                return;
            }

            if (value && typeof value !== 'boolean') {
                this.product[item] = Array.isArray(value) ? value : [value];
            }
        },

        onCustomFieldsChange(value) {
            if (Object.keys(value).length <= 0) {
                this.bulkEditSelected = this.bulkEditSelected.filter((change) => change.field !== 'customFields');
                return;
            }

            const change = {
                field: 'customFields',
                type: 'overwrite',
                value: value,
            };

            this.bulkEditSelected.push(change);
        },

        onProcessData() {
            let hasListPrice = false;
            let hasRegulationPrice = false;
            let hasPriceChange = false;

            Object.keys(this.bulkEditProduct).forEach((key) => {
                const bulkEditField = cloneDeep(this.bulkEditProduct[key]);
                if (!bulkEditField.isChanged) {
                    return;
                }

                if (key === 'listPrice') {
                    hasListPrice = true;
                    hasPriceChange = true;

                    return;
                }

                if (key === 'regulationPrice') {
                    hasRegulationPrice = true;
                    hasPriceChange = true;

                    return;
                }

                if (['price', 'purchasePrices'].includes(key)) {
                    hasPriceChange = true;
                }

                let bulkEditValue = this.product[key];

                if (
                    [
                        'minPurchase',
                        'maxPurchase',
                        'purchaseSteps',
                        'restockTime',
                    ].includes(key) &&
                    bulkEditField.type === 'clear'
                ) {
                    bulkEditValue = null;
                    bulkEditField.type = 'overwrite';
                } else if (key === 'searchKeywords') {
                    key = 'customSearchKeywords';
                }

                if (bulkEditField.isInherited) {
                    bulkEditValue = null;
                }

                const change = {
                    field: key,
                    type: bulkEditField.type,
                    value: bulkEditValue,
                };

                if (key === 'visibilities') {
                    change.mappingReferenceField = 'salesChannelId';
                } else if (key === 'media') {
                    change.mappingReferenceField = 'mediaId';
                } else if (key === 'documents') {
                    this.transformDocumentsChange(change);
                } else if (key === 'prices') {
                    change.mappingReferenceField = 'ruleId';
                }

                // Variants inherit the parent's visibilities all-or-nothing: they own no
                // `product_visibility` rows until they override. A plain ADD/REMOVE bulk
                // edit therefore either persists nothing (REMOVE finds no own rows) or
                // drops the whole inherited set (ADD materializes only the added channel).
                // We instead route the change through a dedicated handler path that rebuilds
                // each variant's effective set (its own rows when it overrides, otherwise the
                // inherited parent set) with the removed channels dropped and the added ones
                // merged in.
                if (this.isChild && key === 'visibilities' && ['add', 'remove'].includes(bulkEditField.type)) {
                    this.transformVariantVisibilityChange(change);
                }

                if (this.isChild && change.value !== null && types.isArray(change.value)) {
                    change.value.forEach((association) => {
                        delete association.id;
                    });
                }

                this.bulkEditSelected.push(change);
            });

            if (hasPriceChange && !this.bulkEditProduct.taxId?.isChanged && this.taxRate?.id) {
                this.bulkEditSelected.push({
                    field: 'taxId',
                    type: 'overwrite',
                    value: this.taxRate.id,
                });
            }

            if (hasListPrice) {
                this.processListPrice();
            }

            if (hasRegulationPrice) {
                this.processRegulationPrice();
            }
        },

        /**
         * @private
         *
         * Documents are matched by their file, and overwrite or clear can also reach the variants' copies.
         */
        transformDocumentsChange(change) {
            change.mappingReferenceField = 'mediaId';
            change.includeVariantCopies = this.canReachVariantDocumentCopies && this.applyDocumentsToVariantCopies;
            // Restoring the inheritance removes the variants' own documents in every language.
            change.onlyCurrentLanguage = !this.isSystemDefaultLanguage && !this.bulkEditProduct.documents.isInherited;
            change.selectedIds = this.selectedIds;
            change.value =
                change.value?.map(({ mediaId, title, position, translations }) => ({
                    mediaId,
                    title,
                    position,
                    // Variants get copies of the parent's documents, so the other languages are copied too.
                    translations: translations
                        ?.filter(({ languageId }) => languageId !== Shopware.Context.api.languageId)
                        .map((item) => ({ languageId: item.languageId, mediaId: item.mediaId, title: item.title })),
                })) ?? null;
        },

        transformVariantVisibilityChange(change) {
            // Always flag the change so the bulk-edit handler routes it through the
            // per-variant path and never falls back to the generic ADD/REMOVE flow
            // (which ignores the inherited set the variant does not own).
            change.removedSalesChannelIds = [];
            change.addedVisibilities = [];
            change.inheritedVisibilities = [];

            // The selector holds the sales channels to add or to remove (depending on the
            // change type). When the field is left inherited the value is null and there
            // is nothing to do.
            const selectedVisibilities = Array.isArray(change.value) ? change.value : [];

            if (change.type === 'remove') {
                change.removedSalesChannelIds = selectedVisibilities
                    .map((visibility) => visibility?.salesChannelId)
                    .filter(Boolean);
            } else {
                change.addedVisibilities = selectedVisibilities
                    .filter((visibility) => visibility?.salesChannelId)
                    .map((visibility) => ({
                        salesChannelId: visibility.salesChannelId,
                        visibility: visibility.visibility,
                    }));
            }

            // The parent's inherited set is the fallback base for variants that do not
            // override visibilities; the handler needs the `visibility` value to recreate
            // the rows when materializing the effective set.
            if (this.parentProductFrozen) {
                const parentProduct = JSON.parse(this.parentProductFrozen);
                const parentVisibilities = Array.isArray(parentProduct?.visibilities) ? parentProduct.visibilities : [];

                change.inheritedVisibilities = parentVisibilities.map((visibility) => ({
                    salesChannelId: visibility.salesChannelId,
                    visibility: visibility.visibility,
                }));
            }
        },

        processListPrice() {
            const priceField = this.bulkEditSelected.find((dataField) => {
                return dataField.field === 'price';
            });

            if (priceField?.value === null) {
                return;
            }

            if (priceField) {
                priceField.value[0].listPrice = this.product?.listPrice[0];
            } else {
                // Add price change when only listPrice is changed - price payload is required for API
                this.bulkEditSelected.push({
                    field: 'price',
                    type: 'overwrite',
                    value: [
                        {
                            currencyId: this.currency.id,
                            gross: null,
                            net: null,
                            linked: true,
                            listPrice: this.product?.listPrice[0],
                            regulationPrice: null,
                        },
                    ],
                });
            }
        },

        processRegulationPrice() {
            const priceField = this.bulkEditSelected.find((dataField) => {
                return dataField.field === 'price';
            });

            if (priceField?.value === null) {
                return;
            }

            if (priceField) {
                priceField.value[0].regulationPrice = this.product?.regulationPrice[0];
            } else {
                // Add price change when only regulationPrice is changed - price payload is required for API
                this.bulkEditSelected.push({
                    field: 'price',
                    type: 'overwrite',
                    value: [
                        {
                            currencyId: this.currency.id,
                            gross: null,
                            net: null,
                            linked: true,
                            listPrice: null,
                            regulationPrice: this.product?.regulationPrice[0],
                        },
                    ],
                });
            }
        },

        openModal() {
            this.isComponentMounted = false;
            this.$router.push({
                name: 'sw.bulk.edit.product.save',
                params: {
                    parentId: this.$route.params.parentId,
                },
            });
        },

        async onSave() {
            this.isLoading = true;
            this.onProcessData();

            const payloadChunks = chunk(this.selectedIds, 50);

            const context = {
                'sw-measurement-length-unit': this.lengthUnit,
                'sw-measurement-weight-unit': this.weightUnit,
            };

            const requests = payloadChunks.map((payload) => {
                return this.bulkEditApiFactory.getHandler('product').bulkEdit(payload, this.bulkEditSelected, context);
            });

            this.bulkEditSelected = [];

            await this.savePreferenceUnits();

            return Promise.all(requests)
                .then((response) => {
                    const isSuccessful = response.every((item) => item.data);
                    this.processStatus = isSuccessful ? 'success' : 'fail';
                })
                .catch(() => {
                    this.processStatus = 'fail';
                })
                .finally(() => {
                    this.isLoading = false;
                    this.checkExistingDocuments();
                });
        },

        savePreferenceUnits() {
            if (!this.hasPreferenceUnitsChanged) {
                return Promise.resolve();
            }

            return Shopware.Service('userConfigService').upsert({
                'measurement.preferenceUnits': {
                    length: this.lengthUnit,
                    weight: this.weightUnit,
                },
            });
        },

        closeModal() {
            this.$router.push({ name: 'sw.bulk.edit.product' });
        },

        onChangeLanguage(languageId) {
            Shopware.Store.get('context').setApiLanguageId(languageId);
        },

        loadRules() {
            return this.ruleRepository.search(this.ruleCriteria).then((res) => {
                this.rules = res;
            });
        },

        async loadPreferenceUnits() {
            const preferenceUnits = (await Shopware.Service('userConfigService').search(['measurement.preferenceUnits']))
                ?.data?.['measurement.preferenceUnits'] || {
                length: 'mm',
                weight: 'kg',
            };

            this.preferenceUnits = preferenceUnits;
            this.lengthUnit = preferenceUnits.length;
            this.weightUnit = preferenceUnits.weight;
        },

        onRuleChange(rules) {
            if (!this.product?.prices) {
                return;
            }

            const selectedRuleIds = new Set(rules.map((rule) => rule.id));
            const existingRuleIds = new Set(this.product.prices.map((price) => price.ruleId));

            // Add price entries for newly selected rules
            rules.forEach((rule) => {
                if (existingRuleIds.has(rule.id)) {
                    return;
                }

                this.product.prices.add(this.createPriceRuleEntry(rule));
            });

            // Remove price entries for rules that are no longer selected
            this.product.prices.getIds().forEach((priceId) => {
                const price = this.product.prices.get(priceId);
                if (!price || selectedRuleIds.has(price.ruleId)) {
                    return;
                }

                this.product.prices.remove(priceId);
            });
        },

        createPriceRuleEntry(rule) {
            const newPriceRule = this.priceRepository.create();

            newPriceRule.productId = this.product?.id;
            newPriceRule.quantityStart = 1;
            newPriceRule.quantityEnd = null;
            newPriceRule.currencyId = this.defaultCurrency.id;
            newPriceRule.ruleId = rule.id;
            newPriceRule.ruleName = rule.name;
            newPriceRule.price = [
                {
                    currencyId: this.defaultCurrency.id,
                    gross: 0,
                    linked: this.defaultPrice.linked,
                    net: 0,
                    listPrice: null,
                    regulationPrice: null,
                },
            ];

            if (this.defaultPrice.listPrice) {
                newPriceRule.price[0].listPrice = {
                    currencyId: this.defaultCurrency.id,
                    gross: this.defaultPrice.listPrice.gross,
                    linked: this.defaultPrice.listPrice.linked,
                    net: this.defaultPrice.listPrice.net,
                };
            }

            if (this.defaultPrice.regulationPrice) {
                newPriceRule.price[0].regulationPrice = {
                    currencyId: this.defaultCurrency.id,
                    gross: this.defaultPrice.regulationPrice.gross,
                    linked: this.defaultPrice.regulationPrice.linked,
                    net: this.defaultPrice.regulationPrice.net,
                };
            }

            return newPriceRule;
        },

        onInheritanceRestore(item) {
            const parentProductFrozen = JSON.parse(this.parentProductFrozen);

            this.bulkEditProduct[item.name].isInherited = true;
            this.bulkEditProduct[item.name].value = parentProductFrozen[item.name];

            if (item.name === 'taxId') {
                this.taxRate = parentProductFrozen.tax;

                this.product.taxId = parentProductFrozen.taxId;
                return;
            }
            if (item.name === 'isPriceInherited') {
                this.product.price[0] = parentProductFrozen.price[0];
                this.product.purchasePrices[0] = parentProductFrozen.purchasePrices?.[0] ?? {
                    currencyId: this.currency.id,
                    net: null,
                    linked: true,
                    gross: null,
                };

                const listPrice = !types.isEmpty(parentProductFrozen.price[0].listPrice)
                    ? parentProductFrozen.price[0].listPrice
                    : {
                          currencyId: this.currency.id,
                          net: null,
                          linked: true,
                          gross: null,
                      };
                this.product.listPrice = [listPrice];
                this.product.price[0].listPrice = listPrice;

                const regulationPrice = !types.isEmpty(parentProductFrozen.price[0].regulationPrice)
                    ? parentProductFrozen.price[0].regulationPrice
                    : {
                          currencyId: this.currency.id,
                          net: null,
                          linked: true,
                          gross: null,
                      };
                this.product.regulationPrice = [regulationPrice];
                this.product.price[0].regulationPrice = regulationPrice;

                return;
            }
            if (item.name === 'media') {
                this.product.media = parentProductFrozen.media;
                return;
            }
            if (
                [
                    'categories',
                    'documents',
                    'prices',
                    'properties',
                ].includes(item.name)
            ) {
                this.setProductAssociation(item.name, parentProductFrozen);
                return;
            }
            if (item.name === 'searchKeywords') {
                this.setProductSearchKeywords();
                return;
            }

            this.product[item.name] = parentProductFrozen[item.name];
        },

        onInheritanceRemove(item) {
            if (['properties', 'prices'].includes(item.name)) {
                this.setProductAssociation(item.name);
            }

            this.bulkEditProduct[item.name].isInherited = false;
        },

        setProductSearchKeywords() {
            if (types.isEmpty(this.parentProduct?.customSearchKeywords)) {
                this.bulkEditProduct.searchKeywords.value = [];
                this.product.searchKeywords = [];

                return;
            }

            this.bulkEditProduct.searchKeywords.value = this.parentProduct.customSearchKeywords;
            this.product.searchKeywords = this.parentProduct.customSearchKeywords;
        },

        setProductAssociation(entityName, parentProduct = null) {
            const ids = this.product[entityName].getIds();
            ids.forEach((id) => this.product[entityName].remove(id));

            if (!parentProduct) {
                this.bulkEditProduct[entityName].value = [];
                return;
            }

            parentProduct[entityName].forEach((item) => this.product[entityName].add(item));
        },

        onUpdateDefaultUnit(event) {
            if (event.config.fieldName === 'width') {
                this.convertHeight(event.unit);
                this.convertLength(event.unit);
            }

            if (event.config.fieldName === 'height') {
                this.convertWidth(event.unit);
                this.convertLength(event.unit);
            }

            if (event.config.fieldName === 'length') {
                this.convertWidth(event.unit);
                this.convertHeight(event.unit);
            }

            if (event.config.measurementType === 'length') {
                this.lengthUnit = event.unit;
            } else {
                this.weightUnit = event.unit;
            }
        },

        convertWidth(unit) {
            if (!this.product.width) {
                return;
            }

            this.product.width = convert(this.product.width, this.lengthUnit, unit);
        },

        convertHeight(unit) {
            if (!this.product.height) {
                return;
            }

            this.product.height = convert(this.product.height, this.lengthUnit, unit);
        },

        convertLength(unit) {
            if (!this.product.length) {
                return;
            }

            this.product.length = convert(this.product.length, this.lengthUnit, unit);
        },
    },
};
