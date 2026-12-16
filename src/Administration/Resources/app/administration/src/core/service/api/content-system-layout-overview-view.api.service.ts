/**
 * @sw-package discovery
 */

import type { HttpClient } from 'src/core/factory/http-client.types';
import type { LoginService } from '../login.service';
import ApiService from '../api.service';

/**
 * What a saved view restores in the Layout overview: the view it starts from, the filters, the sort order and the
 * columns. The server stores the values as sent, so `filter` may carry more filters than the four it checks.
 *
 * @private
 */
export interface ContentSystemLayoutOverviewSavedViewState {
    baseView: string;
    filter: {
        kinds: string[];
        statuses: string[];
        recent: boolean;
        unused: boolean;
        /** The server does not check this filter and the labels, so a stored view may lack them. */
        inWorkspace?: boolean;
        /** The ids of labels. */
        labels?: string[];
    };
    /** `null` while the view keeps the sort order the Overview starts with. */
    sort: { field: string; direction: 'asc' | 'desc' } | null;
    /** `null` while the view keeps the columns the Overview starts with. */
    columns: string[] | null;
}

/**
 * A view that a user saved in the Layout overview. The views that the Overview has built in are
 * `ContentSystemLayoutOverviewViewName`.
 *
 * @private
 */
export interface ContentSystemLayoutOverviewSavedView {
    id: string;
    name: string;
    /** All users see a shared view; only its creator sees a personal one. */
    shared: boolean;
    /** Whether the current user created the view. Only this user can rename, share or delete it. */
    isOwner: boolean;
    state: ContentSystemLayoutOverviewSavedViewState;
    createdAt: string;
    updatedAt: string | null;
}

/**
 * @private
 */
export interface ContentSystemLayoutOverviewSavedViewCreatePayload {
    name: string;
    shared: boolean;
    state: ContentSystemLayoutOverviewSavedViewState;
}

/**
 * A field that is left out keeps its value.
 *
 * @private
 */
export type ContentSystemLayoutOverviewSavedViewUpdatePayload = Partial<ContentSystemLayoutOverviewSavedViewCreatePayload>;

/**
 * @private
 */
interface ContentSystemLayoutOverviewSavedViewListResponse {
    views: ContentSystemLayoutOverviewSavedView[];
}

const VIEW_URL = '/_action/content-system/layout/overview-view';

/**
 * The saved views of the Layout overview of the Experience Studio.
 *
 * @private
 */
class ContentSystemLayoutOverviewViewApiService extends ApiService {
    constructor(httpClient: HttpClient, loginService: LoginService, apiEndpoint = 'content-system-layout-overview-view') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'contentSystemLayoutOverviewViewService';
    }

    /**
     * The views the current user created and the shared views of all users, by name.
     */
    getViews(): Promise<ContentSystemLayoutOverviewSavedView[]> {
        const headers = this.getBasicHeaders();

        return this.httpClient
            .get<ContentSystemLayoutOverviewSavedViewListResponse>(VIEW_URL, { headers })
            .then((response) => {
                const payload = ApiService.handleResponse<ContentSystemLayoutOverviewSavedViewListResponse>(response);

                return Array.isArray(payload.views) ? payload.views : [];
            });
    }

    createView(payload: ContentSystemLayoutOverviewSavedViewCreatePayload): Promise<ContentSystemLayoutOverviewSavedView> {
        const headers = this.getBasicHeaders();

        return this.httpClient
            .post<ContentSystemLayoutOverviewSavedView>(VIEW_URL, payload, { headers })
            .then((response) => ApiService.handleResponse<ContentSystemLayoutOverviewSavedView>(response));
    }

    /**
     * Renames, shares or changes a view of the current user. The server rejects the view of another user.
     */
    updateView(
        viewId: string,
        payload: ContentSystemLayoutOverviewSavedViewUpdatePayload,
    ): Promise<ContentSystemLayoutOverviewSavedView> {
        const headers = this.getBasicHeaders();

        return this.httpClient
            .patch<ContentSystemLayoutOverviewSavedView>(`${VIEW_URL}/${viewId}`, payload, { headers })
            .then((response) => ApiService.handleResponse<ContentSystemLayoutOverviewSavedView>(response));
    }

    /**
     * Deletes a view of the current user. The server rejects the view of another user.
     */
    deleteView(viewId: string): Promise<void> {
        const headers = this.getBasicHeaders();

        return this.httpClient.delete(`${VIEW_URL}/${viewId}`, { headers }).then(() => undefined);
    }
}

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- the class is private, see its doc comment
export default ContentSystemLayoutOverviewViewApiService;
