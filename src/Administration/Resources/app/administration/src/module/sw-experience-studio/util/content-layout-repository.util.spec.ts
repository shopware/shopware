import type Repository from 'src/core/data/repository.data';
import type ContentSystemLayoutWriteApiService from 'src/core/service/api/content-system-layout-write.api.service';
import type { ContentLayoutWriteRow } from 'src/core/service/api/content-system-layout-write.api.service';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import { createContentLayoutRepository as createRepository } from './content-layout-repository.util';
import type { ContentLayoutEntity } from './content-layout-repository.util';

const { Criteria } = Shopware.Data;

function criteriaFor(...ids: string[]): InstanceType<typeof Criteria> {
    const criteria = new Criteria(1, 25);
    criteria.setIds(ids);

    return criteria;
}

function createStoredEntity(elements: ContentElementNode[]): unknown {
    return {
        id: 'layout-1',
        name: 'Landing page',
        version: '1.0.0',
        rootSource: 'landing_page',
        layout: elements,
        rootAssociations: ['manufacturer.media'],
    };
}

function createFakeRepository(entity: unknown, readCalls: unknown[][] = []): Repository<'content_layout'> {
    return {
        get: (...args: unknown[]) => {
            readCalls.push(args);

            return Promise.resolve(entity);
        },
        search: (...args: unknown[]) => {
            readCalls.push(args);

            return Promise.resolve([entity]);
        },
        create: () => entity,
    } as unknown as Repository<'content_layout'>;
}

function createWriteService(
    liveRevisionIds: Record<string, string> = {},
): jest.Mocked<Pick<ContentSystemLayoutWriteApiService, 'liveRevisionIds' | 'write'>> {
    return {
        liveRevisionIds: jest.fn((ids: string[]) =>
            Promise.resolve(
                Object.fromEntries(ids.filter((id) => id in liveRevisionIds).map((id) => [id, liveRevisionIds[id]])),
            ),
        ),
        write: jest.fn((rows: ContentLayoutWriteRow[]) =>
            Promise.resolve(Object.fromEntries(rows.map((row) => [row.id, `written-${row.id}`]))),
        ),
    };
}

function createContentLayoutRepository(
    repository: Repository<'content_layout'>,
    writeService = createWriteService(),
): ReturnType<typeof createRepository> {
    return createRepository(repository, writeService as unknown as ContentSystemLayoutWriteApiService);
}

