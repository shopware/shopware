import ApiService from '../api.service';

/**
 * Gateway for the API end point "user"
 * @class
 * @extends ApiService
 * @sw-package fundamentals@framework
 */
class UserApiService extends ApiService {
    constructor(httpClient, loginService, apiEndpoint = 'user') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'userService';
    }

    async getMfaPolicy() {
        const { data } = await this.httpClient.get('/_action/user/mfa-policy', { headers: this.getBasicHeaders() });
        return data.rules;
    }

    async saveMfaPolicy(rules, access) {
        const headers = this.getBasicHeaders({ Authorization: `Bearer ${access}` });
        const { data } = await this.httpClient.post('/_action/user/mfa-policy', { rules }, { headers });
        return data.rules;
    }

    async getMfaStates() {
        const { data } = await this.httpClient.get('/_action/user/mfa', { headers: this.getBasicHeaders() });
        return data.states;
    }

    async resetMfa(userId, access) {
        const headers = this.getBasicHeaders({ Authorization: `Bearer ${access}` });
        const { data } = await this.httpClient.post(`/_action/user/${userId}/reset-mfa`, {}, { headers });
        return data.ticket;
    }

    /**
     * Get information of the logged in user
     *
     * @param {Object} [additionalParams = {}]
     * @param {Object} [additionalHeaders = {}]
     * @returns {Promise<T>}
     */
    getUser(additionalParams = {}, additionalHeaders = {}) {
        const params = additionalParams;
        const headers = this.getBasicHeaders(additionalHeaders);

        return this.httpClient
            .get('/_info/me', {
                params,
                headers,
            })
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }

    saveMcpAllowlist(userId, allowlist, additionalHeaders = {}) {
        const headers = this.getBasicHeaders(additionalHeaders);

        return this.httpClient.post(`/_action/user/${userId}/mcp-allowlist`, { allowlist }, { headers }).then((response) => {
            return ApiService.handleResponse(response);
        });
    }

    /**
     * Update information of the logged in user
     *
     * @param {Object} [additionalParams = {}]
     * @param {Object} [additionalHeaders = {}]
     * @returns {Promise<T>}
     */
    updateUser(additionalParams = {}, additionalHeaders = {}) {
        const data = additionalParams;
        const headers = this.getBasicHeaders(additionalHeaders);

        return this.httpClient
            .patch('/_info/me', data, {
                headers,
            })
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }
}

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default UserApiService;
