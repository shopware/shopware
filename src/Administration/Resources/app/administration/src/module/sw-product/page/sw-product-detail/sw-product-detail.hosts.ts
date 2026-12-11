/**
 * @sw-package inventory
 *
 * @experimental stableVersion:v6.9.0 feature:ADMIN_COMPOSITION_API_EXTENSION_SYSTEM
 */
import { useEntityDetailHost } from 'src/app/composables/hosts/entity-hosts';
import type { EntityDetailHost } from 'src/app/composables/hosts/entity-hosts';

/**
 * The hosts of the product detail page, as an override reads them:
 *
 * ```ts
 * const { productDetail } = useSwPreviousState<SwProductDetailHosts>();
 * productDetail.criteria.modify((criteria) => criteria.addAssociation('warehouses'));
 * ```
 *
 * @public
 */
export type SwProductDetailHosts = {
    productDetail: EntityDetailHost<'product'>;
};

/**
 * The `setup()` of `sw-product-detail`: creates the page's hosts. The save step is passed by the
 * page itself, because it saves more than the product.
 *
 * @private
 */
export function setupProductDetailHosts(): SwProductDetailHosts {
    return {
        productDetail: useEntityDetailHost<'product'>('productDetail'),
    };
}
