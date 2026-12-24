/**
 * @sw-package inventory
 */
import useSnackbar from 'src/app/composables/use-snackbar';
import useNotification from 'src/app/composables/use-notification';
import template from './sw-bulk-edit-product-documents.html.twig';
import './sw-bulk-edit-product-documents.scss';

const { Context, Store, Utils } = Shopware;

type DocumentUploadSettings = {
    allowedExtensions: string[];
    allowedMimeTypesByExtension: Record<string, string[]>;
    maxFileSize: number;
};

type DocumentUploadRules = DocumentUploadSettings & { fileAccept: string };

type DocumentUploadResult = { targetId: EntityKey<'media'>; successAmount?: number; totalAmount?: number };

/**
 * Lists the documents a bulk edit adds to or puts on the selected products.
 *
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: [
        'repositoryFactory',
        'productDocumentApiService',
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

        isInherited: {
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
            uploadSettings: null as DocumentUploadSettings | null,
            mediaByDocumentId: {} as Record<string, Entity<'media'>>,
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

        variantOptionLabel(): string {
            return this.isClear
                ? this.$t('sw-product.documentForm.removeFromVariants')
                : this.$t('sw-product.documentForm.applyToVariants');
        },

        variantOptionHelpText(): string {
            return this.isClear
                ? this.$t('sw-product.documentForm.removeFromVariantsHelp')
                : this.$t('sw-bulk-edit.product.documents.applyToVariantsHelp');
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
                if (!this.isSystemDefaultLanguage && !this.isInherited) {
                    return this.$t('sw-bulk-edit.product.documents.bannerClearLanguage');
                }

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
            if (!this.uploadSettings) {
                return {
                    allowedExtensions: [],
                    allowedMimeTypesByExtension: {},
                    maxFileSize: Number.POSITIVE_INFINITY,
                    fileAccept: '*/*',
                };
            }

            return {
                ...this.uploadSettings,
                fileAccept: [...new Set(Object.values(this.uploadSettings.allowedMimeTypesByExtension).flat())].join(','),
            };
        },

        uploadHint(): string {
            if (!this.uploadSettings) {
                return '';
            }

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
        async createdComponent(): Promise<void> {
            await Promise.all([this.loadMediaFolderId(), this.loadUploadSettings()]);
        },

        async loadMediaFolderId(): Promise<void> {
            try {
                this.mediaFolderId = await this.mediaDefaultFolderService.getDefaultFolderId('product_document');
            } catch {
                this.mediaFolderId = null;
            }
        },

        async loadUploadSettings(): Promise<void> {
            try {
                this.uploadSettings = await this.productDocumentApiService.getUploadSettings();
            } catch {
                this.uploadSettings = null;
            }
        },

        getTitleError(document: Entity<'product_document'>): { code: string; detail: string } | null {
            return document.title?.trim()
                ? null
                : { code: 'PRODUCT_DOCUMENT_NAME_REQUIRED', detail: this.$t('sw-product.documentForm.errorNameRequired') };
        },

        getFileInfo(document: Entity<'product_document'>): string {
            const media =
                this.mediaByDocumentId[document.id] ??
                document.translations?.find(({ mediaId }) => mediaId === document.mediaId)?.media;
            if (!media) {
                return '';
            }

            return [
                [media.fileName, media.fileExtension].filter(Boolean).join('.'),
                media.fileExtension?.toUpperCase(),
                typeof media.fileSize === 'number' ? Utils.format.fileSize(media.fileSize) : '',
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
                    const document = this.documentRepository.create(Context.api);
                    document.mediaId = media.id;
                    document.title = media.fileName ?? '';
                    document.translated = { title: document.title, mediaId: media.id };
                    document.position = Math.max(-1, ...this.documents.map((item) => item.position ?? -1)) + 1;
                    this.mediaByDocumentId[document.id] = media;
                    this.documents.add(document);
                });
            this.showMediaModal = false;
        },

        isValidMedia(media: Entity<'media'>): boolean {
            const { allowedExtensions, maxFileSize } = this.uploadRules;
            const extension = media.fileExtension?.toLowerCase() ?? '';
            const isAllowedFile =
                !this.uploadSettings ||
                (allowedExtensions.includes(extension) && (media.fileSize ?? Infinity) <= maxFileSize);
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
