/**
 * @sw-package framework
 */
import Criteria from 'src/core/data/criteria.data';
import template from './sw-bulk-edit-save-modal-process.html.twig';
import './sw-bulk-edit-save-modal-process.scss';

const { chunk: chunkArray } = Shopware.Utils.array;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: {
        // @deprecated tag:v6.9.0 - orderDocumentApiService will be removed.
        orderDocumentApiService: {},
        repositoryFactory: {},
        syncService: {},
        feature: {},
        documentV2ApiService: {
            default: null,
        },
    },

    mixins: [Shopware.Mixin.getByName('notification')],

    emits: [
        'changes-apply',
        'title-set',
        'buttons-update',
        'redirect',
    ],

    data() {
        return {
            requestsPerPayload: 5,
            document: {
                invoice: {
                    isReached: 0,
                },
                storno: {
                    isReached: 0,
                },
                delivery_note: {
                    isReached: 0,
                },
                credit_note: {
                    isReached: 0,
                },
            },
            maxDependentDocumentsToShow: 10,
        };
    },

    computed: {
        selectedIds() {
            return Shopware.Store.get('swBulkEdit').selectedIds;
        },

        documentTypes() {
            return Shopware.Store.get('swBulkEdit')?.orderDocuments?.download?.value;
        },

        deleteDocumentTypes() {
            return (
                Shopware.Store.get('swBulkEdit')?.orderDocuments?.delete?.value?.filter(
                    (documentType) => documentType.selected,
                ) ?? []
            );
        },

        documentTypeConfigs() {
            return Shopware.Store.get('swBulkEdit').documentTypeConfigs;
        },

        selectedDocumentTypes() {
            if (!this.documentTypeConfigs || this.documentTypeConfigs.length <= 0) {
                return [];
            }

            const selectedDocumentTypes = [];

            this.documentTypeConfigs.forEach((documentTypeConfig) => {
                const selectedDocumentType = this.documentTypes.find((documentType) => {
                    return documentTypeConfig.type === documentType.technicalName;
                });

                if (selectedDocumentType) {
                    selectedDocumentTypes.push(selectedDocumentType);
                }
            });

            return selectedDocumentTypes;
        },

        createDocumentPayload() {
            const payload = [];

            this.selectedIds.forEach((selectedId) => {
                this.documentTypeConfigs?.forEach((documentTypeConfig) => {
                    if (documentTypeConfig) {
                        payload.push({
                            ...documentTypeConfig,
                            orderId: selectedId,
                        });
                    }
                });
            });

            return payload;
        },

        documentRepository() {
            return this.repositoryFactory.create('document');
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        async createdComponent() {
            this.updateButtons();
            this.setTitle();
            Shopware.Store.get('swBulkEdit').resetDocumentGenerationResult();
            try {
                await this.createDocuments();
                await this.deleteDocuments();
                this.$emit('changes-apply');
            } catch {
                this.$emit('redirect', 'error');
            }
        },

        setTitle() {
            this.$emit('title-set', this.$t('sw-bulk-edit.modal.process.title'));
        },

        updateButtons() {
            const buttonConfig = [
                {
                    key: 'cancel',
                    label: this.$t('global.default.cancel'),
                    position: 'left',
                    action: '',
                    disabled: false,
                },
                {
                    key: 'next',
                    label: this.$t('global.default.close'),
                    position: 'right',
                    variant: 'primary',
                    action: '',
                    disabled: true,
                },
            ];

            this.$emit('buttons-update', buttonConfig);
        },

        async createDocuments() {
            if (this.createDocumentPayload.length <= 0) {
                return;
            }

            const invoiceDocuments = this.createDocumentPayload.filter((item) => item.type === 'invoice');
            const stornoDocuments = this.createDocumentPayload.filter((item) => item.type === 'storno');
            const creditNoteDocuments = this.createDocumentPayload.filter((item) => item.type === 'credit_note');
            const deliveryNoteDocuments = this.createDocumentPayload.filter((item) => item.type === 'delivery_note');
            const documentGroups = [
                ['invoice', invoiceDocuments],
                ['storno', stornoDocuments],
                ['credit_note', creditNoteDocuments],
                ['delivery_note', deliveryNoteDocuments],
            ];

            let totalRequested = 0;
            let totalErrors = 0;
            let totalSkipped = 0;
            const failedItems = [];

            for (const [documentType, documents] of documentGroups) {
                if (documents.length <= 0) {
                    continue;
                }

                let documentCreation;
                // @deprecated tag:v6.9.0 - The `if` branch will be removed and only the content of the `else` branch stays, document generation v1 is removed
                if (!this.feature.isActive('DOCUMENT_GENERATION_REWORK')) {
                    // `silence()` throws on a returned promise; `createDocument()` silences its own calls after its `await`s.
                    Shopware.Feature.silence('V6_9_0_0', () => {
                        documentCreation = this.createDocument(documentType, documents);
                    });
                } else {
                    documentCreation = this.createDocumentV2(documentType, documents);
                }

                const { requested, failed, skipped, failedItems: documentFailedItems } = await documentCreation;

                totalRequested += requested;
                totalErrors += failed;
                totalSkipped += skipped ?? 0;
                failedItems.push(...(documentFailedItems ?? []));
            }

            Shopware.Store.get('swBulkEdit').setDocumentGenerationResult(
                totalRequested,
                totalErrors,
                totalSkipped,
                failedItems,
            );
        },

        /**
         * @deprecated tag:v6.9.0 - Removed with document generation v1, use `createDocumentV2()` instead.
         */
        async createDocument(documentType, payload) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_9_0_0',
                'sw-bulk-edit-save-modal-process.createDocument() is deprecated. Removed with document generation v1; use createDocumentV2() instead.',
            );

            if (this.feature.isActive('DOCUMENT_GENERATION_REWORK')) {
                return this.createDocumentV2(documentType, payload);
            }

            const requestedTotal = payload.length;

            if (payload.length <= this.requestsPerPayload) {
                const response = await this.orderDocumentApiService.generate(documentType, payload);
                this.document[documentType].isReached = 100;

                return Shopware.Feature.silence('V6_9_0_0', () =>
                    this.getDocumentGenerationResult(response, documentType, requestedTotal),
                );
            }

            const chunkedPayload = chunkArray(payload, this.requestsPerPayload);
            const percentages = Math.round(100 / chunkedPayload.length);

            const results = await Promise.all(
                chunkedPayload.map(async (item) => {
                    const response = await this.orderDocumentApiService.generate(documentType, item);
                    this.document[documentType].isReached = this.document[documentType].isReached + percentages;

                    return Shopware.Feature.silence('V6_9_0_0', () =>
                        this.getDocumentGenerationResult(response, documentType, item.length),
                    );
                }),
            );

            this.document[documentType].isReached = 100;

            return {
                requested: requestedTotal,
                failed: results.reduce((total, result) => total + result.failed, 0),
                skipped: results.reduce((total, result) => total + result.skipped, 0),
                failedItems: results.flatMap((result) => result.failedItems),
            };
        },

        async createDocumentV2(documentType, payload) {
            const requestedTotal = payload.length;
            const failedItems = [];
            let skipped = 0;
            let completed = 0;

            const forceDocumentCreation = payload[0]?.config?.forceDocumentCreation ?? true;
            const orderIdsWithExistingDocument = forceDocumentCreation
                ? new Set()
                : await this.getOrderIdsWithExistingDocument(
                      documentType,
                      payload.map((item) => item.orderId),
                  );

            for (const item of payload) {
                if (orderIdsWithExistingDocument.has(item.orderId)) {
                    skipped += 1;
                    completed += 1;
                    this.document[documentType].isReached = Math.round((completed / requestedTotal) * 100);
                    continue;
                }

                let response = null;
                let latestError = null;

                try {
                    response = await this.documentV2ApiService.createDocument(
                        item.orderId,
                        documentType,
                        item.config?.fileFormats,
                        undefined,
                        item.config?.documentDate,
                        item.config?.documentComment,
                        item.config?.custom?.deliveryDate,
                    );
                } catch (error) {
                    latestError = error.response?.data?.errors?.pop();
                }

                if (!response) {
                    failedItems.push({
                        orderId: item.orderId,
                        documentType,
                        errorCode: latestError?.code,
                        detail: latestError?.detail,
                    });
                }

                completed += 1;
                this.document[documentType].isReached = Math.round((completed / requestedTotal) * 100);
            }

            return {
                requested: requestedTotal,
                failed: failedItems.length,
                skipped,
                failedItems,
            };
        },

        async getOrderIdsWithExistingDocument(documentType, orderIds) {
            const criteria = new Criteria(1, null);
            criteria.addFilter(Criteria.equalsAny('orderId', orderIds));
            criteria.addFilter(Criteria.equals('documentType.technicalName', documentType));

            const documents = await this.documentRepository.search(criteria);

            return new Set(documents.map((document) => document.orderId));
        },

        /**
         * @deprecated tag:v6.9.0 - Removed with document generation v1.
         */
        getDocumentGenerationResult(response, documentType, requested) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_9_0_0',
                'sw-bulk-edit-save-modal-process.getDocumentGenerationResult() is deprecated. Removed with document generation v1.',
            );

            const generatedDocuments = response?.data?.data;

            if (!Array.isArray(generatedDocuments)) {
                throw new Error('Invalid document generation response');
            }

            const failedItems = this.getFailedDocumentGenerationItems(response?.data?.errors ?? {}, documentType);
            const failed = failedItems.length;

            return {
                requested,
                failed,
                skipped: Math.max(requested - generatedDocuments.length - failed, 0),
                failedItems,
            };
        },

        /**
         * @deprecated tag:v6.9.0 - Removed with document generation v1.
         */
        getFailedDocumentGenerationItems(errors, documentType) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_9_0_0',
                'sw-bulk-edit-save-modal-process.getFailedDocumentGenerationItems() is deprecated. Removed with document generation v1.',
            );

            return Object.entries(errors).map(([orderId, orderErrors]) => {
                const error = Array.isArray(orderErrors) ? orderErrors[0] : orderErrors;

                return {
                    orderId,
                    documentType,
                    errorCode: error?.code,
                    detail: error?.detail,
                };
            });
        },

        async deleteDocuments() {
            if (this.deleteDocumentTypes.length === 0) {
                return;
            }

            const criteria = new Criteria(1, null);
            criteria.addFilter(Criteria.equalsAny('orderId', this.selectedIds));
            criteria.addFilter(
                Criteria.equalsAny(
                    'documentType.technicalName',
                    this.deleteDocumentTypes.map((documentType) => documentType.technicalName),
                ),
            );

            const documents = await this.documentRepository.searchIds(criteria);

            if (documents.total === 0) {
                return;
            }

            const syncPayload = {
                'delete-order_document': {
                    action: 'delete',
                    entity: 'document',
                    payload: documents.data.map((id) => ({ id })),
                },
            };

            try {
                await this.syncService.sync(
                    syncPayload,
                    {},
                    {
                        'single-operation': 1,
                        'sw-language-id': Shopware.Context.api.languageId,
                    },
                );
            } catch (error) {
                const detailedErrorMessage = error.response?.data?.errors?.[0]?.detail;
                this.createNotificationError({
                    message: detailedErrorMessage ? this.truncateErrorMessage(detailedErrorMessage) : error.message,
                });

                throw error;
            }
        },

        truncateErrorMessage(detailedErrorMessage) {
            const dependentDocuments = detailedErrorMessage.split(', ');

            if (dependentDocuments.length <= this.maxDependentDocumentsToShow) {
                return detailedErrorMessage;
            }

            const remainingDependentDocuments = dependentDocuments.length - this.maxDependentDocumentsToShow;

            return `${dependentDocuments.slice(0, this.maxDependentDocumentsToShow).join(', ')}
                ... (and ${remainingDependentDocuments} more)`;
        },
    },
};
