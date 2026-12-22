/**
 * @sw-package checkout
 */
import type { SubContainer } from 'src/global.types';
import type { HttpClient } from 'src/core/factory/http-client.types';
import ApiService from 'src/core/service/api.service';
import type { LoginService } from 'src/core/service/login.service';

declare global {
    interface ServiceContainer extends SubContainer<'service'> {
        testSessionApiService: TestSessionApiService;
    }
}

/**
 * @private
 */
export type TestSession = {
    token: string;
    expiresAt: string;
    domains: {
        id: string;
        url: string;
        startUrl: string;
    }[];
};

/**
 * Issues a test session token with a start URL per domain.
 *
 * @private
 */
export default class TestSessionApiService extends ApiService {
    constructor(httpClient: HttpClient, loginService: LoginService, apiEndpoint = 'test-session') {
        super(httpClient, loginService, apiEndpoint, 'application/json');

        this.name = 'testSessionApiService';
    }

    async create(salesChannelId: string): Promise<TestSession> {
        const response = await this.httpClient.post<TestSession>(
            `/_action/${this.getApiBasePath(salesChannelId)}`,
            {},
            { headers: this.getBasicHeaders() },
        );

        return response.data;
    }
}

Shopware.Application.addServiceProvider('testSessionApiService', () => {
    return new TestSessionApiService(Shopware.Application.getContainer('init').httpClient, Shopware.Service('loginService'));
});
