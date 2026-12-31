/**
 * @sw-package inventory
 */
/* eslint-disable @typescript-eslint/no-unsafe-assignment, @typescript-eslint/no-unsafe-member-access, @typescript-eslint/no-unsafe-call, @typescript-eslint/no-unsafe-return -- the handler is plain JavaScript and returns untyped values */
import BulkEditApiFactory from 'src/module/sw-bulk-edit/service/bulk-edit.api.factory';
import EntityDefinitionFactory from 'src/core/factory/entity-definition.factory';

type ProductDocument = {
    id: string;
    productId?: string;
    product?: { parentId: string };
    mediaId: string;
    title: string;
    position: number;
};
type Variant = { id: string; parentId: string; documents: ProductDocument[] };
type SearchResult<T> = T[] & { total?: number };
type FilterQuery = { type: string; field?: string; value?: string | string[]; queries?: FilterQuery[] };
type Repository = { search: (criteria: { filters: FilterQuery[] }) => Promise<unknown> };

// The German name and file of the edited products' documents: one set, one already cleared.
const germanId = 'de-DE-id' as typeof Shopware.Context.api.languageId;
const germanTranslations: Record<string, { title: string | null; mediaId: string | null }> = {
    manual_1: { title: 'Anleitung', mediaId: 'anleitung' },
    manual_2: { title: null, mediaId: null },
};

function toIds(value: string | string[] | undefined): string[] {
    if (!value) {
        return [];
    }

    return Array.isArray(value) ? value : value.split('|');
}

const parentDocuments: ProductDocument[] = [
    { id: 'manual_1', productId: 'product_1', mediaId: 'manual', title: 'Manual', position: 0 },
    { id: 'sheet_1', productId: 'product_1', mediaId: 'sheet', title: 'Sheet', position: 3 },
    { id: 'manual_2', productId: 'product_2', mediaId: 'manual', title: 'Manual', position: 0 },
];

const variants: Variant[] = [
    {
        id: 'variant_1',
        parentId: 'product_1',
        documents: [
            { id: 'variant_manual', mediaId: 'manual', title: 'Manual', position: 0 },
            { id: 'variant_sheet', mediaId: 'sheet', title: 'Renamed sheet', position: 1 },
            { id: 'variant_only', mediaId: 'size-chart', title: 'Size chart', position: 2 },
        ],
    },
    {
        id: 'variant_2',
        parentId: 'product_2',
        documents: [{ id: 'variant_2_only', mediaId: 'other', title: 'Other', position: 0 }],
    },
];

// The variants' documents the way a product_document search returns them.
const variantDocuments: ProductDocument[] = variants.flatMap(({ id, parentId, documents }) =>
    documents.map((document) => ({ ...document, productId: id, product: { parentId } })),
);

function createHandler(entityIds = ['product_1', 'product_2']) {
    const handler = new BulkEditApiFactory().getHandler('product');
    handler.groupedPayload = { upsert: {}, delete: {} };
    handler.entityIds = entityIds;

    // The mock answers the way the handler's criteria would: the documents of variants of the requested
    // parents that are not edited themselves, and the documents of the requested products.
    jest.spyOn(handler.repositoryFactory, 'create').mockImplementation((entity: string) => ({
        search: (criteria: { filters: FilterQuery[] }) => {
            const edited: string[] = handler.entityIds;
            if (entity === 'product_document' && criteria.filters.some(({ field }) => field === 'translations.languageId')) {
                const result: SearchResult<{ id: string; translations: object[] }> = Object.entries(germanTranslations)
                    .filter(([id]) =>
                        edited.includes(parentDocuments.find((document) => document.id === id)?.productId ?? ''),
                    )
                    .map(([id, translation]) => ({ id, translations: [translation] }));
                result.total = result.length;

                return Promise.resolve(result);
            }

            const excluded = toIds(criteria.filters.find(({ type }) => type === 'not')?.queries?.[0]?.value);
            const parentIds = toIds(criteria.filters.find(({ field }) => field === 'product.parentId')?.value);
            const productIds = toIds(criteria.filters.find(({ field }) => field === 'productId')?.value);
            const result: SearchResult<ProductDocument> = parentIds.length
                ? variantDocuments.filter(
                      ({ productId, product }) =>
                          parentIds.includes(product?.parentId ?? '') && !excluded.includes(productId ?? ''),
                  )
                : parentDocuments.filter(({ productId }) => productIds.includes(productId ?? ''));
            result.total = result.length;

            return Promise.resolve(result);
        },
    }));

    return handler;
}