describe('module/sw-experience-studio/util/content-layout-repository.util', () => {
    it('reads the entity layout as content element nodes', async () => {
        const section: ContentElementNode = {
            id: 'section-1',
            component: 'Sw:Layout:Section',
            slots: {
                main: [
                    {
                        id: 'text-1',
                        component: 'Sw:Content:Text',
                        properties: {
                            text: 'Hello',
                        },
                    },
                ],
            },
        };
        const repository = createContentLayoutRepository(createFakeRepository(createStoredEntity([section])));

        const entity = await repository.get('layout-1', Shopware.Context.api, new Criteria(1, 1));

        expect(entity?.layout).toEqual([section]);
        expect(entity?.layout[0].slots?.main[0].component).toBe('Sw:Content:Text');
    });

    it('keeps element attribution on the entity read', async () => {
        const attributedElement: ContentElementNode = {
            id: 'text-1',
            component: 'Sw:Content:Text',
            dataRequirements: {
                product: {
                    entity: 'product',
                },
            },
            attributedSpecifications: {
                product: 'binding-product-detail',
            },
        };
        const repository = createContentLayoutRepository(createFakeRepository(createStoredEntity([attributedElement])));

        const entity = await repository.get('layout-1', Shopware.Context.api, new Criteria(1, 1));

        expect(entity?.layout[0].attributedSpecifications).toEqual({
            product: 'binding-product-detail',
        });
    });

    it.each(['get', 'search'])('%s throws when the stored layout is not an array', async (method) => {
        const repository = createContentLayoutRepository(
            createFakeRepository(createStoredEntity('not-an-array' as unknown as ContentElementNode[])),
        );

        const result =
            method === 'get'
                ? repository.get('layout-1', Shopware.Context.api, new Criteria(1, 1))
                : repository.search(criteriaFor('layout-1'), Shopware.Context.api);

        await expect(result).rejects.toThrow(
            'content_layout entity "layout-1" has a non-array layout: expected an array, received string.',
        );
    });

    it('rejects a search result when a later entity has a malformed layout', async () => {
        const repository = createContentLayoutRepository({
            search: jest.fn().mockResolvedValue([
                createStoredEntity([]),
                { id: 'broken-layout', layout: {} },
            ]),
        } as unknown as Repository<'content_layout'>);

        await expect(repository.search(criteriaFor('layout-1', 'broken-layout'), Shopware.Context.api)).rejects.toThrow(
            'content_layout entity "broken-layout" has a non-array layout: expected an array, received object.',
        );
    });

    it('returns valid search results unchanged and in repository order', async () => {
        const first = createStoredEntity([]);
        const second = {
            id: 'layout-2',
            layout: [{ id: 'text', component: 'Sw:Text:Text' }],
            rootAssociations: [],
        };
        const search = jest.fn().mockResolvedValue([second, first]);
        const repository = createContentLayoutRepository({ search } as unknown as Repository<'content_layout'>);
        const criteria = criteriaFor('layout-1', 'layout-2');

        const entities = await repository.search(criteria, Shopware.Context.api);

        expect(entities).toEqual([second, first]);
        expect(entities[0]).toBe(second);
        expect(entities[1]).toBe(first);
        expect(search).toHaveBeenCalledWith(criteria, Shopware.Context.api);
    });

    it('returns an empty array when the search finds no layouts', async () => {
        const repository = createContentLayoutRepository({
            search: jest.fn().mockResolvedValue([]),
        } as unknown as Repository<'content_layout'>);

        await expect(repository.search(criteriaFor('layout-1'), Shopware.Context.api)).resolves.toEqual([]);
    });

    it.each([undefined, null])('search passes through a layout that is %s', async (layout) => {
        const stored = { id: 'layout-1', layout, rootAssociations: [] };
        const repository = createContentLayoutRepository(createFakeRepository(stored));

        const entities = await repository.search(criteriaFor('layout-1'), Shopware.Context.api);

        expect(entities[0]).toBe(stored);
        expect(entities[0].layout).toBe(layout);
    });

    it('returns null when get finds no layout', async () => {
        const repository = createContentLayoutRepository(createFakeRepository(null));

        await expect(repository.get('missing-layout', Shopware.Context.api, new Criteria(1, 1))).resolves.toBeNull();
    });

    it('passes through an entity whose layout is absent', async () => {
        const entityWithoutLayout: unknown = {
            id: 'layout-1',
            name: 'Landing page',
            version: '1.0.0',
            rootSource: 'landing_page',
            rootAssociations: [],
        };
        const repository = createContentLayoutRepository(createFakeRepository(entityWithoutLayout));

        const entity = await repository.get('layout-1', Shopware.Context.api, new Criteria(1, 1));

        expect(entity?.layout).toBeUndefined();
    });

    it('passes through an entity whose layout is null', async () => {
        const repository = createContentLayoutRepository(
            createFakeRepository(createStoredEntity(null as unknown as ContentElementNode[])),
        );

        const entity = await repository.get('layout-1', Shopware.Context.api, new Criteria(1, 1));

        expect(entity?.layout).toBeNull();
    });

    it('forwards id, context and criteria to the entity repository', async () => {
        const readCalls: unknown[][] = [];
        const criteria = new Criteria(1, 1);
        const repository = createContentLayoutRepository(createFakeRepository(createStoredEntity([]), readCalls));

        await repository.get('layout-1', Shopware.Context.api, criteria);

        expect(readCalls).toEqual([
            [
                'layout-1',
                Shopware.Context.api,
                criteria,
            ],
        ]);
    });

    it('reads the live revision before the entity, so a write in between is a conflict on save', async () => {
        const order: string[] = [];
        const writeService = createWriteService({ 'layout-1': 'live-1' });
        writeService.liveRevisionIds.mockImplementation(() => {
            order.push('live-revisions');

            return Promise.resolve({ 'layout-1': 'live-1' });
        });
        const repository = createContentLayoutRepository(
            {
                get: () => {
                    order.push('entity');

                    return Promise.resolve(createStoredEntity([]));
                },
            } as unknown as Repository<'content_layout'>,
            writeService,
        );

        const entity = await repository.get('layout-1', Shopware.Context.api, new Criteria(1, 1));

        expect(order).toEqual([
            'live-revisions',
            'entity',
        ]);
        expect(entity?.liveRevisionId).toBe('live-1');
    });

    it('rethrows a live revision read failure', async () => {
        const writeService = createWriteService();
        writeService.liveRevisionIds.mockRejectedValue(new Error('Network down'));
        const repository = createContentLayoutRepository(createFakeRepository(createStoredEntity([])), writeService);

        await expect(repository.get('layout-1', Shopware.Context.api, new Criteria(1, 1))).rejects.toThrow('Network down');
    });

    it('carries no live revision when the server knows none of the layouts', async () => {
        const repository = createContentLayoutRepository(createFakeRepository(createStoredEntity([])), createWriteService());

        const entity = await repository.get('layout-1', Shopware.Context.api, new Criteria(1, 1));

        expect(entity?.liveRevisionId).toBeNull();
    });

    it('carries the live revision of each layout a search names by id, and none for a missing one', async () => {
        const search = jest.fn().mockResolvedValue([
            createStoredEntity([]),
            { id: 'layout-2', layout: [], rootAssociations: [] },
        ]);
        const repository = createContentLayoutRepository(
            { search } as unknown as Repository<'content_layout'>,
            createWriteService({ 'layout-1': 'live-1' }),
        );
        const entities = await repository.search(criteriaFor('layout-1', 'layout-2'), Shopware.Context.api);

        expect(entities.map((entity) => entity.liveRevisionId)).toEqual([
            'live-1',
            null,
        ]);
    });

    it('reads the live revisions of all layouts a search names in one request, before the entities', async () => {
        const order: string[] = [];
        const writeService = createWriteService();
        writeService.liveRevisionIds.mockImplementation(() => {
            order.push('live-revisions');

            return Promise.resolve({ 'layout-1': 'live-1', 'layout-2': 'live-2' });
        });
        const search = jest.fn(() => {
            order.push('entities');

            return Promise.resolve([
                createStoredEntity([]),
                { id: 'layout-2', layout: [], rootAssociations: [] },
            ]);
        });
        const repository = createContentLayoutRepository(
            { search } as unknown as Repository<'content_layout'>,
            writeService,
        );

        await repository.search(criteriaFor('layout-1', 'layout-2'), Shopware.Context.api);

        expect(writeService.liveRevisionIds).toHaveBeenCalledTimes(1);
        expect(writeService.liveRevisionIds).toHaveBeenCalledWith([
            'layout-1',
            'layout-2',
        ]);
        expect(order).toEqual([
            'live-revisions',
            'entities',
        ]);
    });

    it('creates a new layout with its root source and keeps the live revision the write answers', async () => {
        const writeService = createWriteService();
        const repository = createContentLayoutRepository(createFakeRepository(createStoredEntity([])), writeService);
        const layout = repository.create(Shopware.Context.api);

        await repository.save(layout);

        expect(writeService.write).toHaveBeenCalledWith([
            {
                id: 'layout-1',
                expectedHeadRevisionId: null,
                layout: [],
                rootAssociations: ['manufacturer.media'],
                fields: { name: 'Landing page', version: '1.0.0', rootSource: 'landing_page' },
            },
        ]);
        expect(layout.liveRevisionId).toBe('written-layout-1');
    });

    /** @characterization */
    it('sends the current root associations in the write row of a stored layout', async () => {
        const writeService = createWriteService({ 'layout-1': 'live-1' });
        const repository = createContentLayoutRepository(createFakeRepository(createStoredEntity([])), writeService);
        const layout = (await repository.get('layout-1', Shopware.Context.api, new Criteria(1, 1))) as ContentLayoutEntity;
        layout.rootAssociations = [
            'manufacturer.media',
            'cover',
        ];

        await repository.save(layout);

        expect(writeService.write.mock.calls[0][0][0].rootAssociations).toEqual([
            'manufacturer.media',
            'cover',
        ]);
    });

    /** @characterization */
    it.each(['get', 'search'])('%s throws when the stored root associations are not an array', async (method) => {
        const stored = { ...(createStoredEntity([]) as object), rootAssociations: undefined };
        const repository = createContentLayoutRepository(createFakeRepository(stored));

        const result =
            method === 'get'
                ? repository.get('layout-1', Shopware.Context.api, new Criteria(1, 1))
                : repository.search(criteriaFor('layout-1'), Shopware.Context.api);

        await expect(result).rejects.toThrow(
            'content_layout entity "layout-1" has no rootAssociations list: expected an array, received undefined.',
        );
    });

    it('names the live revision it read on save and the one it wrote on the next save', async () => {
        const writeService = createWriteService({ 'layout-1': 'live-1' });
        const repository = createContentLayoutRepository(createFakeRepository(createStoredEntity([])), writeService);
        const layout = (await repository.get('layout-1', Shopware.Context.api, new Criteria(1, 1))) as ContentLayoutEntity;

        await repository.save(layout);
        await repository.save(layout);

        expect(writeService.write.mock.calls.map(([rows]) => rows[0].expectedHeadRevisionId)).toEqual([
            'live-1',
            'written-layout-1',
        ]);
        expect(writeService.write.mock.calls[0][0][0].fields).toEqual({ name: 'Landing page', version: '1.0.0' });
    });

    it('keeps the live revision it read when the write is rejected', async () => {
        const writeService = createWriteService({ 'layout-1': 'live-1' });
        writeService.write.mockRejectedValue(new Error('Conflict'));
        const repository = createContentLayoutRepository(createFakeRepository(createStoredEntity([])), writeService);
        const layout = (await repository.get('layout-1', Shopware.Context.api, new Criteria(1, 1))) as ContentLayoutEntity;

        await expect(repository.save(layout)).rejects.toThrow('Conflict');
        expect(layout.liveRevisionId).toBe('live-1');
    });
});
