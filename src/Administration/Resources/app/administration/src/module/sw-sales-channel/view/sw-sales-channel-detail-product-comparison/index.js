/**
 * @sw-package discovery
 */

import template from './sw-sales-channel-detail-product-comparison.html.twig';
import readDeprecatedComputed from 'src/core/helper/read-deprecated-computed.helper';
import './sw-sales-channel-detail-product-comparison.scss';

const { Mixin, Defaults } = Shopware;
const { Criteria } = Shopware.Data;
const { warn } = Shopware.Utils.debug;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'salesChannelService',
        'repositoryFactory',
        'productExportService',
        'entityMappingService',
        'acl',
        'feature',
    ],

    mixins: [Mixin.getByName('notification'), Mixin.getByName('placeholder')],

    props: {
        salesChannel: {
            required: true,
        },

        productExport: {
            required: true,
        },

        isLoading: {
            type: Boolean,
            default: false,
        },
    },

    data() {
        return {
            showDeleteModal: false,
            defaultSnippetSetId: '71a916e745114d72abafbfdc51cbd9d0',
            isLoadingDomains: false,
            deleteDomain: null,
            previewContent: null,
            previewErrors: null,
            isLoadingPreview: false,
            isPreviewSuccessful: false,
            isLoadingValidate: false,
            isValidateSuccessful: false,
            isLoadingReset: false,
        };
    },

    computed: {
        /** @deprecated tag:v6.8.0 - Will be removed */
        isAgenticCommerce() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-detail-product-comparison.isAgenticCommerce is deprecated. Will be removed.',
            );

            return this.salesChannel?.typeId === Defaults.agenticCommerceTypeId;
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `isAgenticCommerce`
         *
         * Reads `isAgenticCommerce` for core with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedIsAgenticCommerce() {
            return readDeprecatedComputed('V6_8_0_0', this, 'isAgenticCommerce');
        },

        editorConfig() {
            return {
                enableBasicAutocompletion: true,
            };
        },

        productExportRepository() {
            return this.repositoryFactory.create('product_export');
        },

        domainRepository() {
            return this.repositoryFactory.create(this.salesChannel.domains.entity, this.salesChannel.domains.source);
        },

        salesChannelRepository() {
            return this.repositoryFactory.create('sales_channel');
        },

        mainNavigationCriteria() {
            const criteria = new Criteria(1, 10);

            return criteria.addFilter(Criteria.equals('type', 'page'));
        },

        outerCompleterFunctionHeader() {
            return this.outerCompleterFunction({
                productExport: 'product_export',
            });
        },

        outerCompleterFunctionBody() {
            return this.outerCompleterFunction({
                productExport: 'product_export',
                product: 'product',
            });
        },

        outerCompleterFunctionFooter() {
            return this.outerCompleterFunction({
                productExport: 'product_export',
            });
        },
    },

    methods: {
        validateTemplate() {
            const notificationValidateSuccess = {
                message: this.$t('sw-sales-channel.detail.productComparison.notificationMessageValidateSuccessful'),
            };

            this.isLoadingValidate = true;

            this.productExportService
                .validateProductExportTemplate(this.productExport)
                .then((data) => {
                    this.isLoadingValidate = false;

                    // @deprecated tag:v6.8.0 - Remove this branch once validation errors always return HTTP 422.
                    if (data.errors) {
                        this.previewContent = data.content;
                        this.previewErrors = data.errors;
                        this.isValidateSuccessful = false;
                        return;
                    }

                    this.createNotificationSuccess(notificationValidateSuccess);
                    this.isValidateSuccessful = true;
                })
                .catch((exception) => {
                    this.isLoadingValidate = false;
                    this.isValidateSuccessful = false;

                    const response = exception.response;
                    if (response?.status === 422) {
                        this.previewContent = response.data.content;
                        this.previewErrors = response.data.errors;
                        return;
                    }

                    this.createNotificationError({
                        message: response?.data?.errors?.[0]?.detail ?? exception.message,
                    });
                    warn(this._name, exception.message, response);
                });
        },

        preview() {
            this.isLoadingPreview = true;

            this.productExportService
                .previewProductExport(this.productExport)
                .then((data) => {
                    this.isLoadingPreview = false;
                    this.previewContent = data.content;

                    if (data.errors) {
                        this.previewErrors = data.errors;
                        return;
                    }

                    this.isPreviewSuccessful = true;
                })
                .catch((exception) => {
                    this.createNotificationError({
                        message: exception.response.data.errors[0].detail,
                    });
                    warn(this._name, exception.message, exception.response);

                    this.isLoadingPreview = false;
                });
        },

        outerCompleterFunction(mapping) {
            const entityMappingService = this.entityMappingService;

            return function completerFunction(prefix) {
                const entityMapping = entityMappingService.getEntityMapping(prefix, mapping);
                return Object.keys(entityMapping).map((val) => {
                    return { value: val };
                });
            };
        },

        onPreviewClose() {
            this.previewContent = null;
            this.previewErrors = null;
            this.isPreviewSuccessful = false;
        },

        resetToDefault() {
            const provider = this.productExport.provider || 'open-ai';
            const registry = Shopware.Service('exportTemplateService').getProductExportTemplateRegistry();
            const template = Object.values(registry).find((entry) => entry.providerName === provider);

            if (!template) {
                this.createNotificationError({
                    message: this.$t('sw-sales-channel.detail.agenticCommerce.errorLoadingTemplate'),
                });

                return;
            }

            this.productExport.headerTemplate = template.headerTemplate;
            this.productExport.bodyTemplate = template.bodyTemplate;
            this.productExport.footerTemplate = template.footerTemplate;

            this.createNotificationInfo({
                message: this.$t('sw-sales-channel.detail.agenticCommerce.resetTemplateSuccess'),
            });
        },

        resetValid() {
            this.isValidateSuccessful = false;
        },
    },
};
