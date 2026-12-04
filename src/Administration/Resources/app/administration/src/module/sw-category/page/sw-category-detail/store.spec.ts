import { createPinia, setActivePinia } from 'pinia';
import type Repository from '../../../../core/data/repository.data';
import type { ContextStore } from '../../../../app/store/context.store';

const newLandingPageMock = {
    cmsPageId: '12345',
};

const existingLandingPageMock = {
    cmsPageId: '67890',
};

const categoriesMock: Record<string, Partial<Entity<'category'>>> = {
    'without-parent': {
        id: '12345' as EntityKey<'category'>,
    },
    'with-parent': {
        id: '67890' as EntityKey<'category'>,
        parentId: 'parent' as EntityKey<'category'>,
        parent: {
            id: 'parent' as EntityKey<'category'>,
            footerSalesChannels: [{ typeId: '12345' }] as EntityCollection<'sales_channel'>,
        } as Entity<'category'>,
    },
    'with-parent-without-footer': {
        id: '141516' as EntityKey<'category'>,
        parentId: 'parent' as EntityKey<'category'>,
        parent: {
            id: 'parent' as EntityKey<'category'>,
            footerSalesChannels: [] as unknown as EntityCollection<'sales_channel'>,
        } as Entity<'category'>,
    },
};

const apiContextMock = {} as ContextStore['api'];

const landingPageRepositoryMock = {
    create: jest.fn(() => ({
        ...newLandingPageMock,
    })),
    get: jest.fn(() => Promise.resolve(existingLandingPageMock)),
} as unknown as Repository<'landing_page'>;

const categoryRepositoryMock = {
    get: jest.fn((id: EntityKey<'category'>) => Promise.resolve({ ...categoriesMock[id] })),
} as unknown as Repository<'category'>;

describe('sw-category.store', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        jest.clearAllMocks();
    });

    it('should have the initial state', () => {
        const swCategoryDetailStore = Shopware.Store.get('swCategoryDetail');

        expect(swCategoryDetailStore.landingPage).toBeNull();
        expect(swCategoryDetailStore.category).toBeNull();
        expect(swCategoryDetailStore.isCategoryColumn).toBe(false);
        expect(swCategoryDetailStore.customFieldSets).toEqual([]);
        expect(swCategoryDetailStore.landingPagesToDelete).toBeUndefined();
        expect(swCategoryDetailStore.categoriesToDelete).toBeUndefined();
    });

    it('loads an active landing page creating a new one', async () => {
        const swCategoryDetailStore = Shopware.Store.get('swCategoryDetail');

        await swCategoryDetailStore.loadActiveLandingPage({
            id: 'create' as EntityKey<'landing_page'>,
            repository: landingPageRepositoryMock,
            apiContext: apiContextMock,
        });

        // eslint-disable-next-line @typescript-eslint/unbound-method
        expect(landingPageRepositoryMock.create).toHaveBeenCalledWith(apiContextMock);
        expect(swCategoryDetailStore.landingPage).toStrictEqual({ cmsPageId: undefined });
    });

    it('loads an active landing page loading an existing one', async () => {
        const swCategoryDetailStore = Shopware.Store.get('swCategoryDetail');

        await swCategoryDetailStore.loadActiveLandingPage({
            id: '67890' as EntityKey<'landing_page'>,
            repository: landingPageRepositoryMock,
            apiContext: apiContextMock,
        });

        // eslint-disable-next-line @typescript-eslint/unbound-method
        expect(landingPageRepositoryMock.get).toHaveBeenCalledWith('67890', apiContextMock, expect.anything());
        expect(swCategoryDetailStore.landingPage).toStrictEqual(existingLandingPageMock);
    });

    it('loads an active category', async () => {
        const swCategoryDetailStore = Shopware.Store.get('swCategoryDetail');

        await swCategoryDetailStore.loadActiveCategory({
            id: 'without-parent' as EntityKey<'category'>,
            repository: categoryRepositoryMock,
            apiContext: apiContextMock,
        });

        // eslint-disable-next-line @typescript-eslint/unbound-method
        expect(categoryRepositoryMock.get).toHaveBeenCalledWith('without-parent', apiContextMock, expect.anything());
        expect(swCategoryDetailStore.isCategoryColumn).toBe(false);
        expect(swCategoryDetailStore.category).toStrictEqual(categoriesMock['without-parent']);
    });

    it('loads an active category with parent', async () => {
        const swCategoryDetailStore = Shopware.Store.get('swCategoryDetail');

        await swCategoryDetailStore.loadActiveCategory({
            id: 'with-parent' as EntityKey<'category'>,
            repository: categoryRepositoryMock,
            apiContext: apiContextMock,
        });

        // eslint-disable-next-line @typescript-eslint/unbound-method
        expect(categoryRepositoryMock.get).toHaveBeenCalledTimes(1);
        expect(swCategoryDetailStore.isCategoryColumn).toBe(true);
        expect(swCategoryDetailStore.category).toStrictEqual(categoriesMock['with-parent']);
    });

    it('keeps the category column flag when the category is not found', async () => {
        const swCategoryDetailStore = Shopware.Store.get('swCategoryDetail');
        swCategoryDetailStore.isCategoryColumn = true;

        await swCategoryDetailStore.loadActiveCategory({
            id: 'missing' as EntityKey<'category'>,
            repository: {
                get: jest.fn(() => Promise.resolve(null)),
            } as unknown as Repository<'category'>,
            apiContext: apiContextMock,
        });

        expect(swCategoryDetailStore.category).toBeNull();
        expect(swCategoryDetailStore.isCategoryColumn).toBe(true);
    });

    it('loads the parent footer sales channels in the same request', async () => {
        const swCategoryDetailStore = Shopware.Store.get('swCategoryDetail');
        const criteria = new Shopware.Data.Criteria(1, 1);

        await swCategoryDetailStore.loadActiveCategory({
            id: 'with-parent-without-footer' as EntityKey<'category'>,
            repository: categoryRepositoryMock,
            apiContext: apiContextMock,
            criteria,
        });

        const [[, , categoryCriteria]] = (categoryRepositoryMock.get as jest.Mock).mock.calls as [
            [string, unknown, InstanceType<typeof Shopware.Data.Criteria>],
        ];
        expect(categoryCriteria.getAssociation('parent').hasAssociation('footerSalesChannels')).toBe(true);
        expect(criteria.hasAssociation('parent')).toBe(false);
        expect(swCategoryDetailStore.isCategoryColumn).toBe(false);
    });
});
