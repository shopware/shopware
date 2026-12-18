/**
 * @sw-package discovery
 */

import type { HttpClient } from 'src/core/factory/http-client.types';
import type { LoginService } from '../login.service';
import ApiService from '../api.service';

/**
 * @private
 */
export type ContentSystemLayoutOverviewKind = 'product' | 'category' | 'landing_page';

/**
 * @private
 */
export type ContentSystemLayoutOverviewStatus = 'published' | 'unpublished_changes';

/**
 * What a workspace does to an item: the item is new in the workspace, the workspace has changes of it, or it has none.
 *
 * @private
 */
export type ContentSystemLayoutOverviewWorkspaceChange = 'new' | 'changed' | 'unchanged';

/**
 * A workspace that has the item on its canvas.
 *
 * @private
 */
export interface ContentSystemLayoutOverviewItemWorkspace {
    id: string;
    name: string;
    /** `null` when the server does not know what the workspace does to the item. */
    change: ContentSystemLayoutOverviewWorkspaceChange | null;
}

/**
 * @private
 */
export interface ContentSystemLayoutOverviewWorkspace {
    id: string;
    name: string;
    /** The number of items the workspace has on its canvas. */
    itemCount: number;
    createdAt: string;
    /**
     * `null` when no user created the workspace, or when the current user may not read users. `avatarUrl` is `null`
     * when the user has no profile picture, or when the current user may not read media.
     */
    createdBy: { id: string; name: string; avatarUrl: string | null } | null;
}

/**
 * @private
 */
export interface ContentSystemLayoutOverviewItem {
    id: string;
    name: string;
    /** What the layout is for; `null` for a layout that is for none of the known kinds. */
    kind: ContentSystemLayoutOverviewKind | null;
    status: ContentSystemLayoutOverviewStatus;
    lastEditedAt: string;
    createdAt: string;
    /** Products or categories that use a template in at least one sales channel; `null` when the item shows no usage. */
    usage: number | null;
    /** The usage of a template, and the landing pages that show a page and that the delete of the page deletes. */
    assignedCount: number;
    /**
     * The landing pages that show a page in at least one sales channel and a different page for all sales channels:
     * the delete of the page keeps them. `0` for every other kind.
     */
    keptLandingPageCount: number;
    unused: boolean;
    default: boolean;
    /**
     * Sales channels in which the template is the default only through their own setting. The name is `null` when the
     * current user may not read sales channels.
     */
    defaultSalesChannels: { id: string; name: string | null }[];
    /** The workspaces that have the item on their canvas; empty when the current user may not read workspaces. */
    workspaces: ContentSystemLayoutOverviewItemWorkspace[];
    /** The ids of the labels of the item, in the order of the label list. */
    labelIds: string[];
}

/**
 * The views of the Overview: all items, the items of one kind, or the unused items.
 *
 * @private
 */
export type ContentSystemLayoutOverviewViewName = 'all' | ContentSystemLayoutOverviewKind | 'unused';

/**
 * What one page of the Overview lists. The list starts from a workspace, from a label or from a view, and the search
 * and the filters narrow it down. A workspace or a label that does not exist lists the items of the view, and a label of
 * the filter that does not exist is no filter. Without a sort field, the list has the sort order of its view.
 *
 * @private
 */
export interface ContentSystemLayoutOverviewRequest {
    view?: ContentSystemLayoutOverviewViewName;
    workspaceId?: string | null;
    labelId?: string | null;
    term?: string;
    kinds?: ContentSystemLayoutOverviewKind[];
    statuses?: ContentSystemLayoutOverviewStatus[];
    recent?: boolean;
    unused?: boolean;
    inWorkspace?: boolean;
    labelIds?: string[];
    sort?: 'name' | 'kind' | 'status' | 'lastEdit' | 'usage' | null;
    direction?: 'asc' | 'desc' | null;
    page?: number;
    /** At most 100. */
    limit?: number;
    /** The selected item, which the page answers as `selected` when the list has it on any page. */
    selectedId?: string | null;
    /** Lists the page with the selected item instead of `page`, when the list has it. */
    showSelected?: boolean;
}

/**
 * One page of the Overview, and what the Overview shows of all items: the number of items of each view, the default
 * layout of each template kind, and every workspace.
 *
 * @private
 */
export interface ContentSystemLayoutOverviewPage {
    items: ContentSystemLayoutOverviewItem[];
    /** The number of items of the list on all pages. */
    total: number;
    /** The number of items of the list without the search. */
    totalWithoutSearch: number;
    /** The page of `items`, which is the last page when the request named a page after it. */
    page: number;
    selected: ContentSystemLayoutOverviewItem | null;
    views: Record<ContentSystemLayoutOverviewViewName, number>;
    /** The id of the layout each template kind uses for all sales channels. */
    defaults: Partial<Record<ContentSystemLayoutOverviewKind, string | null>>;
    workspaces: ContentSystemLayoutOverviewWorkspace[];
}

/**
 * What a new item needs: a page also gets its URL and the sales channels of its landing page.
 *
 * @private
 */
export interface ContentSystemLayoutCreatePayload {
    name: string;
    kind: ContentSystemLayoutOverviewKind;
    url?: string;
    salesChannelIds?: string[];
}

/**
 * @private
 */
export interface ContentSystemLayoutCreateResponse {
    id: string;
    /** The inactive landing page that shows a new page; `null` for a template. */
    landingPageId: string | null;
}

/**
 * @private
 */
