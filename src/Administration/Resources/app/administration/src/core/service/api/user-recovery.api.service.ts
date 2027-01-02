import type { HttpClient } from 'src/core/factory/http-client.types';
import type { LoginService } from '../login.service';
import ApiService from '../api.service';

/**
 * Custom gateway for the "user/user-recovery" routes
 * @class
 * @extends ApiService
 * @sw-package fundamentals@framework
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default class UserRecoveryApiService extends ApiService {
    context: unknown;

    constructor(httpClient: HttpClient, loginService: LoginService, apiEndpoint = 'user') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'userRecoveryService';
        this.context = Shopware.Context;
    }

    createRecovery(email: string) {
        const apiRoute = `/_action/${this.getApiBasePath()}/user-recovery`;

        return this.httpClient
            .post(
                apiRoute,
                {
                    email: email,
                },
                {
                    params: {},
                    headers: this.getBasicHeaders(),
                },
            )
            .then((response) => {
                ApiService.handleResponse(response);
            });
    }

    /**
     * @deprecated tag:v6.8.0 - Use checkToken() instead.
     */
    checkHash(hash: string) {
        Shopware.Feature.triggerDeprecationOrThrow(
            'V6_8_0_0',
            'userRecoveryService.checkHash() is deprecated. Use checkToken() instead.',
        );

        return this.checkToken(hash);
    }

    checkToken(token: string) {
        const apiRoute = `/_action/${this.getApiBasePath()}/user-recovery/token/check`;

        return this.httpClient
            .post(
                apiRoute,
                {
                    token: token,
                },
                {
                    headers: this.getBasicHeaders(),
                },
            )
            .then((response) => {
                ApiService.handleResponse(response);
            });
    }

    updateUserPassword(token: string, password: string, passwordConfirm: string) {
        const apiRoute = `/_action/${this.getApiBasePath()}/user-recovery/password`;

        return this.httpClient
            .patch(
                apiRoute,
                {
                    token: token,
                    password: password,
                    passwordConfirm: passwordConfirm,
                },
                {
                    params: {},
                    headers: this.getBasicHeaders(),
                },
            )
            .then((response) => {
                ApiService.handleResponse(response);
            });
    }
}