describe('module/sw-bulk-edit/service/handler/bulk-edit-product.handler documents', () => {
    beforeAll(() => {
        Shopware.EntityDefinition = EntityDefinitionFactory;
        Shopware.EntityDefinition.add('product', {
            entity: 'product',
            properties: {
                id: { type: 'uuid' },
                documents: {
                    type: 'association',
                    relation: 'one_to_many',
                    entity: 'product_document',
                    localField: 'id',
                    referenceField: 'productId',
                },
            },
        });
        Shopware.EntityDefinition.add('product_document', {
            entity: 'product_document',
            properties: {
                id: { type: 'uuid' },
                productId: { type: 'uuid' },
                mediaId: { type: 'uuid' },
                title: { type: 'string' },
                position: { type: 'int' },
            },
        });
    });

    afterEach(() => {
        Shopware.Store.get('context').api.languageId = Shopware.Context.api.systemLanguageId;
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('clears only the names and files of the current language that are not empty yet', async () => {
        Shopware.Store.get('context').api.languageId = germanId;

        const payload = await createHandler().buildBulkSyncPayload([
            {
                type: 'clear',
                field: 'documents',
                mappingReferenceField: 'mediaId',
                value: null,
                includeVariantCopies: true,
                onlyCurrentLanguage: true,
            },
        ]);

        expect(payload['upsert-product_document'].payload).toEqual([{ id: 'manual_1', title: null, mediaId: null }]);
        expect(payload['delete-product_document']).toBeUndefined();
    });

    /**
     * Clearing a language again sent an empty document list, and the sync API failed the whole bulk edit.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24275
     */
    it('sends no document change when the current language has nothing left to clear', async () => {
        Shopware.Store.get('context').api.languageId = germanId;

        const payload = await createHandler(['product_2']).buildBulkSyncPayload([
            { type: 'clear', field: 'documents', mappingReferenceField: 'mediaId', value: null, onlyCurrentLanguage: true },
        ]);

        expect(payload).toEqual({});
    });

    /**
     * The API returns at most its max limit per search, even without a limit in the criteria.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24275
     */
    it('clears the documents of every page of the current language', async () => {
        Shopware.Store.get('context').api.languageId = germanId;
        const page = (id: string) => Object.assign([{ id, translations: [germanTranslations.manual_1] }], { total: 2 });
        const search = jest.fn().mockResolvedValueOnce(page('manual_1')).mockResolvedValueOnce(page('manual_2'));
        const handler = createHandler();
        jest.spyOn(handler.repositoryFactory, 'create').mockReturnValue({ search });

        const payload = await handler.buildBulkSyncPayload([
            { type: 'clear', field: 'documents', mappingReferenceField: 'mediaId', value: null, onlyCurrentLanguage: true },
        ]);

        expect(payload['upsert-product_document'].payload).toEqual([
            { id: 'manual_1', title: null, mediaId: null },
            { id: 'manual_2', title: null, mediaId: null },
        ]);
    });

    /** @characterization */
    it('adds documents after the documents each product already has, unless it has the file already', async () => {
        const payload = await createHandler().buildBulkSyncPayload([
            {
                type: 'add',
                field: 'documents',
                mappingReferenceField: 'mediaId',
                value: [
                    { mediaId: 'warranty', title: 'Warranty', position: 0 },
                    { mediaId: 'sheet', title: 'Sheet', position: 1 },
                ],
            },
        ]);

        expect(payload['upsert-product_document'].payload).toEqual([
            { productId: 'product_1', mediaId: 'warranty', title: 'Warranty', position: 4 },
            { productId: 'product_2', mediaId: 'warranty', title: 'Warranty', position: 1 },
            { productId: 'product_2', mediaId: 'sheet', title: 'Sheet', position: 2 },
        ]);
        expect(payload['delete-product_document']).toBeUndefined();
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/pull/24275#issuecomment-7977818580
     */
    it('writes the other languages of new documents and leaves those of existing documents alone', async () => {
        const translations = [{ languageId: germanId, mediaId: 'anleitung', title: 'Anleitung' }];
        const payload = await createHandler(['product_2']).buildBulkSyncPayload([
            {
                type: 'overwrite',
                field: 'documents',
                mappingReferenceField: 'mediaId',
                value: [
                    { mediaId: 'manual', title: 'User manual', position: 0, translations },
                    { mediaId: 'sheet', title: 'Sheet', position: 1, translations },
                ],
            },
        ]);

        expect(payload['upsert-product_document'].payload).toEqual([
            { id: 'manual_2', title: 'User manual' },
            { productId: 'product_2', mediaId: 'sheet', title: 'Sheet', position: 1, translations },
        ]);
    });

    /** @characterization */
    it('replaces the copies of parent documents on variants when overwriting', async () => {
        const payload = await createHandler().buildBulkSyncPayload([
            {
                type: 'overwrite',
                field: 'documents',
                mappingReferenceField: 'mediaId',
                includeVariantCopies: true,
                value: [{ mediaId: 'warranty', title: 'Warranty', position: 0 }],
            },
        ]);

        expect(payload['delete-product_document'].payload).toEqual([
            { id: 'manual_1' },
            { id: 'sheet_1' },
            { id: 'manual_2' },
            { id: 'variant_manual' },
        ]);
        expect(payload['upsert-product_document'].payload).toEqual([
            { productId: 'product_1', mediaId: 'warranty', title: 'Warranty', position: 0 },
            { productId: 'product_2', mediaId: 'warranty', title: 'Warranty', position: 0 },
            { productId: 'variant_1', mediaId: 'warranty', title: 'Warranty', position: 3 },
        ]);
    });

    /** @characterization */
    it('removes only the copies of parent documents from variants when clearing', async () => {
        const payload = await createHandler().buildBulkSyncPayload([
            {
                type: 'clear',
                field: 'documents',
                mappingReferenceField: 'mediaId',
                includeVariantCopies: true,
                value: [],
            },
        ]);

        expect(payload['delete-product_document'].payload).toEqual([
            { id: 'manual_1' },
            { id: 'sheet_1' },
            { id: 'manual_2' },
            { id: 'variant_manual' },
        ]);
        expect(payload['upsert-product_document']).toBeUndefined();
    });

    /** @characterization */
    it('tells whether variants hold copies of their parent documents', async () => {
        const handler = createHandler();

        await expect(handler.hasVariantDocumentCopies(['product_1'])).resolves.toBe(true);
        await expect(handler.hasVariantDocumentCopies(['product_2'])).resolves.toBe(false);
    });

    /** @characterization */
    it('keeps the variant copies of files that stay and only renames them when overwriting', async () => {
        const payload = await createHandler().buildBulkSyncPayload([
            {
                type: 'overwrite',
                field: 'documents',
                mappingReferenceField: 'mediaId',
                includeVariantCopies: true,
                value: [{ mediaId: 'manual', title: 'User manual', position: 0 }],
            },
        ]);

        expect(payload['delete-product_document'].payload).toEqual([{ id: 'sheet_1' }]);
        expect(payload['upsert-product_document'].payload).toEqual(
            expect.arrayContaining([{ id: 'variant_manual', title: 'User manual' }]),
        );
        expect(payload['upsert-product_document'].payload).not.toContainEqual(
            expect.objectContaining({ productId: 'variant_1' }),
        );
    });

    /** @characterization */
    it('leaves a document only the variant has untouched, even when the same file gets a new name', async () => {
        const payload = await createHandler(['product_1']).buildBulkSyncPayload([
            {
                type: 'overwrite',
                field: 'documents',
                mappingReferenceField: 'mediaId',
                includeVariantCopies: true,
                value: [{ mediaId: 'size-chart', title: 'Chart', position: 0 }],
            },
        ]);

        expect(payload['delete-product_document'].payload).toEqual([
            { id: 'manual_1' },
            { id: 'sheet_1' },
            { id: 'variant_manual' },
        ]);
        expect(payload['upsert-product_document'].payload).toEqual([
            { productId: 'product_1', mediaId: 'size-chart', title: 'Chart', position: 0 },
        ]);
    });

    /** @characterization */
    it('sends no empty list for variants when overwriting with no files', async () => {
        const payload = await createHandler().buildBulkSyncPayload([
            {
                type: 'overwrite',
                field: 'documents',
                mappingReferenceField: 'mediaId',
                includeVariantCopies: true,
                value: [],
            },
        ]);

        expect(payload['delete-product_document'].payload).toContainEqual({ id: 'variant_manual' });
        expect(payload['upsert-product_document']).toBeUndefined();
    });

    /** @characterization */
    it('edits a variant that is selected along with its parent once, like any other product', async () => {
        const payload = await createHandler(['product_1', 'variant_1']).buildBulkSyncPayload([
            {
                type: 'overwrite',
                field: 'documents',
                mappingReferenceField: 'mediaId',
                includeVariantCopies: true,
                value: [{ mediaId: 'warranty', title: 'Warranty', position: 0 }],
            },
        ]);

        expect(
            payload['upsert-product_document'].payload.filter(({ productId }: ProductDocument) => productId === 'variant_1'),
        ).toHaveLength(1);
    });

    /**
     * The save sends the selection in chunks of 50, and a variant in another chunk got its parent's change too.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24275#discussion_r4924046203
     */
    it('leaves a variant alone that is selected in another chunk than its parent', async () => {
        const payload = await createHandler(['product_1']).buildBulkSyncPayload([
            {
                type: 'overwrite',
                field: 'documents',
                mappingReferenceField: 'mediaId',
                includeVariantCopies: true,
                selectedIds: ['product_1', 'variant_1'],
                value: [{ mediaId: 'warranty', title: 'Warranty', position: 0 }],
            },
        ]);

        expect(payload['delete-product_document'].payload).not.toContainEqual({ id: 'variant_manual' });
        expect(payload['upsert-product_document'].payload).not.toContainEqual(
            expect.objectContaining({ productId: 'variant_1' }),
        );
    });

    /**
     * The check loaded every page of variants, on page load and after each save.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24275#discussion_r4924046291
     */
    it('stops looking for variant copies at the first page that has one', async () => {
        const handler = createHandler();
        const firstPage: SearchResult<ProductDocument> = variantDocuments.filter(
            ({ productId }) => productId === 'variant_1',
        );
        firstPage.total = 1000;
        const parents = Object.assign([...parentDocuments], { total: parentDocuments.length });
        const search = jest.fn().mockResolvedValueOnce(firstPage).mockResolvedValueOnce(parents);
        jest.spyOn(handler.repositoryFactory, 'create').mockReturnValue({ search });

        await expect(handler.hasVariantDocumentCopies(['product_1'])).resolves.toBe(true);
        // One page of variant documents and the documents of their parents.
        expect(search).toHaveBeenCalledTimes(2);
    });

    /**
     * The check loaded the documents of every selected product, even of products without variants that own documents.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24275#discussion_r4943798928
     */
    it('loads only the documents of products whose variants own documents when looking for variant copies', async () => {
        const handler = createHandler();
        const create = jest.mocked(handler.repositoryFactory.create as (entity: string) => Repository);
        const answer = create.getMockImplementation() as (entity: string) => Repository;
        const documentSearch = jest.fn();
        create.mockImplementation((entity: string) => {
            const repository = answer(entity);

            return entity === 'product_document'
                ? { search: documentSearch.mockImplementation(repository.search) }
                : repository;
        });

        await expect(handler.hasVariantDocumentCopies(['product_1', 'product_3'])).resolves.toBe(true);
        await expect(handler.hasVariantDocumentCopies(['product_3'])).resolves.toBe(false);

        const parentDocumentSearches = (documentSearch.mock.calls as Parameters<Repository['search']>[])
            .map(([{ filters }]) => filters.find(({ field }) => field === 'productId'))
            .filter(Boolean);
        expect(parentDocumentSearches).toHaveLength(1);
        expect(toIds(parentDocumentSearches[0]?.value)).toEqual(['product_1']);
    });

    /** @characterization */
    it('leaves the variant copies alone when files are only added', async () => {
        const payload = await createHandler().buildBulkSyncPayload([
            {
                type: 'add',
                field: 'documents',
                mappingReferenceField: 'mediaId',
                includeVariantCopies: true,
                value: [{ mediaId: 'warranty', title: 'Warranty', position: 0 }],
            },
        ]);

        expect(payload['delete-product_document']).toBeUndefined();
        expect(payload['upsert-product_document'].payload).not.toContainEqual(
            expect.objectContaining({ productId: 'variant_1' }),
        );
    });

    /** @characterization */
    it('leaves the parents unchanged too when the variants cannot be loaded', async () => {
        const handler = createHandler();
        jest.spyOn(handler, '_fetchVariantsWithDocuments').mockRejectedValue(new Error('Network error'));
        jest.spyOn(Shopware.Utils.debug, 'warn').mockImplementation(() => {});

        const payload = await handler.buildBulkSyncPayload([
            {
                type: 'clear',
                field: 'documents',
                mappingReferenceField: 'mediaId',
                includeVariantCopies: true,
                value: [],
            },
        ]);

        expect(payload['delete-product_document']).toBeUndefined();
    });
});
