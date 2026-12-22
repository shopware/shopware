import type CriteriaType from 'src/core/data/criteria.data';
import type RepositoryFactory from 'src/core/data/repository-factory.data';
import Entity from 'src/core/data/entity.data';

/** @private @sw-package discovery */
export type Row = { id: string } & Record<string, unknown>;

/** @private @sw-package discovery */
export type Tables = Record<string, Row[]>;

type Filter = CriteriaType['filters'][number];

/** The values at a path such as `visibilities.salesChannelId`, through the associations that are lists. */
function valuesAt(value: unknown, path: string[]): unknown[] {
    if (Array.isArray(value)) {
        return value.flatMap((item) => valuesAt(item, path));
    }

    if (path.length === 0) {
        return [value];
    }

    if (value === null || typeof value !== 'object') {
        return [undefined];
    }

    const [field, ...rest] = path;

    return valuesAt((value as Record<string, unknown>)[field], rest);
}

function matches(row: Row, filter: Filter): boolean {
    if (filter.type === 'multi') {
        const results = filter.queries.map((query) => matches(row, query));

        return filter.operator.toUpperCase() === 'OR' ? results.some(Boolean) : results.every(Boolean);
    }

    if (filter.type === 'equals') {
        return valuesAt(row, filter.field.split('.')).some((value) => (value ?? null) === filter.value);
    }

    if (filter.type === 'contains') {
        return valuesAt(row, filter.field.split('.')).some(
            (value) => typeof value === 'string' && value.includes(filter.value),
        );
    }

    throw new Error(`The in-memory repository does not support the filter "${filter.type}".`);
}

function sortValue(row: Row, field: string): string {
    const value = row[field];

    return typeof value === 'string' ? value : '';
}

function compare(left: Row, right: Row, criteria: CriteriaType): number {
    for (const sorting of criteria.sortings) {
        const result = sortValue(left, sorting.field).localeCompare(sortValue(right, sorting.field));

        if (result !== 0) {
            return sorting.order === 'DESC' ? -result : result;
        }
    }

    return 0;
}

function select(rows: Row[], criteria: CriteriaType): Row[] {
    const found = rows
        .filter((row) => criteria.ids.length === 0 || criteria.ids.includes(row.id))
        .filter((row) => criteria.filters.every((filter) => matches(row, filter)))
        .sort((left, right) => compare(left, right, criteria));

    return criteria.limit ? found.slice(0, criteria.limit) : found;
}

/**
 * A repository factory that answers searches from the rows of each entity, for the filters and sortings that the
 * Experience Studio sends. Each read returns a copy, as the API does.
 *
 * @private
 * @sw-package discovery
 */
export function createInMemoryRepositoryFactory(tables: Tables) {
    const read = (entity: string, row: Row) =>
        new Entity(row.id, entity as never, Shopware.Utils.object.cloneDeep(row) as never);
    const repositories = new Map<string, unknown>();

    const create = jest.fn((entity: string) => {
        if (!repositories.has(entity)) {
            const rows = () => tables[entity] ?? [];

            repositories.set(entity, {
                search: jest.fn((criteria: CriteriaType) => {
                    const found = select(rows(), criteria).map((row) => read(entity, row));

                    return Promise.resolve(Object.assign(found, { total: found.length, first: () => found[0] ?? null }));
                }),
                searchIds: jest.fn((criteria: CriteriaType) => {
                    const found = select(rows(), criteria);

                    return Promise.resolve({ total: found.length, data: found.map((row) => row.id) });
                }),
                get: jest.fn((id: string) => {
                    const row = rows().find((item) => item.id === id);

                    return Promise.resolve(row ? read(entity, row) : null);
                }),
                create: jest.fn(() => read(entity, { id: Shopware.Utils.createId() })),
            });
        }

        return repositories.get(entity);
    });

    return { create } as unknown as RepositoryFactory & { create: jest.Mock };
}
