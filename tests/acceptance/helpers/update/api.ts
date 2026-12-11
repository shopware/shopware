import { expect } from '@shopware-ag/acceptance-test-suite';
import type { FixtureTypes } from '@shopware-ag/acceptance-test-suite';

export type AdminApiContext = FixtureTypes['AdminApiContext'];
// API responses are read loosely, the snapshot projection decides which fields matter
// eslint-disable-next-line @typescript-eslint/no-explicit-any
export type ApiRecord = Record<string, any>;

export interface Entity {
    id: string;
    [key: string]: unknown;
}

export async function search<T = Entity>(
    api: AdminApiContext,
    entity: string,
    criteria: Record<string, unknown>,
): Promise<T[]> {
    const response = await api.post(`search/${entity}`, { data: criteria });
    expect(response.ok(), `search/${entity}: ${await response.text()}`).toBeTruthy();

    return ((await response.json()) as { data: T[] }).data;
}

export async function first<T = Entity>(
    api: AdminApiContext,
    entity: string,
    filter: Record<string, unknown>[],
    sort: Record<string, unknown>[] = [],
): Promise<T> {
    const [result] = await search<T>(api, entity, { limit: 1, filter, sort });
    expect(result, `no ${entity} found for ${JSON.stringify(filter)}`).toBeDefined();

    return result;
}
