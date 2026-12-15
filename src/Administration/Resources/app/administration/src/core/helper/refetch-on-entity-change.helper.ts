/**
 * @sw-package framework
 */

/**
 * Calls `refetch` when apps report changes to `entity`. Returns a function that stops listening.
 *
 * @private
 */
export function refetchOnEntityChange(entity: string, refetch: () => Promise<void>): () => void {
    return Shopware.Service('entityChangeService').subscribe(entity, () => {
        void refetch();
    });
}
