/**
 * @sw-package inventory
 */
import Criteria from 'src/core/data/criteria.data';
import type Repository from 'src/core/data/repository.data';
import { createVariantCriteria, rankParentsOfMatchingVariants } from './variant-parent-ranking';

describe('module/sw-product/page/sw-product-list/variant-parent-ranking', () => {
    /** @characterization */
    it('ranks no product higher when no variant matches the search term', async () => {
        const criteria = new Criteria(1, 25).setTerm('shirt');
        const productRepository = { search: () => Promise.resolve([]) } as unknown as Repository<'product'>;

        await rankParentsOfMatchingVariants(productRepository, {
            criteria,
            variantCriteria: createVariantCriteria(criteria),
        });

        expect(criteria.queries).toEqual([]);
    });

    it('ranks the parents of the matching variants higher, each once', async () => {
        const criteria = new Criteria(1, 25).setTerm('shirt');
        const variants = [{ parentId: 'shirt-id' }, { parentId: 'shirt-id' }, { parentId: 'jacket-id' }];
        const productRepository = { search: () => Promise.resolve(variants) } as unknown as Repository<'product'>;

        await rankParentsOfMatchingVariants(productRepository, {
            criteria,
            variantCriteria: createVariantCriteria(criteria),
        });

        expect(criteria.queries).toEqual([
            expect.objectContaining({ query: Criteria.equalsAny('id', ['shirt-id', 'jacket-id']) }),
        ]);
    });
});
