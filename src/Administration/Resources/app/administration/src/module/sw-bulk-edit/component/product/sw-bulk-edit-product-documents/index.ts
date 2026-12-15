/**
 * @sw-package inventory
 */
import useSnackbar from 'src/app/composables/use-snackbar';
import useNotification from 'src/app/composables/use-notification';
import type { DocumentUploadRules } from 'src/module/sw-product/component/sw-product-document-form/sw-product-document-edit-modal';
import {
    createProductDocument,
    type DocumentUploadResult,
    getDocumentFileName,
    getDocumentFileSize,
    getDocumentMedia,
    getDocumentUploadRules,
    isAllowedDocumentFile,
} from 'src/module/sw-product/component/sw-product-document-form/product-document.helper';
import template from './sw-bulk-edit-product-documents.html.twig';
import './sw-bulk-edit-product-documents.scss';

const { Context, Store, Utils } = Shopware;

/**
 * Lists the documents a bulk edit adds to or puts on the selected products.
 *
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: [
        'repositoryFactory',
        'fileValidationService',
        'mediaDefaultFolderService',
    ],

    emits: ['update:applyToVariantCopies'],

    props: {
        changeType: {
            type: String,
            required: false,
            default: 'overwrite',
        },

        disabled: {
            type: Boolean,
            required: false,
            default: false,
        },

        productsWithDocumentsCount: {
            type: Number as PropType<number | null>,
            required: false,
            default: null,
        },

        isVariant: {
            type: Boolean,
            required: false,
            default: false,
        },

        hasVariantCopies: {
            type: Boolean,
            required: false,
            default: false,
        },

        applyToVariantCopies: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    data() {
        return {
            showUploadModal: false,
            showMediaModal: false,
            mediaFolderId: undefined as string | null | undefined,
        };
    },

    computed: {
        documents(): EntityCollection<'product_document'> {
            return Store.get('swProductDetail').product.documents as EntityCollection<'product_document'>;
        },

        documentRepository() {
            return this.repositoryFactory.create('product_document');
        },

        mediaRepository() {
            return this.repositoryFactory.create('media');
        },

        isClear(): boolean {
            return this.changeType === 'clear';
        },

        isSystemDefaultLanguage(): boolean {
            return Store.get('context').isSystemDefaultLanguage;
        },

        /** Adding files never touches the variants' copies, so the option only matters for overwrite and clear. */
        showVariantOption(): boolean {
            return this.hasVariantCopies && this.changeType !== 'add';
        },

        hintText(): string {
            if (this.isClear) {
                return '';
            }

            return this.changeType === 'add'
                ? this.$t('sw-bulk-edit.product.documents.hintAdd')
                : this.$t('sw-bulk-edit.product.documents.hintOverwrite');
        },

        bannerText(): string {
            if (this.isClear) {
                return this.isVariant
                    ? this.$t('sw-bulk-edit.product.documents.bannerClearVariants')
                    : this.$t('sw-bulk-edit.product.documents.bannerClear');
            }

            if (this.changeType === 'overwrite' && this.productsWithDocumentsCount) {
                return this.$t(
                    'sw-bulk-edit.product.documents.bannerOverwrite',
                    { count: this.productsWithDocumentsCount },
                    this.productsWithDocumentsCount,
                );
            }

            return '';
        },

        uploadRules(): DocumentUploadRules {
            return getDocumentUploadRules(this.fileValidationService.extensionByType);
        },

        uploadHint(): string {
            return this.$t('sw-product.documentForm.uploadHint', {
                extensions: this.uploadRules.allowedExtensions.join(', ').toUpperCase(),
                size: Utils.format.fileSize(this.uploadRules.maxFileSize),
            });
        },
    },

    created() {
        void this.createdComponent();
    },

    methods: {
        async createdComponent() {
            try {
                this.mediaFolderId = await this.mediaDefaultFolderService.getDefaultFolderId('product_document');
            } catch {
                this.mediaFolderId = null;
            }
        },

        getTitleError(document: Entity<'product_document'>): { code: string; detail: string } | null {
            return document.title?.trim()
                ? null
                : { code: 'PRODUCT_DOCUMENT_NAME_REQUIRED', detail: this.$t('sw-product.documentForm.errorNameRequired') };
        },

        getFileInfo(document: Entity<'product_document'>): string {
            return [
                getDocumentFileName(document),
                getDocumentMedia(document)?.fileExtension?.toUpperCase(),
                getDocumentFileSize(document),
            ]
                .filter(Boolean)
                .join(' · ');
        },

        async onUploadFinished({ targetId, successAmount = 1, totalAmount = 1 }: DocumentUploadResult): Promise<void> {
            try {
                const media = await this.mediaRepository.get(targetId, Context.api);
                if (media) {
                    const documentCount = this.documents.length;
                    this.addDocuments([media]);
                    if (this.documents.length > documentCount && successAmount === totalAmount) {
                        this.showUploadModal = false;
                    }
                }
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-product.documentForm.errorLoadMedia'),
                });
            }
        },

        addDocuments(mediaItems: Entity<'media'>[]): void {
            mediaItems
                .filter((media) => this.isValidMedia(media))
                .forEach((media) => {
                    this.documents.add(createProductDocument(this.documentRepository, this.documents, media));
                });
            this.showMediaModal = false;
        },

        isValidMedia(media: Entity<'media'>): boolean {
            const isAllowedFile = isAllowedDocumentFile(media, this.uploadRules);
            const isDuplicate = this.documents.some((document) => document.mediaId === media.id);
            if (isAllowedFile && !isDuplicate) {
                return true;
            }

            useSnackbar().addSnackbar({
                variant: 'error',
                message: isAllowedFile ? this.$t('sw-product.documentForm.errorDocumentDuplicated') : this.uploadHint,
            });
            return false;
        },

        removeDocument(document: Entity<'product_document'>): void {
            this.documents.remove(document.id);
            this.documents.forEach((item, index) => {
                item.position = index;
            });
        },
    },
});
