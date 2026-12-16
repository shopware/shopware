/**
 * @sw-package discovery
 */

import type { HttpClient } from 'src/core/factory/http-client.types';
import type { LoginService } from '../login.service';
import ApiService from '../api.service';

/**
 * The colours a label can have, in the order of the colour picker. The server accepts no other colour.
 *
 * @private
 */
export const CONTENT_SYSTEM_LAYOUT_LABEL_COLORS = [
    'grey',
    'orange',
    'amber',
    'yellow',
    'green',
    'teal',
    'purple',
    'pink',
    'red',
] as const;

/**
 * @private
 */
export type ContentSystemLayoutLabelColor = (typeof CONTENT_SYSTEM_LAYOUT_LABEL_COLORS)[number];

/**
 * What the merchant gives a label.
 *
 * @private
 */
export interface ContentSystemLayoutLabelData {
    name: string;
    color: ContentSystemLayoutLabelColor;
}

/**
 * @private
 */
export interface ContentSystemLayoutLabelReference extends ContentSystemLayoutLabelData {
    id: string;
}

/**
 * A label of the Layout overview with the number of items that have it. The items of the Overview name their labels in
 * `labelIds`.
 *
 * @private
 */
export interface ContentSystemLayoutLabel extends ContentSystemLayoutLabelReference {
    itemCount: number;
}

/**
 * The label that the items get: a label that exists, or a new label that the server creates when no label has its name.
 *
 * @private
 */
export type ContentSystemLayoutLabelAssignPayload =
    | { layoutIds: string[]; labelId: string }
    | { layoutIds: string[]; label: ContentSystemLayoutLabelData };

/**
 * @private
 */
export interface ContentSystemLayoutLabelAssignResult {
    label: ContentSystemLayoutLabelReference;
    /** `true` when the server created the label for this request. */
    created: boolean;
    /** The number of items that have the label now. */
    assigned: number;
    /** The number of items that did not get the label, because they do not exist any more. */
    notAssigned: number;
    notAssignedLayoutIds: string[];
}

/**
 * @private
 */
export interface ContentSystemLayoutLabelUnassignResult {
    unassigned: number;
    /** The number of items that do not exist any more. */
    notUnassigned: number;
    notUnassignedLayoutIds: string[];
}

interface ContentSystemLayoutLabelListResponse {
    labels: ContentSystemLayoutLabel[];
}

const LABEL_URL = '/_action/content-system/layout/label';

/**
 * The labels of the Layout overview of the Experience Studio. They are not the tags of products, customers and orders.
 *
 * @private
 */
class ContentSystemLayoutLabelApiService extends ApiService {
    constructor(httpClient: HttpClient, loginService: LoginService, apiEndpoint = 'content-system-layout-label') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'contentSystemLayoutLabelService';
    }

    /**
     * All labels by name, each with the number of items that have it.
     */
    getLabels(): Promise<ContentSystemLayoutLabel[]> {
        const headers = this.getBasicHeaders();

        return this.httpClient.get<ContentSystemLayoutLabelListResponse>(LABEL_URL, { headers }).then((response) => {
            const payload = ApiService.handleResponse<ContentSystemLayoutLabelListResponse>(response);

            return Array.isArray(payload.labels) ? payload.labels : [];
        });
    }

    createLabel(label: ContentSystemLayoutLabelData): Promise<ContentSystemLayoutLabelReference> {
        const headers = this.getBasicHeaders();

        return this.httpClient
            .post<ContentSystemLayoutLabelReference>(LABEL_URL, label, { headers })
            .then((response) => ApiService.handleResponse<ContentSystemLayoutLabelReference>(response));
    }

    /**
     * Replaces the name and the colour of the label. The items that have the label keep it.
     */
    updateLabel(labelId: string, label: ContentSystemLayoutLabelData): Promise<ContentSystemLayoutLabelReference> {
        const headers = this.getBasicHeaders();

        return this.httpClient
            .patch<ContentSystemLayoutLabelReference>(`${LABEL_URL}/${labelId}`, label, { headers })
            .then((response) => ApiService.handleResponse<ContentSystemLayoutLabelReference>(response));
    }

    /**
     * Deletes the label and removes it from all items.
     */
    deleteLabel(labelId: string): Promise<void> {
        const headers = this.getBasicHeaders();

        return this.httpClient.delete(`${LABEL_URL}/${labelId}`, { headers }).then(() => undefined);
    }

    /**
     * Adds one label to the items. The result tells how many items got the label and how many did not.
     */
    assign(payload: ContentSystemLayoutLabelAssignPayload): Promise<ContentSystemLayoutLabelAssignResult> {
        const headers = this.getBasicHeaders();

        return this.httpClient
            .post<ContentSystemLayoutLabelAssignResult>(`${LABEL_URL}/assign`, payload, { headers })
            .then((response) => ApiService.handleResponse<ContentSystemLayoutLabelAssignResult>(response));
    }

    /**
     * Removes one label from the items and keeps the label.
     */
    unassign(labelId: string, layoutIds: string[]): Promise<ContentSystemLayoutLabelUnassignResult> {
        const headers = this.getBasicHeaders();

        return this.httpClient
            .post<ContentSystemLayoutLabelUnassignResult>(`${LABEL_URL}/unassign`, { labelId, layoutIds }, { headers })
            .then((response) => ApiService.handleResponse<ContentSystemLayoutLabelUnassignResult>(response));
    }
}

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- the class is private, see its doc comment
export default ContentSystemLayoutLabelApiService;
