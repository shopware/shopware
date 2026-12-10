/**
 * @sw-package checkout
 */
import type { HttpClient } from 'src/core/factory/http-client.types';
import type { LoginService } from 'src/core/service/login.service';
import TestSessionApiService from './test-session.api.service';

describe('src/module/sw-sales-channel/service/test-session.api.service', () => {
    /** @characterization */
    it('registers as the testSessionApiService that the test mode modal injects', () => {
        expect(Shopware.Service('testSessionApiService')).toBeInstanceOf(TestSessionApiService);
    });

    /** @characterization */
    it('creates a test session for the sales channel with the admin token', async () => {
        const testSession = {
            token: 'test-session-token',
            expiresAt: '2026-12-01T12:15:00+00:00',
            salesChannelId: 'sales-channel-id',
            domains: [{ id: 'domain-id', url: 'https://shop.test', startUrl: 'https://shop.test/test-session/start' }],
        };
        const httpClient = { post: jest.fn().mockResolvedValue({ data: testSession, headers: {} }) };
        const loginService = { getToken: () => 'admin-token' };

        const service = new TestSessionApiService(
            httpClient as unknown as HttpClient,
            loginService as unknown as LoginService,
        );

        await expect(service.create('sales-channel-id')).resolves.toEqual(testSession);
        expect(httpClient.post).toHaveBeenCalledWith(
            '/_action/test-session/sales-channel-id',
            {},
            {
                headers: expect.objectContaining({
                    Authorization: 'Bearer admin-token',
                    'Content-Type': 'application/json',
                }) as Record<string, string>,
            },
        );
    });
});
