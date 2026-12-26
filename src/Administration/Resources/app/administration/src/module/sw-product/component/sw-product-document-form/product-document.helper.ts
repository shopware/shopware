/**
 * @sw-package inventory
 */
import { reactive } from 'vue';
import type EntityFactory from 'src/core/data/entity-factory.data';
import type Repository from 'src/core/data/repository.data';

const { cloneDeep, pick } = Shopware.Utils.object;

const documentCopyFields = [
    'position',
    'title',
    'mediaId',
    'customFields',
    'translated',
] as const;

const translationCopyFields = [
    'languageId',
    'mediaId',
    'title',
    'customFields',
] as const;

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

/** @private */
export function getSavedDocumentValues(document: Entity<'product_document'>): {
    mediaId?: string | null;
    title?: string | null;
} {
    const values = document.isNew() ? document.translated : document.getOrigin().translated;

    return { mediaId: values?.mediaId, title: values?.title };
}

function getMediaIds(document: Entity<'product_document'>): string[] {
    // `translated` has the current file; the saved translation of the current language keeps the old one until saving.
    const mediaIds: (string | null | undefined)[] = [
        document.translated?.mediaId,
        ...(document.translations ?? [])
            .filter(({ languageId }) => languageId !== Shopware.Context.api.languageId)
            .map(({ mediaId }) => mediaId),
    ];

    return mediaIds.filter((mediaId): mediaId is string => !!mediaId);
}

/**
 * Maps each parent document ID to the variant document that uses one of its files.
 *
 * @private
 */
export function matchParentDocuments(
    parentDocuments: Entity<'product_document'>[],
    documents: Entity<'product_document'>[],
): Map<string, Entity<'product_document'>> {
    const matches = new Map<string, Entity<'product_document'>>();
    const documentMediaIds = documents.map((document) => ({ document, mediaIds: getMediaIds(document) }));

    parentDocuments.forEach((parentDocument) => {
        const mediaIds = getMediaIds(parentDocument);
        const match = documentMediaIds.find((entry) =>
            entry.mediaIds.some((mediaId) => mediaIds.includes(mediaId)),
        )?.document;
        if (match) {
            matches.set(parentDocument.id, match);
        }
    });

    return matches;
}

/**
 * Adds the removed parent documents to the variant's documents, each at its index in the parent's list.
 * The index counts only rows of parent documents, so the variant's own documents don't shift it.
 *
 * @private
 */
export function placeRemovedDocuments(
    documents: Entity<'product_document'>[],
    parentDocuments: Entity<'product_document'>[],
    removedParentDocumentIds: Set<string>,
    matchedDocumentIds: Set<string>,
): Entity<'product_document'>[] {
    const grid = [...documents];
    parentDocuments.forEach((parentDocument, index) => {
        if (!removedParentDocumentIds.has(parentDocument.id)) {
            return;
        }

        const nextParentRow = grid.filter(({ id }) => matchedDocumentIds.has(id) || removedParentDocumentIds.has(id))[index];
        grid.splice(nextParentRow ? grid.indexOf(nextParentRow) : grid.length, 0, parentDocument);
    });

    return grid;
}

/**
 * Clones a document with its translations to the given product.
 *
 * @private
 */
export function cloneDocumentToProduct(
    source: Entity<'product_document'>,
    productId: string,
    documentRepository: Repository<'product_document'>,
    entityFactory: EntityFactory,
): Entity<'product_document'> {
    const document = documentRepository.create(Shopware.Context.api);
    Object.assign(document, cloneDeep(pick(source, documentCopyFields)), { productId });
    source.translations?.forEach((sourceTranslation) => {
        const translation = entityFactory.create(
            'product_document_translation',
            null,
            Shopware.Context.api,
        ) as Entity<'product_document_translation'>;
        Object.assign(translation, cloneDeep(pick(sourceTranslation, translationCopyFields)), {
            productDocumentId: document.id,
            media: sourceTranslation.media,
        });
        document.translations.add(translation);
    });

    return document;
}
