/**
 * @sw-package framework
 */

import type { HttpClient } from 'src/core/factory/http-client.types';
import type { ContentElementNode } from '../content-element.types';
import type { LoginService } from '../login.service';
import ApiService from '../api.service';

/**
 * One layout to write. `expectedHeadRevisionId` is the live revision the write replaces, or `null` to create the
 * layout from `fields`.
 *
 * @private
 */
export type ContentLayoutWriteRow = {
    id: string;
    expectedHeadRevisionId: string | null;
    layout: ContentElementNode[];
    rootAssociations: string[];
    fields?: Record<string, unknown>;
};

/**
 * The only writer of a stored layout's tree: the entity repository cannot write the `layout` field.
 *
 * @private
 */
class ContentSystemLayoutWriteApiService extends ApiService {
    constructor(httpClient: HttpClient, loginService: LoginService, apiEndpoint = '_action/content-system/layout') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'contentSystemLayoutWriteService';
    }

    /**
     * Resolves the live revision id of every layout that exists, keyed by layout id. The server answers `[]` when it
     * knows none of the requested layouts, which this maps to an empty object.
     */
    async liveRevisionIds(layoutIds: string[]): Promise<Record<string, string>> {
        const response = await this.httpClient.post<{ liveRevisionIds: Record<string, string> | [] }>(
            `/${this.getApiBasePath()}/live-revisions`,
            { ids: layoutIds },
            { headers: this.getBasicHeaders() },
        );
        const ids = ApiService.handleResponse<{ liveRevisionIds: Record<string, string> | [] }>(response).liveRevisionIds;

        return Array.isArray(ids) ? {} : ids;
    }

    /**
     * Resolves the new live revision id of every row, keyed by layout id.
     */
    async write(rows: ContentLayoutWriteRow[]): Promise<Record<string, string>> {
        const response = await this.httpClient.post<{ liveRevisionIds: Record<string, string> }>(
            `/${this.getApiBasePath()}/write`,
            { rows },
            { headers: this.getBasicHeaders() },
        );

        return ApiService.handleResponse<{ liveRevisionIds: Record<string, string> }>(response).liveRevisionIds;
    }
}

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- Registered automatically as an API service, not a public API.
export default ContentSystemLayoutWriteApiService;
