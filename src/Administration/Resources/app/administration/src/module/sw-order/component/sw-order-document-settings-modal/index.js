import template from './sw-order-document-settings-modal.html.twig';
import './sw-order-document-settings-modal.scss';

const { Mixin, Utils } = Shopware;
const { isEmpty } = Utils.types;

/**
 * @sw-package after-sales
 * @deprecated tag:v6.9.0 - Removed with document generation v1.
 */
export default {
    template,

    deprecated: {
        version: 'v6.9.0.0',
        comment: 'Removed with document generation v1.',
    },

    inject: ['numberRangeService', 'repositoryFactory'],

    emits: [
        'loading-document',
        'document-create',
        'preview-show',
        'page-leave-confirm',
        'page-leave',
    ],

    mixins: [Mixin.getByName('notification')],

    props: {
        order: {
            type: Object,
            required: true,
        },
        currentDocumentType: {
            type: Object,
            required: true,
        },
        isLoadingDocument: {
            type: Boolean,
            required: true,
        },
        isLoadingPreview: {
            type: Boolean,
            required: true,
        },
    },

    data() {
        return {
            showModal: false,
            selectedDocumentFile: null,
            uploadDocument: false,
            documentConfig: {
                custom: {},
                documentNumber: '',
                documentComment: '',
                documentDate: '',
            },
            documentNumberPreview: false,
            features: {
                uploadFileSizeLimit: 52428800,
                fileAcceptTypes: 'application/pdf',
            },
            showMediaModal: false,
        };
    },

    computed: {
        /**
         * Test orders get their document numbers from the order number on the server,
         * so the modal neither previews nor reserves a number from the number range.
         */
        isTestOrder() {
            return !!this.order?.isTest;
        },

        documentNumberHint() {
            return this.isTestOrder ? this.$t('sw-order.documentModal.hintTestOrderDocumentNumber') : null;
        },

        invalidInput() {
            return (
                (!this.isTestOrder && !this.documentConfig?.documentNumber) ||
                !this.documentConfig?.documentDate ||
                !this.documentPreconditionsFulfilled
            );
        },

        documentNumberErrorMessage() {
            if (!this.isTestOrder && !this.documentConfig?.documentNumber) {
                return {
                    detail: this.$t('global.notification.notificationSaveErrorMessageRequiredField'),
                };
            }

            return null;
        },

        documentPreconditionsFulfilled() {
            // can be overwritten in extending component
            return true;
        },

        modalTitle() {
            if (this.currentDocumentType) {
                const documentTypeName = this.currentDocumentType?.translated?.name || this.currentDocumentType?.name;
                return `${this.$t('sw-order.documentModal.modalTitle')} - ${documentTypeName}`;
            }

            return this.$t('sw-order.documentModal.modalTitle');
        },

        mediaRepository() {
            return this.repositoryFactory.create('media');
        },

        // XML content has no HTML preview (NEXT-40492)
        htmlPreviewDisabled() {
            return this.currentDocumentType?.technicalName?.startsWith('zugferd_') ?? false;
        },

        documentNumber: {
            get() {
                return String(this.documentConfig.documentNumber);
            },
            set(value) {
                this.documentConfig.documentNumber = value;
            },
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        async createdComponent() {
            if (!this.isTestOrder) {
                this.documentConfig.documentNumber = await this.reserveDocumentNumber(true);
                this.documentNumberPreview = this.documentConfig.documentNumber;
            }

            this.documentConfig.documentDate = new Date().toISOString();
        },

        async onCreateDocument(additionalAction = false) {
            this.$emit('loading-document');

            if (this.invalidInput) {
                return;
            }

            if (!this.isTestOrder && this.documentNumberPreview === this.documentConfig.documentNumber) {
                const documentNumber = await this.reserveDocumentNumber(false);

                if (documentNumber !== this.documentConfig.documentNumber) {
                    this.createNotificationInfo({
                        message: this.$t('sw-order.documentCard.info.DOCUMENT__NUMBER_WAS_CHANGED'),
                    });
                }

                this.documentConfig.documentNumber = documentNumber;
            }

            await this.addAdditionalInformationToDocument();
            this.callDocumentCreate(additionalAction);
        },

        callDocumentCreate(additionalAction, referencedDocumentId = null) {
            this.$emit(
                'document-create',
                this.documentConfig,
                additionalAction,
                referencedDocumentId,
                this.uploadDocument ? this.selectedDocumentFile : null,
            );
        },

        async reserveDocumentNumber(isPreview) {
            let technicalName = this.currentDocumentType.technicalName;
            if (technicalName?.startsWith('zugferd_')) {
                technicalName = 'invoice';
            }

            const { number } = await this.numberRangeService.reserve(
                `document_${technicalName}`,
                this.order.salesChannelId,
                isPreview,
            );

            return number;
        },

        addAdditionalInformationToDocument() {
            // override in specific document-settings-modals to add additional data to your document
        },

        onPreview(fileType = 'pdf') {
            this.$emit('preview-show', { ...this.documentConfig, fileTypes: [fileType] }, fileType);
        },

        onConfirm() {
            this.$emit('page-leave-confirm');
        },

        onCancel() {
            this.$emit('page-leave');
        },

        openMediaModal() {
            this.showMediaModal = true;
        },

        closeMediaModal() {
            this.showMediaModal = false;
        },

        async onAddMediaFromLibrary(media) {
            if (isEmpty(media)) {
                return;
            }

            this.validateFile(media[0]);
        },

        successfulUploadFromUrl(res) {
            this.mediaRepository.get(res.targetId).then((response) => {
                this.validateFile(response);
            });
        },

        validateFile(response) {
            if (this.$refs.fileInput.checkFileSize(response) && this.$refs.fileInput.checkFileType(response)) {
                this.selectedDocumentFile = response;
                this.documentConfig.documentMediaFileId = response.id;
            }
        },

        removeCustomDocument() {
            this.documentConfig.documentMediaFileId = null;
            this.selectedDocumentFile = null;
            this.sourceDocument = null;
        },

        onAddDocument(data) {
            this.selectedDocumentFile = data[0];
        },
    },
};
