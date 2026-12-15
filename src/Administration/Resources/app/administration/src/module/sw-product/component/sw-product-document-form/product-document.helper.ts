/**
 * @sw-package inventory
 */
import { reactive } from 'vue';
import type Repository from 'src/core/data/repository.data';
import type { DocumentUploadRules } from './sw-product-document-edit-modal';

/** @private */
export type DocumentUploadResult = { targetId: EntityKey<'media'>; successAmount?: number; totalAmount?: number };

const documentExtensions = [
    'pdf',
    'docx',
    'jpg',
    'jpeg',
    'png',
];

const documentMaxFileSize = 20 * 1024 * 1024;

const selectedMedia = reactive(new WeakMap<Entity<'product_document'>, Entity<'media'>>());

/** @private */
export function getDocumentMedia(document: Entity<'product_document'>): Entity<'media'> | undefined {
    const mediaId = document.translated?.mediaId;
    return (
        selectedMedia.get(document) ?? document.translations?.find((translation) => translation.mediaId === mediaId)?.media
    );
}

/** @private */
export function setDocumentMedia(document: Entity<'product_document'>, media: Entity<'media'> | null): void {
    if (media) {
        selectedMedia.set(document, media);
    } else {
        selectedMedia.delete(document);
    }
}

/**
 * A new document for the media, placed after the documents the list already holds.
 *
 * @private
 */
export function createProductDocument(
    repository: Repository<'product_document'>,
    documents: EntityCollection<'product_document'>,
    media: Entity<'media'>,
): Entity<'product_document'> {
    const document = repository.create(Shopware.Context.api);
    document.mediaId = media.id;
    document.title = media.fileName ?? '';
    document.translated = { title: document.title, mediaId: media.id };
    document.position = Math.max(-1, ...documents.map((item) => item.position ?? -1)) + 1;
    setDocumentMedia(document, media);

    return document;
}

/** @private */
export function getSavedDocumentValues(document: Entity<'product_document'>): {
    mediaId?: string | null;
    title?: string | null;
} {
    const values = document.isNew() ? document.translated : document.getOrigin().translated;

    return { mediaId: values?.mediaId, title: values?.title };
}

/**
 * File types and size a product document may have, with the MIME types the upload field accepts.
 *
 * @private
 */
export function getDocumentUploadRules(extensionByType: Record<string, string[]>): DocumentUploadRules {
    const mimeTypes = Object.entries(extensionByType);
    const allowedMimeTypesByExtension = Object.fromEntries(
        documentExtensions.map((extension) => [
            extension,
            mimeTypes.filter(([, extensions]) => extensions.includes(extension)).map(([mimeType]) => mimeType),
        ]),
    );

    return {
        allowedExtensions: documentExtensions,
        allowedMimeTypesByExtension,
        maxFileSize: documentMaxFileSize,
        fileAccept: [...new Set(Object.values(allowedMimeTypesByExtension).flat())].join(','),
    };
}

/** @private */
export function isAllowedDocumentFile(
    media: Entity<'media'>,
    { allowedExtensions, maxFileSize }: DocumentUploadRules,
): boolean {
    const extension = media.fileExtension?.toLowerCase() ?? '';
    return allowedExtensions.includes(extension) && (media.fileSize ?? Infinity) <= maxFileSize;
}

/** @private */
export function getDocumentFileName(document: Entity<'product_document'>): string {
    const media = getDocumentMedia(document);
    return media?.fileName ? [media.fileName, media.fileExtension].filter(Boolean).join('.') : '';
}

/** @private */
export function getDocumentFileSize(document: Entity<'product_document'>): string {
    const fileSize = getDocumentMedia(document)?.fileSize;
    return typeof fileSize === 'number' ? Shopware.Utils.format.fileSize(fileSize) : '';
}
