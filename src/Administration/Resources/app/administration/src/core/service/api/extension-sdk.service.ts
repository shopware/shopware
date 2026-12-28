/**
 * @sw-package framework
 */

import type { HttpClient, HttpResponse } from 'src/core/factory/http-client.types';
import ApiService from '../api.service';
import type { LoginService } from '../login.service';

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export type action = {
    url: string;
    entity: string;
    action: string;
    appName: string;
};

/**
 * @internal Only to be used by the extension sdk
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default class ExtensionSdkService extends ApiService {
    constructor(httpClient: HttpClient, loginService: LoginService) {
        super(httpClient, loginService, 'extension-sdk', 'application/json');

        this.name = 'extensionSdkService';
    }

    runAction(action: action, entityIdList: string[]): Promise<unknown> {
        return this.httpClient
            .post(
                `/_action/${this.getApiBasePath()}/run-action`,
                {
                    ...action,
                    ids: entityIdList,
                },
                {
                    params: {},
                    headers: this.getBasicHeaders(),
                },
            )
            .then((response: HttpResponse<unknown>) => {
                ApiService.handleResponse(response);
            });
    }

    signIframeSrc(appName: string, src: string): Promise<unknown> {
        return this.httpClient
            .post(
                `/_action/${this.getApiBasePath()}/sign-uri`,
                {
                    appName,
                    uri: src,
                },
                {
                    params: {},
                    headers: this.getBasicHeaders(),
                },
            )
            .then((response: HttpResponse<unknown>) => {
                return ApiService.handleResponse(response);
            });
    }

    getAclToken(appName: string): Promise<{ token: string; expiresAt: string }> {
        return this.httpClient
            .post(
                `/app-system/${encodeURIComponent(appName)}/acl-token`,
                {},
                {
                    params: {},
                    headers: this.getBasicHeaders(),
                },
            )
            .then((response: HttpResponse<{ token: string; expiresAt: string }>) => {
                return ApiService.handleResponse(response);
            });
    }
}
