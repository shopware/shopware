/**
 * @sw-package inventory
 */
import Criteria from 'src/core/data/criteria.data';
import type Repository from 'src/core/data/repository.data';
import { createVariantCriteria, rankParentsOfMatchingVariants, VARIANT_PARENTS_CACHE_KEY } from './variant-parent-ranking';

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

    it('shares the cached variants between pages of the same search and reloads them on a silent load', async () => {
        type CacheOptions = { cacheKey: unknown[]; forceReload: boolean };
        const search = jest.fn<Promise<unknown[]>, [Criteria, unknown, CacheOptions]>(() => Promise.resolve([]));
        const productRepository = { search } as unknown as Repository<'product'>;
        const cacheOptions = async (page: number, term: string, silent = false) => {
            const criteria = new Criteria(page, 25).setTerm(term);
            await rankParentsOfMatchingVariants(productRepository, {
                criteria,
                variantCriteria: createVariantCriteria(criteria),
                silent,
            });

            return search.mock.lastCall?.[2];
        };

        const firstPage = await cacheOptions(1, 'shirt');
        const secondPage = await cacheOptions(2, 'shirt');
        const otherTerm = await cacheOptions(1, 'jacket');
        const silentLoad = await cacheOptions(2, 'shirt', true);

        expect(firstPage?.cacheKey[0]).toBe(VARIANT_PARENTS_CACHE_KEY);
        expect(secondPage).toEqual(firstPage);
        expect(otherTerm?.cacheKey).not.toEqual(firstPage?.cacheKey);
        expect(firstPage?.forceReload).toBe(false);
        expect(silentLoad).toEqual({ ...firstPage, forceReload: true });
    });
});
