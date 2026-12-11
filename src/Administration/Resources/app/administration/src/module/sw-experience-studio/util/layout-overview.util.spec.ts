import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import {
    countByView,
    filterByView,
    getAvailableViews,
    getDefaultSort,
    isLayoutOverviewSortField,
    isLayoutOverviewView,
    listItems,
    searchByName,
    sortItems,
} from './layout-overview.util';

function item(overrides: Partial<ContentSystemLayoutOverviewItem>): ContentSystemLayoutOverviewItem {
    return {
        id: overrides.name ?? 'layout',
        name: 'Layout',
        kind: 'product',
        status: 'published',
        lastEditedAt: '2026-12-01T10:00:00.000+00:00',
        createdAt: '2026-11-01T10:00:00.000+00:00',
        usage: 1,
        assignedCount: 1,
        unused: false,
        default: false,
        defaultSalesChannels: [],
        ...overrides,
    };
}

const names = (items: ContentSystemLayoutOverviewItem[]) => items.map((entry) => entry.name);

/**
 * The behaviour is agreed in specs/content/experience-studio/layout-overview.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/util/layout-overview.util', () => {
    const productDetail = item({ name: 'Product Detail', kind: 'product', usage: 187 });
    const category = item({ name: 'Category', kind: 'category', usage: 12 });
    const summerSale = item({ name: 'Summer sale', kind: 'landing_page', usage: null });
    const blogPost = item({ name: 'Blog post', kind: null, usage: null });

    /** @behavior */
    it('lists each layout in All and in the view of its kind @spec:ES-OVERVIEW-001', () => {
        const items = [productDetail, category, summerSale];

        expect(countByView(items).all).toBe(3);
        expect(names(filterByView(items, 'all'))).toEqual(['Product Detail', 'Category', 'Summer sale']);
        expect(names(filterByView(items, 'product'))).toEqual(['Product Detail']);
        expect(names(filterByView(items, 'category'))).toEqual(['Category']);
        expect(names(filterByView(items, 'landing_page'))).toEqual(['Summer sale']);
    });

    /** @behavior */
    it('lists a layout without a kind only in All @spec:ES-OVERVIEW-036', () => {
        const items = [
            productDetail,
            category,
            summerSale,
            blogPost,
        ];
        const counts = countByView(items);

        expect(counts.all).toBe(4);
        expect(names(filterByView(items, 'all'))).toContain('Blog post');
        expect(blogPost.kind).toBeNull();
        expect(blogPost.usage).toBeNull();
        expect(counts.product).toBe(1);
        expect(counts.category).toBe(1);
        expect(counts.landing_page).toBe(1);
        expect(names(filterByView(items, 'unused'))).not.toContain('Blog post');
    });

    /** @behavior */
    it('has the view Unused only while an item is unused @spec:ES-OVERVIEW-002', () => {
        const usedItems = [productDetail, category, summerSale];

        expect(getAvailableViews(usedItems)).toEqual([
            'all',
            'product',
            'category',
            'landing_page',
        ]);

        const items = [...usedItems, item({ name: 'Product Detail Old', usage: 0, unused: true })];

        expect(getAvailableViews(items)).toEqual([
            'all',
            'product',
            'category',
            'landing_page',
            'unused',
        ]);
        expect(countByView(items).unused).toBe(1);
        expect(names(filterByView(items, 'unused'))).toEqual(['Product Detail Old']);
    });

    /** @characterization */
    it('searches the names without regard to case and surrounding spaces', () => {
        const items = [summerSale, item({ name: 'Inspiration', kind: 'landing_page' })];

        expect(names(searchByName(items, ' SALE '))).toEqual(['Summer sale']);
        expect(searchByName(items, '  ')).toEqual(items);
    });

    /** @behavior */
    it('starts each view with the latest edit and Unused with the oldest edit @spec:ES-OVERVIEW-011', () => {
        const detail = item({ name: 'Product Detail', usage: 187, lastEditedAt: '2026-12-08T10:00:00.000+00:00' });
        const wide = item({ name: 'Product Detail Wide', usage: 68, lastEditedAt: '2026-12-10T10:00:00.000+00:00' });
        const old = item({
            name: 'Product Detail Old',
            usage: 0,
            unused: true,
            lastEditedAt: '2026-03-12T10:00:00.000+00:00',
        });
        const blackWeek = item({
            name: 'Black Week',
            kind: 'landing_page',
            usage: null,
            unused: true,
            lastEditedAt: '2026-12-10T12:00:00.000+00:00',
        });
        const items = [
            detail,
            wide,
            old,
            blackWeek,
        ];
        const list = (view: 'product' | 'unused', sort = getDefaultSort(view)) =>
            names(listItems(items, { view, search: '', sort }));

        expect(list('product')[0]).toBe('Product Detail Wide');
        expect(list('product', { field: 'usage', direction: 'desc' })).toEqual([
            'Product Detail',
            'Product Detail Wide',
            'Product Detail Old',
        ]);
        expect(list('product', { field: 'usage', direction: 'asc' })).toEqual([
            'Product Detail Old',
            'Product Detail Wide',
            'Product Detail',
        ]);
        expect(list('unused')).toEqual(['Product Detail Old', 'Black Week']);
    });

    /** @characterization */
    it('sorts by name, kind and status, and keeps the order of the names for equal items', () => {
        const items = [
            item({ name: 'Summer sale', kind: 'landing_page', status: 'unpublished_changes' }),
            item({ name: 'Category', kind: 'category' }),
            item({ name: 'Product Detail', kind: 'product' }),
            item({ name: 'Blog post', kind: null }),
        ];

        expect(names(sortItems(items, { field: 'name', direction: 'desc' }))).toEqual([
            'Summer sale',
            'Product Detail',
            'Category',
            'Blog post',
        ]);
        expect(names(sortItems(items, { field: 'kind', direction: 'asc' }))).toEqual([
            'Product Detail',
            'Category',
            'Summer sale',
            'Blog post',
        ]);
        expect(names(sortItems(items, { field: 'status', direction: 'asc' }))).toEqual([
            'Blog post',
            'Category',
            'Product Detail',
            'Summer sale',
        ]);
        expect(items[0].name).toBe('Summer sale');
    });

    /** @characterization */
    it('accepts only known views and sort fields', () => {
        expect(isLayoutOverviewView('landing_page')).toBe(true);
        expect(isLayoutOverviewView('tags')).toBe(false);
        expect(isLayoutOverviewSortField('usage')).toBe(true);
        expect(isLayoutOverviewSortField(undefined)).toBe(false);
    });
});
