import DashboardNewsService from 'src/core/service/api/dashboard-news.api.service';
import createLoginService from 'src/core/service/login.service';
import createHTTPClient from 'src/core/factory/http.factory';
import MockAdapter from 'axios-mock-adapter';
import fixture from 'src/module/sw-dashboard/_fixtures/dashboard-news.fixture.json';

function createService() {
    const context = Shopware.Context?.api || {};
    const client = createHTTPClient(context);
    const clientMock = new MockAdapter(client);
    const loginService = createLoginService(client, context);
    const service = new DashboardNewsService(client, loginService);

    return { service, clientMock, loginService };
}

/**
 * @sw-package after-sales
 */
describe('dashboardNewsService', () => {
    /** @characterization */
    it('is registered under its service name', () => {
        const { service } = createService();

        expect(service).toBeInstanceOf(DashboardNewsService);
        expect(service.name).toBe('dashboardNewsService');
    });

    /** @characterization */
    it('returns the items', async () => {
        const { service, clientMock, loginService } = createService();
        clientMock.onGet('_admin/dashboard/news').reply(200, fixture);

        await expect(service.getNews()).resolves.toEqual(fixture);
        expect(clientMock.history.get[0].headers?.Authorization).toBe(`Bearer ${loginService.getToken()}`);
    });

    /** @characterization */
    it('returns an empty list', async () => {
        const { service, clientMock } = createService();
        clientMock.onGet('_admin/dashboard/news').reply(200, { items: [] });

        await expect(service.getNews()).resolves.toEqual({ items: [] });
    });

    /** @characterization */
    it('rejects on a server error', async () => {
        const { service, clientMock } = createService();
        clientMock.onGet('_admin/dashboard/news').reply(500);

        await expect(service.getNews()).rejects.toMatchObject({ response: { status: 500 } });
    });
});
