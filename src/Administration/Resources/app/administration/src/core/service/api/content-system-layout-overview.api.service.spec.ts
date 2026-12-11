/**
 * @sw-package discovery
 */

import MockAdapter from 'axios-mock-adapter';
import ContentSystemLayoutOverviewApiService from 'src/core/service/api/content-system-layout-overview.api.service';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import createLoginService from 'src/core/service/login.service';
import createHTTPClient from 'src/core/factory/http.factory';

function createService(): { service: ContentSystemLayoutOverviewApiService; clientMock: MockAdapter } {
    const context = Shopware.Context?.api || {};
    const client = createHTTPClient(context);
    const clientMock = new MockAdapter(client);
    const loginService = createLoginService(client, context);
    const service = new ContentSystemLayoutOverviewApiService(client, loginService);

    return { service, clientMock };
}

describe('contentSystemLayoutOverviewService', () => {
    /** @characterization */
    it('returns the items of the overview route', async () => {
        const { service, clientMock } = createService();
        const items: ContentSystemLayoutOverviewItem[] = [
            {
                id: 'layout-1',
                name: 'Product Detail',
                kind: 'product',
                status: 'published',
                lastEditedAt: '2026-12-01T10:00:00.000+00:00',
                createdAt: '2026-11-01T10:00:00.000+00:00',
                usage: 187,
                assignedCount: 7,
                unused: false,
                default: true,
                defaultSalesChannels: [],
            },
        ];

        clientMock.onGet('/_action/content-system/layout/overview').reply(200, { items });

        await expect(service.getItems()).resolves.toEqual(items);
    });

    /** @characterization */
    it('returns an empty array when the response has no items', async () => {
        const { service, clientMock } = createService();

        clientMock.onGet('/_action/content-system/layout/overview').reply(200, {});

        await expect(service.getItems()).resolves.toEqual([]);
    });

    /** @characterization */
    it('sends a new item to the create route and returns its id', async () => {
        const { service, clientMock } = createService();
        const payload = { name: 'Winter sale', kind: 'landing_page' as const, url: 'winter-sale', salesChannelIds: ['de'] };

        clientMock.onPost('/_action/content-system/layout/create').reply(200, { id: 'layout-1', landingPageId: 'page-1' });

        await expect(service.create(payload)).resolves.toEqual({ id: 'layout-1', landingPageId: 'page-1' });
        expect(JSON.parse(clientMock.history.post[0].data as string)).toEqual(payload);
    });
});
