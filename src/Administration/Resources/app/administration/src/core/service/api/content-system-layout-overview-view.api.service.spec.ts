/**
 * @sw-package discovery
 */

import MockAdapter from 'axios-mock-adapter';
import ContentSystemLayoutOverviewViewApiService from 'src/core/service/api/content-system-layout-overview-view.api.service';
import type { ContentSystemLayoutOverviewSavedView } from 'src/core/service/api/content-system-layout-overview-view.api.service';
import createLoginService from 'src/core/service/login.service';
import createHTTPClient from 'src/core/factory/http.factory';

const ROUTE = '/_action/content-system/layout/overview-view';

const view: ContentSystemLayoutOverviewSavedView = {
    id: 'view-1',
    name: 'Offline pages',
    shared: false,
    isOwner: true,
    state: {
        baseView: 'all',
        filter: { kinds: ['landing_page'], statuses: [], recent: false, unused: true },
        sort: { field: 'name', direction: 'asc' },
        columns: [
            'status',
            'created',
        ],
    },
    createdAt: '2026-12-10T09:30:00+00:00',
    updatedAt: null,
};

function createService(): { service: ContentSystemLayoutOverviewViewApiService; clientMock: MockAdapter } {
    const context = Shopware.Context?.api || {};
    const client = createHTTPClient(context);
    const clientMock = new MockAdapter(client);
    const loginService = createLoginService(client, context);
    const service = new ContentSystemLayoutOverviewViewApiService(client, loginService);

    return { service, clientMock };
}

describe('contentSystemLayoutOverviewViewService', () => {
    /** @characterization */
    it('returns the views of the list route', async () => {
        const { service, clientMock } = createService();

        clientMock.onGet(ROUTE).reply(200, { views: [view] });

        await expect(service.getViews()).resolves.toEqual([view]);
    });

    /** @characterization */
    it('returns an empty array when the response has no views', async () => {
        const { service, clientMock } = createService();

        clientMock.onGet(ROUTE).reply(200, {});

        await expect(service.getViews()).resolves.toEqual([]);
    });

    /** @characterization */
    it('sends a new view to the create route and returns the saved view', async () => {
        const { service, clientMock } = createService();
        const payload = { name: view.name, shared: view.shared, state: view.state };

        clientMock.onPost(ROUTE).reply(200, view);

        await expect(service.createView(payload)).resolves.toEqual(view);
        expect(JSON.parse(clientMock.history.post[0].data as string)).toEqual(payload);
    });

    /** @characterization */
    it('sends only the changed fields of a view to its update route', async () => {
        const { service, clientMock } = createService();
        const renamed = { ...view, name: 'Autumn campaign' };

        clientMock.onPatch(`${ROUTE}/view-1`).reply(200, renamed);

        await expect(service.updateView('view-1', { name: 'Autumn campaign' })).resolves.toEqual(renamed);
        expect(JSON.parse(clientMock.history.patch[0].data as string)).toEqual({ name: 'Autumn campaign' });
    });

    /** @characterization */
    it('deletes a view through its route', async () => {
        const { service, clientMock } = createService();

        clientMock.onDelete(`${ROUTE}/view-1`).reply(204);

        await expect(service.deleteView('view-1')).resolves.toBeUndefined();
        expect(clientMock.history.delete).toHaveLength(1);
    });

    /** @characterization */
    it('rejects when the server rejects the change of a view of another user', async () => {
        const { service, clientMock } = createService();

        clientMock
            .onDelete(`${ROUTE}/view-1`)
            .reply(403, { errors: [{ code: 'CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_NOT_OWNED' }] });

        await expect(service.deleteView('view-1')).rejects.toBeDefined();
    });
});
