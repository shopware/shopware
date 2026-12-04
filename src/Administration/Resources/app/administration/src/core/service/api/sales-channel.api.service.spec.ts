/**
 * @sw-package discovery
 */
import MockAdapter from 'axios-mock-adapter';
import SalesChannelApiService from './sales-channel.api.service';
import createHTTPClient from '../../factory/http.factory';
import createLoginService from '../login.service';

const salesChannelId = '1a2b3c4d';
const maintenancePasswordUrl = `/api/_action/sales-channel/${salesChannelId}/maintenance-password`;

function createSalesChannelApiService() {
    const client = createHTTPClient(Shopware.Context.api);
    const clientMock = new MockAdapter(client);
    const loginService = createLoginService(client, Shopware.Context.api);
    const service = new SalesChannelApiService(client, loginService);

    return { service, clientMock };
}

describe('core/service/api/sales-channel.api.service', () => {
    it('should load whether a maintenance password is set', async () => {
        const { service, clientMock } = createSalesChannelApiService();
        clientMock.onGet(maintenancePasswordUrl).reply(200, { isSet: true });

        const status = await service.getMaintenancePasswordStatus(salesChannelId);

        expect(status).toEqual({ isSet: true });
    });

    it('should send the maintenance password', async () => {
        const { service, clientMock } = createSalesChannelApiService();
        clientMock.onPost(maintenancePasswordUrl).reply(204);

        await service.saveMaintenancePassword(salesChannelId, 'a-valid-password');

        expect(clientMock.history.post).toHaveLength(1);
        expect(JSON.parse(clientMock.history.post[0].data as string)).toEqual({ password: 'a-valid-password' });
    });

    it('should send an empty password to remove the maintenance password', async () => {
        const { service, clientMock } = createSalesChannelApiService();
        clientMock.onPost(maintenancePasswordUrl).reply(204);

        await service.saveMaintenancePassword(salesChannelId, '');

        expect(JSON.parse(clientMock.history.post[0].data as string)).toEqual({ password: '' });
    });

    it('should reject when saving the maintenance password fails', async () => {
        const { service, clientMock } = createSalesChannelApiService();
        clientMock.onPost(maintenancePasswordUrl).reply(400, {
            errors: [{ code: 'SYSTEM__MAINTENANCE_PASSWORD_INVALID_LENGTH' }],
        });

        await expect(service.saveMaintenancePassword(salesChannelId, 'short')).rejects.toMatchObject({
            response: { status: 400 },
        });
    });
});
