/**
 * @sw-package inventory
 */
import Criteria from 'src/core/data/criteria.data';
import type Repository from 'src/core/data/repository.data';
import { searchRankingPoint } from 'src/app/service/search-ranking.service';

const { HIGH_SEARCH_RANKING } = searchRankingPoint as { HIGH_SEARCH_RANKING: number };

/**
 * The criteria of the search for the variants that match the product listing's search term,
 * copied from the listing's criteria before they are limited to main products.
 *
 * @private
 */
export function createVariantCriteria(criteria: Criteria): Criteria {
    const variantCriteria = Shopware.Utils.object.cloneDeep(criteria).setPage(1);
    variantCriteria.resetSorting();
    variantCriteria.associations = [];
    variantCriteria.setTotalCountMode(0);
    variantCriteria.addFields('parentId');
    variantCriteria.addIncludes({ product: ['id', 'parentId'] });

    return variantCriteria.addFilter(Criteria.not('AND', [Criteria.equals('product.parentId', null)]));
}

/**
 * Ranks the main products whose variants match the search term higher in the listing's `criteria`,
 * so that the listing also finds products by their variants.
 *
 * @private
 */
export async function rankParentsOfMatchingVariants(
    productRepository: Repository<'product'>,
    { criteria, variantCriteria }: { criteria: Criteria; variantCriteria: Criteria },
): Promise<void> {
    const variants = await productRepository.search(variantCriteria, { ...Shopware.Context.api, inheritance: true });
    if (variants.length === 0) return;

    // The variant criteria only find variants, and every variant has a parent.
    const parentIds = [...new Set(Array.from(variants, (variant) => variant.parentId as string))];
    criteria.addQuery(Criteria.equalsAny('id', parentIds), HIGH_SEARCH_RANKING);
}