export interface ContentSystemLayoutCopyResponse {
    id: string;
    /** The name of the original with "(Copy)" at the end, or "(Copy 2)" and higher when a layout has that name. */
    name: string;
    /** Whether a draft of the original has changes, which the copy does not have. */
    originalHasUnpublishedChanges: boolean;
}

/**
 * The products of a product template, or the categories of a category template, whose assignment for all sales
 * channels starts or ends. An id is in at most one of the two lists.
 *
 * @private
 */
export interface ContentSystemLayoutAssignmentPayload {
    assign: string[];
    unassign: string[];
}

/**
 * A sales channel that keeps its own default when a template becomes the default for all sales channels.
 *
 * @private
 */
export interface ContentSystemLayoutKeptDefault {
    salesChannelId: string;
    /** `null` when the current user may not read sales channels. */
    salesChannelName: string | null;
    /** The template that stays the default of the sales channel. */
    layoutId: string;
    layoutName: string;
}

const LAYOUT_URL = '/_action/content-system/layout';

/**
 * @private
 */
class ContentSystemLayoutOverviewApiService extends ApiService {
    constructor(httpClient: HttpClient, loginService: LoginService, apiEndpoint = 'content-system-layout-overview') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'contentSystemLayoutOverviewService';
    }

    /**
     * One page of the Overview. An empty request lists the first page of all items.
     */
    getOverview(request: ContentSystemLayoutOverviewRequest = {}): Promise<ContentSystemLayoutOverviewPage> {
        const headers = this.getBasicHeaders();

        return this.httpClient
            .post<Partial<ContentSystemLayoutOverviewPage>>(`${LAYOUT_URL}/overview`, request, {
                headers,
            })
            .then((response) => {
                const payload = ApiService.handleResponse<Partial<ContentSystemLayoutOverviewPage>>(response);
                const items = Array.isArray(payload.items) ? payload.items : [];

                return {
                    items,
                    total: payload.total ?? items.length,
                    totalWithoutSearch: payload.totalWithoutSearch ?? payload.total ?? items.length,
                    page: payload.page ?? request.page ?? 1,
                    selected: payload.selected ?? null,
                    views: { all: 0, product: 0, category: 0, landing_page: 0, unused: 0, ...payload.views },
                    defaults: payload.defaults ?? {},
                    workspaces: Array.isArray(payload.workspaces) ? payload.workspaces : [],
                };
            });
    }

    /**
     * Creates the layout, and for a page also its inactive landing page, or nothing at all.
     */
    create(payload: ContentSystemLayoutCreatePayload): Promise<ContentSystemLayoutCreateResponse> {
        const headers = this.getBasicHeaders();

        return this.httpClient
            .post<ContentSystemLayoutCreateResponse>(`${LAYOUT_URL}/create`, payload, { headers })
            .then((response) => ApiService.handleResponse<ContentSystemLayoutCreateResponse>(response));
    }

    /**
     * Creates a copy of the layout with its published content. Nothing uses the copy.
     */
    copy(layoutId: string): Promise<ContentSystemLayoutCopyResponse> {
        const headers = this.getBasicHeaders();

        return this.httpClient
            .post<ContentSystemLayoutCopyResponse>(`${LAYOUT_URL}/${layoutId}/copy`, {}, { headers })
            .then((response) => ApiService.handleResponse<ContentSystemLayoutCopyResponse>(response));
    }

    /**
     * Deletes the layout with its assignments, the landing pages of a page and its frames in all workspaces, or
     * nothing at all. The server refuses to delete a default template. With `landingPageCount`, the number of landing
     * pages the merchant confirmed, it refuses to delete a page that would remove a different number of them.
     */
    delete(layoutId: string, landingPageCount?: number): Promise<void> {
        const headers = this.getBasicHeaders();
        const params = landingPageCount === undefined ? {} : { landingPageCount };

        return this.httpClient.delete(`${LAYOUT_URL}/${layoutId}`, { headers, params }).then(() => undefined);
    }

    /**
     * Changes which products or categories use the template in all sales channels, all or nothing. A product or
     * category of a different template changes to this template, and keeps the template it has in a single sales
     * channel.
     */
    changeAssignments(layoutId: string, payload: ContentSystemLayoutAssignmentPayload): Promise<void> {
        const headers = this.getBasicHeaders();

        return this.httpClient.post(`${LAYOUT_URL}/${layoutId}/assignments`, payload, { headers }).then(() => undefined);
    }

    /**
     * The sales channels that keep their own default when the template becomes the default for all sales channels.
     */
    getKeptDefaults(layoutId: string): Promise<ContentSystemLayoutKeptDefault[]> {
        const headers = this.getBasicHeaders();

        return this.httpClient
            .get<{ keptDefaults?: ContentSystemLayoutKeptDefault[] }>(`${LAYOUT_URL}/${layoutId}/default`, {
                headers,
            })
            .then((response) => {
                const payload = ApiService.handleResponse<{ keptDefaults?: ContentSystemLayoutKeptDefault[] }>(response);

                return Array.isArray(payload.keptDefaults) ? payload.keptDefaults : [];
            });
    }

    /**
     * Makes the template the default of its kind for all sales channels, so the previous default is not the default.
     * A sales channel with a default of its own keeps it.
     */
    makeDefault(layoutId: string): Promise<void> {
        const headers = this.getBasicHeaders();

        return this.httpClient.post(`${LAYOUT_URL}/${layoutId}/default`, {}, { headers }).then(() => undefined);
    }
}

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- the class is private, see its doc comment
export default ContentSystemLayoutOverviewApiService;
