import ApiService from '../api.service';

/**
 * Custom gateway for the "user/user-recovery" routes
 * @class
 * @extends ApiService
 * @sw-package fundamentals@framework
 */
class UserRecoveryApiService extends ApiService {
    constructor(httpClient, loginService, apiEndpoint = 'user') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'userRecoveryService';
        this.context = Shopware.Context;
    }

    createRecovery(email) {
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

    checkHash(hash) {
        return this.checkToken(hash);
    }

    checkToken(token) {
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

    updateUserPassword(token, password, passwordConfirm) {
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

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default UserRecoveryApiService;
