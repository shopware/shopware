import type {
    ContentSystemElementTypeSlot,
    ContentSystemElementTypeSpecification,
} from 'src/core/service/api/content-system-element-type.api.service';

/**
 * Resolve an explicit Administration snippet reference while retaining the authored fallback.
 *
 * @private
 * @sw-package discovery
 */
export function translateContentSystemText(
    key: unknown,
    fallback: string,
    exists: (key: string) => boolean,
    translate: (key: string) => string,
): string {
    if (typeof key !== 'string' || key.length === 0 || !exists(key)) {
        return fallback;
    }

    const translated = translate(key);

    return translated || fallback;
}

/**
 * Title of the collection property the storefront repeats a slot over, its key when it declares no title.
 *
 * @private
 * @returns `null` for a slot the storefront renders once
 */
export function getRepeatedSlotCollectionTitle(
    type: Pick<ContentSystemElementTypeSpecification, 'properties'> | null | undefined,
    slot: Pick<ContentSystemElementTypeSlot, 'repeat'> | undefined,
    exists: (key: string) => boolean,
    translate: (key: string) => string,
): string | null {
    const over = slot?.repeat?.over;

    if (!over) {
        return null;
    }

    const property = type?.properties?.[over];

    return translateContentSystemText(property?.titleSnippet, property?.title || over, exists, translate);
}
