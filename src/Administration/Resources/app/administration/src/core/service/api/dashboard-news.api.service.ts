/**
 * @sw-package after-sales
 */

import type { HttpClient } from 'src/core/factory/http-client.types';
import type { LoginService } from '../login.service';
import ApiService from '../api.service';

/**
 * @private
 */
export type DashboardNewsAction = { url: string } | { route: string; params?: Record<string, string> };

/**
 * @private
 */
export interface DashboardNewsItem {
    id: string;
    type: 'highlight' | 'row';
    category?: 'release' | 'product' | 'ai' | 'event';
    source?: string;
    startDate: string;
    imageUrl?: string;
    imageAlt?: string;
    title: string;
    text: string;
    ctaLabel?: string;
    action: DashboardNewsAction;
}

/**
 * @private
 */
export interface DashboardNewsResponse {
    items: DashboardNewsItem[];
}

class DashboardNewsApiService extends ApiService {
    constructor(httpClient: HttpClient, loginService: LoginService, apiEndpoint = 'dashboard-news') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'dashboardNewsService';
    }

    getNews(): Promise<DashboardNewsResponse> {
        const headers = this.getBasicHeaders();

        return this.httpClient.get<DashboardNewsResponse>('/_admin/dashboard/news', { headers }).then((response) => {
            return ApiService.handleResponse<DashboardNewsResponse>(response);
        });
    }
}

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- Registered automatically as an API service, not a public API.
export default DashboardNewsApiService;
