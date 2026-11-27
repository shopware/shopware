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
    const mediaIds: (string | null | undefined)[] = [
        document.translated?.mediaId,
        document.mediaId,
        ...(document.translations ?? []).map((translation) => translation.mediaId),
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

    parentDocuments.forEach((parentDocument) => {
        const mediaIds = getMediaIds(parentDocument);
        const match = documents.find((document) => getMediaIds(document).some((mediaId) => mediaIds.includes(mediaId)));
        if (match) {
            matches.set(parentDocument.id, match);
        }
    });

    return matches;
}

/**
 * Adds the parent documents without a match to the variant's documents, at their place in the parent's order.
 *
 * @private
 */
export function placeRemovedDocuments(
    documents: Entity<'product_document'>[],
    parentDocuments: Entity<'product_document'>[],
    matches: Map<string, Entity<'product_document'>>,
): Entity<'product_document'>[] {
    const grid = [...documents];
    let lastIndex = -1;

    parentDocuments.forEach((parentDocument, parentIndex) => {
        const match = matches.get(parentDocument.id);
        if (match) {
            lastIndex = Math.max(lastIndex, grid.indexOf(match));
            return;
        }

        if (lastIndex < 0) {
            const nextMatch = parentDocuments
                .slice(parentIndex + 1)
                .map((next) => matches.get(next.id))
                .find(Boolean);
            lastIndex = nextMatch ? grid.indexOf(nextMatch) : grid.length;
        } else {
            lastIndex += 1;
        }

        grid.splice(lastIndex, 0, parentDocument);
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
