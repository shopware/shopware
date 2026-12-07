/**
 * @sw-package framework
 */

import MockAdapter from 'axios-mock-adapter';
import ContentSystemLayoutWriteApiService from 'src/core/service/api/content-system-layout-write.api.service';
import createLoginService from 'src/core/service/login.service';
import createHTTPClient from 'src/core/factory/http.factory';

function createService(): { service: ContentSystemLayoutWriteApiService; clientMock: MockAdapter } {
    const context = Shopware.Context?.api || {};
    const client = createHTTPClient(context);
    const clientMock = new MockAdapter(client);
    const loginService = createLoginService(client, context);

    return { service: new ContentSystemLayoutWriteApiService(client, loginService), clientMock };
}

describe('contentSystemLayoutWriteService', () => {
    it('reads the live revisions of several layouts in one request', async () => {
        const { service, clientMock } = createService();
        clientMock
            .onPost('/_action/content-system/layout/live-revisions')
            .reply(200, { liveRevisionIds: { 'layout-1': 'live-1', 'layout-2': 'live-2' } });

        await expect(service.liveRevisionIds(['layout-1', 'layout-2'])).resolves.toEqual({
            'layout-1': 'live-1',
            'layout-2': 'live-2',
        });
        expect(clientMock.history.post).toHaveLength(1);
        expect(JSON.parse(clientMock.history.post[0].data as string)).toEqual({ ids: ['layout-1', 'layout-2'] });
    });

    it('resolves the empty array the server answers when it knows none of the layouts', async () => {
        const { service, clientMock } = createService();
        clientMock.onPost('/_action/content-system/layout/live-revisions').reply(200, { liveRevisionIds: [] });

        await expect(service.liveRevisionIds(['layout-1'])).resolves.toEqual([]);
    });

    it('posts the rows and resolves the new live revision ids', async () => {
        const { service, clientMock } = createService();
        const rows = [
            {
                id: 'layout-1',
                expectedHeadRevisionId: 'live-1',
                layout: [{ id: 'text-1', component: 'Sw:Content:Text' }],
                fields: { name: 'Landing page' },
            },
        ];
        clientMock.onPost('/_action/content-system/layout/write').reply(200, { liveRevisionIds: { 'layout-1': 'live-2' } });

        await expect(service.write(rows)).resolves.toEqual({ 'layout-1': 'live-2' });
        expect(JSON.parse(clientMock.history.post[0].data as string)).toEqual({ rows });
    });
});
