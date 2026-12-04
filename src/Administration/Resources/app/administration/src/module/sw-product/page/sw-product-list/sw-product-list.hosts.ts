/**
 * @sw-package inventory
 *
 * @experimental stableVersion:v6.9.0 feature:ADMIN_COMPOSITION_API_EXTENSION_SYSTEM
 */
import { useEntityListingHost } from 'src/app/composables/hosts/entity-hosts';
import type { EntityListingHost } from 'src/app/composables/hosts/entity-hosts';

/**
 * The hosts of the product list, as an override reads them:
 *
 * ```ts
 * const { productListing } = useSwPreviousState<SwProductListHosts>();
 * productListing.deletion.modify((request) => { … });
 * ```
 *
 * @public
 */
export type SwProductListHosts = {
    productListing: EntityListingHost;
};

/**
 * The `setup()` of `sw-product-list`: creates the page's hosts.
 *
 * @private
 */
export function setupProductListHosts(): SwProductListHosts {
    return {
        productListing: useEntityListingHost('productListing', {
            repository: Shopware.Service('repositoryFactory').create('product'),
        }),
    };
}
