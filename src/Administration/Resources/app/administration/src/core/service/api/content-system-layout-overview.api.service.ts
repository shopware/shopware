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
    assignedCount: number;
    unused: boolean;
    default: boolean;
    /** Sales channels in which the template is the default only through their own setting. */
    defaultSalesChannels: { id: string; name: string }[];
}

/**
 * @private
 */
interface ContentSystemLayoutOverviewResponse {
    items: ContentSystemLayoutOverviewItem[];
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
class ContentSystemLayoutOverviewApiService extends ApiService {
    constructor(httpClient: HttpClient, loginService: LoginService, apiEndpoint = 'content-system-layout-overview') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'contentSystemLayoutOverviewService';
    }

    getItems(): Promise<ContentSystemLayoutOverviewItem[]> {
        const headers = this.getBasicHeaders();

        return this.httpClient
            .get<ContentSystemLayoutOverviewResponse>('/_action/content-system/layout/overview', {
                headers,
            })
            .then((response) => {
                const payload = ApiService.handleResponse<ContentSystemLayoutOverviewResponse>(response);

                return Array.isArray(payload.items) ? payload.items : [];
            });
    }

    /**
     * Creates the layout, and for a page also its inactive landing page, or nothing at all.
     */
    create(payload: ContentSystemLayoutCreatePayload): Promise<ContentSystemLayoutCreateResponse> {
        const headers = this.getBasicHeaders();

        return this.httpClient
            .post<ContentSystemLayoutCreateResponse>('/_action/content-system/layout/create', payload, { headers })
            .then((response) => ApiService.handleResponse<ContentSystemLayoutCreateResponse>(response));
    }
}

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- the class is private, see its doc comment
export default ContentSystemLayoutOverviewApiService;
