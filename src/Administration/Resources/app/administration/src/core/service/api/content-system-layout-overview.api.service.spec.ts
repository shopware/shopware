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
    it('sends the request of a page to the overview route and returns the page', async () => {
        const { service, clientMock } = createService();
        const item: ContentSystemLayoutOverviewItem = {
            id: 'layout-1',
            name: 'Community',
            kind: 'landing_page',
            status: 'published',
            lastEditedAt: '2026-12-01T10:00:00.000+00:00',
            createdAt: '2026-11-01T10:00:00.000+00:00',
            usage: null,
            assignedCount: 1,
            keptLandingPageCount: 0,
            unused: false,
            default: false,
            defaultSalesChannels: [],
            workspaces: [{ id: 'workspace-1', name: 'Hero ideas', change: null }],
            labelIds: [],
        };
        const page = {
            items: [item],
            total: 26,
            totalWithoutSearch: 30,
            page: 2,
            selected: item,
            views: { all: 30, product: 3, category: 2, landing_page: 25, unused: 4 },
            defaults: { product: 'layout-2', category: null },
            workspaces: [
                {
                    id: 'workspace-1',
                    name: 'Hero ideas',
                    itemCount: 1,
                    createdAt: '2026-11-20T08:00:00.000+00:00',
                    createdBy: { id: 'user-1', name: 'Ben Maier', avatarUrl: null },
                },
            ],
        };
        const request = { view: 'landing_page' as const, term: 'sale', page: 2, limit: 25, selectedId: 'layout-1' };

        clientMock.onPost('/_action/content-system/layout/overview', request).reply(200, page);

        await expect(service.getOverview(request)).resolves.toEqual(page);
    });

    /** @characterization */
    it('returns an empty first page when the response has no values', async () => {
        const { service, clientMock } = createService();

        clientMock.onPost('/_action/content-system/layout/overview', {}).reply(200, {});

        await expect(service.getOverview()).resolves.toEqual({
            items: [],
            total: 0,
            totalWithoutSearch: 0,
            page: 1,
            selected: null,
            views: { all: 0, product: 0, category: 0, landing_page: 0, unused: 0 },
            defaults: {},
            workspaces: [],
        });
    });

    /** @characterization */
    it('sends a new item to the create route and returns its id', async () => {
        const { service, clientMock } = createService();
        const payload = { name: 'Winter sale', kind: 'landing_page' as const, url: 'winter-sale', salesChannelIds: ['de'] };

        clientMock.onPost('/_action/content-system/layout/create').reply(200, { id: 'layout-1', landingPageId: 'page-1' });

        await expect(service.create(payload)).resolves.toEqual({ id: 'layout-1', landingPageId: 'page-1' });
        expect(JSON.parse(clientMock.history.post[0].data as string)).toEqual(payload);
    });

    /** @characterization */
    it('sends a copy to the copy route of the layout and returns the copy', async () => {
        const { service, clientMock } = createService();
        const copy = { id: 'layout-2', name: 'Summer sale (Copy)', originalHasUnpublishedChanges: true };

        clientMock.onPost('/_action/content-system/layout/layout-1/copy').reply(200, copy);

        await expect(service.copy('layout-1')).resolves.toEqual(copy);
    });

    /** @characterization */
    it('sends a delete to the route of the layout', async () => {
        const { service, clientMock } = createService();

        clientMock.onDelete('/_action/content-system/layout/layout-1').reply(204);

        await expect(service.delete('layout-1')).resolves.toBeUndefined();
        expect(clientMock.history.delete).toHaveLength(1);
        expect(clientMock.history.delete[0].params).toEqual({});
    });

    /** @characterization */
    it('sends the number of landing pages the merchant confirmed with the delete of a page', async () => {
        const { service, clientMock } = createService();

        clientMock.onDelete('/_action/content-system/layout/layout-1').reply(204);

        await service.delete('layout-1', 2);

        expect(clientMock.history.delete[0].params).toEqual({ landingPageCount: 2 });
    });

    /** @characterization */
    it('sends the changed assignments to the assignment route of the layout', async () => {
        const { service, clientMock } = createService();
        const payload = { assign: ['product-1'], unassign: ['product-2'] };

        clientMock.onPost('/_action/content-system/layout/layout-1/assignments').reply(204);

        await expect(service.changeAssignments('layout-1', payload)).resolves.toBeUndefined();
        expect(JSON.parse(clientMock.history.post[0].data as string)).toEqual(payload);
    });

    /** @characterization */
    it('reads the sales channels that keep their own default from the default route of the layout', async () => {
        const { service, clientMock } = createService();
        const keptDefault = {
            salesChannelId: 'b2b',
            salesChannelName: 'Madame Pinsel B2B',
            layoutId: 'product-detail-b2b',
            layoutName: 'Product Detail B2B',
        };

        clientMock.onGet('/_action/content-system/layout/layout-1/default').reply(200, { keptDefaults: [keptDefault] });
        clientMock.onGet('/_action/content-system/layout/layout-2/default').reply(200, {});

        await expect(service.getKeptDefaults('layout-1')).resolves.toEqual([keptDefault]);
        await expect(service.getKeptDefaults('layout-2')).resolves.toEqual([]);
    });

    /** @characterization */
    it('sends the new default to the default route of the layout', async () => {
        const { service, clientMock } = createService();

        clientMock.onPost('/_action/content-system/layout/layout-1/default').reply(204);

        await expect(service.makeDefault('layout-1')).resolves.toBeUndefined();
        expect(clientMock.history.post).toHaveLength(1);
    });
});
