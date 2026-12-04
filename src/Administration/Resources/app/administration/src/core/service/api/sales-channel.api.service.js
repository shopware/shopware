import ApiService from '../api.service';

/**
 * Gateway for the API end point "application"
 * @class
 * @extends ApiService
 * @sw-package discovery
 */
class SalesChannelApiService extends ApiService {
    constructor(httpClient, loginService, apiEndpoint = 'sales-channel') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'salesChannelService';
    }

    /**
     * Get the generated access key and secret access key from the API
     *
     * @param {Object} additionalParams
     * @param {Object} additionalHeaders
     * @returns {Promise<T>}
     */
    generateKey(additionalParams = {}, additionalHeaders = {}) {
        const params = additionalParams;
        const headers = this.getBasicHeaders(additionalHeaders);

        return this.httpClient
            .get('/_action/access-key/sales-channel', {
                params,
                headers,
            })
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }

    /**
     * Returns only whether a maintenance password is set, never the password or its hash
     *
     * @param {string} salesChannelId
     * @returns {Promise<{ isSet: boolean }>}
     */
    getMaintenancePasswordStatus(salesChannelId) {
        return this.httpClient
            .get(`/_action/sales-channel/${salesChannelId}/maintenance-password`, {
                headers: this.getBasicHeaders(),
            })
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }

    /**
     * Sets the maintenance password, an empty password removes it
     *
     * @param {string} salesChannelId
     * @param {string} password
     * @returns {Promise<void>}
     */
    saveMaintenancePassword(salesChannelId, password) {
        return this.httpClient
            .post(
                `/_action/sales-channel/${salesChannelId}/maintenance-password`,
                { password },
                {
                    headers: this.getBasicHeaders(),
                },
            )
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }
}

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default SalesChannelApiService;
