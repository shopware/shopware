/**
 * @sw-package inventory
 */

import { searchRankingPoint } from 'src/app/service/search-ranking.service';
import Criteria from 'src/core/data/criteria.data';
import swProductList from './index';

function buildCriteria(overrides = {}) {
    return swProductList.computed.productCriteria.call({
        page: 1,
        limit: 25,
        term: null,
        sortBy: 'stock',
        sortDirection: 'ASC',
        naturalSorting: false,
        filterCriteria: [],
        ...overrides,
    });
}

describe('module/sw-product/page/sw-product-list criteria', () => {
    beforeAll(() => {
        Shopware.Service().register('filterService', () => ({
            mergeWithStoredFilters: (storeKey, criteria) => criteria,
        }));
    });

    it('defaults to indexed insertion order without a redundant tie-breaker', () => {
        const criteria = buildCriteria(swProductList.data.call({ $t: (key) => key }));

        expect(criteria.sortings).toEqual([
            expect.objectContaining({ field: 'autoIncrement', order: 'DESC', naturalSorting: false }),
        ]);
    });

    it('keeps natural sorting for the product number column', () => {
        const columns = swProductList.methods.getProductColumns.call({ $t: (key) => key, currenciesColumns: [] });

        expect(columns.find((column) => column.property === 'productNumber').naturalSorting).toBe(true);
        expect(columns.some((column) => column.property === 'autoIncrement')).toBe(false);
    });

    /**
     * Sorting by stock paged non-deterministically, duplicating and skipping products.
     * @regression
     * @see https://github.com/shopware/shopware/issues/10497
     */
    it('appends a deterministic id tie-breaker when sorting by stock', () => {
        const criteria = buildCriteria({ sortBy: 'stock' });

        expect(criteria.sortings).toEqual([
            expect.objectContaining({ field: 'stock', order: 'ASC' }),
            expect.objectContaining({ field: 'id', order: 'ASC' }),
        ]);
    });

    it('appends the id tie-breaker for any other sort field', () => {
        const criteria = buildCriteria({ sortBy: 'createdAt', sortDirection: 'DESC' });

        expect(criteria.sortings).toEqual([
            expect.objectContaining({ field: 'createdAt', order: 'DESC' }),
            expect.objectContaining({ field: 'id', order: 'ASC' }),
        ]);
    });

    it('does not duplicate the id tie-breaker when already sorting by id', () => {
        const criteria = buildCriteria({ sortBy: 'id', sortDirection: 'DESC' });

        expect(criteria.sortings).toEqual([expect.objectContaining({ field: 'id', order: 'DESC' })]);
    });

    it('loads only the parent ids of the first page of matching variants when searching', async () => {
        const search = jest.fn(async (criteria, context) => {
            const variants = context?.inheritance ? [{ parentId: 'parent-id' }, { parentId: 'parent-id' }] : [];

            return Object.assign(variants, { total: variants.length });
        });
        const productCriteria = buildCriteria({ page: 2, term: 'SW10001' });
        productCriteria.addAssociation('cover.media');

        await swProductList.methods.getList.call({
            storeKey: 'grid.filter.product',
            productCriteria,
            term: 'SW10001',
            adminEsEnable: true,
            entitySearchable: true,
            freshSearchTerm: false,
            productTypes: ['physical', 'digital'],
            normalizeCategoryFilters: (filters) => filters,
            productRepository: { search },
            currencyRepository: { search: jest.fn(async () => []) },
        });

        const [variantCriteria] = search.mock.calls[0];
        expect(variantCriteria.page).toBe(1);
        expect(variantCriteria.sortings).toEqual([]);
        expect(variantCriteria.associations).toEqual([]);
        expect(variantCriteria.totalCountMode).toBe(0);
        expect(variantCriteria.fields).toEqual(['parentId']);
        expect(variantCriteria.includes).toEqual({ product: ['id', 'parentId'] });

        const [listCriteria] = search.mock.calls[1];
        expect(listCriteria.page).toBe(2);
        expect(listCriteria.hasAssociation('cover')).toBe(true);
        expect(listCriteria.queries).toContainEqual({
            score: searchRankingPoint.HIGH_SEARCH_RANKING,
            query: Criteria.equalsAny('id', ['parent-id']),
        });
    });

    it('reuses the variant parent ids across pages of the same search', async () => {
        const search = jest.fn(async () => Object.assign([], { total: 0 }));
        const variantCacheOptions = async (page, term, freshSearchTerm = false) => {
            search.mockClear();

            await swProductList.methods.getList.call({
                storeKey: 'grid.filter.product',
                productCriteria: buildCriteria({ page, term }),
                term,
                adminEsEnable: true,
                entitySearchable: true,
                freshSearchTerm,
                productTypes: ['physical', 'digital'],
                normalizeCategoryFilters: (filters) => filters,
                productRepository: { search },
                currencyRepository: { search: jest.fn(async () => []) },
            });

            return search.mock.calls[0][2];
        };

        const firstPage = await variantCacheOptions(1, 'SW10001', true);
        const secondPage = await variantCacheOptions(2, 'SW10001');
        const otherTerm = await variantCacheOptions(1, 'SW20002');

        expect(firstPage).toEqual(expect.objectContaining({ ttl: expect.any(Number) }));
        expect(secondPage.cacheKey).toEqual(firstPage.cacheKey);
        expect(otherTerm.cacheKey).not.toEqual(firstPage.cacheKey);
    });

    it('reloads the variant parent ids on the first search of a page visit only', async () => {
        const search = jest.fn(async () => Object.assign([], { total: 0 }));
        const visit = {
            storeKey: 'grid.filter.product',
            term: 'SW10001',
            adminEsEnable: true,
            entitySearchable: true,
            freshSearchTerm: false,
            hasLoadedVariantParents: false,
            productTypes: ['physical', 'digital'],
            normalizeCategoryFilters: (filters) => filters,
            productRepository: { search },
            currencyRepository: { search: jest.fn(async () => []) },
        };
        const variantCacheOptions = async (context, page) => {
            search.mockClear();
            context.productCriteria = buildCriteria({ page, term: 'SW10001' });

            await swProductList.methods.getList.call(context);

            return search.mock.calls[0][2];
        };

        expect((await variantCacheOptions(visit, 1)).forceReload).toBe(true);
        expect((await variantCacheOptions(visit, 2)).forceReload).toBe(false);
        expect((await variantCacheOptions({ ...visit, hasLoadedVariantParents: false }, 1)).forceReload).toBe(true);
    });
});
