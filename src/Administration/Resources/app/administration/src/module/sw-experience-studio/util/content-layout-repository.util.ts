import type CriteriaType from 'src/core/data/criteria.data';
import type Repository from 'src/core/data/repository.data';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import type ContentSystemLayoutWriteApiService from 'src/core/service/api/content-system-layout-write.api.service';

/**
 * A `content_layout` entity whose `layout` field carries the canonical element type and whose `rootAssociations`
 * field is a list of association paths. `liveRevisionId` is the live revision the next save replaces, read before
 * the entity so a write in between is a conflict rather than lost; without one the save creates the layout.
 *
 * @private
 * @sw-package discovery
 */
export type ContentLayoutEntity = Omit<Entity<'content_layout'>, 'layout' | 'rootAssociations'> & {
    layout: ContentElementNode[];
    rootAssociations: string[];
    liveRevisionId?: string | null;
};

/**
 * @private
 * @sw-package discovery
 */
export type ContentLayoutRepository = {
    create: (context: apiContext) => ContentLayoutEntity;
    get: (id: string, context: apiContext, criteria: CriteriaType) => Promise<ContentLayoutEntity | null>;
    search: (criteria: CriteriaType, context: apiContext) => Promise<ContentLayoutEntity[]>;
    save: (layout: ContentLayoutEntity) => Promise<void>;
};

/**
 * The single typed entry point for `content_layout`. The generated entity schema types the `layout` and `rootAssociations` fields
 * as `Array<unknown>`; this wrapper is the one place that names them, so no caller has to cast.
 * It saves through the layout write route, because the entity repository cannot write the `layout` field.
 * A search must name its ids, because only a layout read with its live revision can be saved.
 *
 * @private
 * @sw-package discovery
 */
export function createContentLayoutRepository(
    repository: Repository<'content_layout'>,
    writeService: ContentSystemLayoutWriteApiService,
): ContentLayoutRepository {
    return {
        create(context: apiContext): ContentLayoutEntity {
            return Object.assign(repository.create(context) as ContentLayoutEntity, { liveRevisionId: null });
        },

        async get(id: string, context: apiContext, criteria: CriteriaType): Promise<ContentLayoutEntity | null> {
            const revisions = await writeService.liveRevisionIds([id]);
            const entity = await repository.get(id as EntityKey<'content_layout'>, context, criteria);

            return entity ? Object.assign(validateContentLayout(entity), { liveRevisionId: revisions[id] ?? null }) : null;
        },

        async search(criteria: CriteriaType, context: apiContext): Promise<ContentLayoutEntity[]> {
            const revisions = await writeService.liveRevisionIds(criteria.ids);

            return Array.from(await repository.search(criteria, context), (entity) =>
                Object.assign(validateContentLayout(entity), { liveRevisionId: revisions[entity.id] ?? null }),
            );
        },

        async save(layout: ContentLayoutEntity): Promise<void> {
            const expectedHeadRevisionId = layout.liveRevisionId ?? null;
            const written = await writeService.write([
                {
                    id: layout.id,
                    expectedHeadRevisionId,
                    layout: layout.layout,
                    rootAssociations: layout.rootAssociations,
                    fields:
                        expectedHeadRevisionId === null
                            ? { name: layout.name, version: layout.version, rootSource: layout.rootSource }
                            : { name: layout.name, version: layout.version },
                },
            ]);

            layout.liveRevisionId = written[layout.id];
        },
    };
}

function validateContentLayout(entity: Entity<'content_layout'>): ContentLayoutEntity {
    if (entity.layout !== undefined && entity.layout !== null && !Array.isArray(entity.layout)) {
        throw new Error(
            `content_layout entity "${entity.id}" has a non-array layout: expected an array, received ${typeof entity.layout}.`,
        );
    }

    if (!Array.isArray(entity.rootAssociations)) {
        throw new Error(
            `content_layout entity "${entity.id}" has no rootAssociations list: expected an array, received ${typeof entity.rootAssociations}.`,
        );
    }

    return entity as ContentLayoutEntity;
}
