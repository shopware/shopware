/**
 * @sw-package discovery
 */

import MockAdapter from 'axios-mock-adapter';
import ContentSystemLayoutLabelApiService from 'src/core/service/api/content-system-layout-label.api.service';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import createLoginService from 'src/core/service/login.service';
import createHTTPClient from 'src/core/factory/http.factory';

const LABEL_URL = '/_action/content-system/layout/label';

function createService(): { service: ContentSystemLayoutLabelApiService; clientMock: MockAdapter } {
    const context = Shopware.Context?.api || {};
    const client = createHTTPClient(context);
    const clientMock = new MockAdapter(client);
    const loginService = createLoginService(client, context);
    const service = new ContentSystemLayoutLabelApiService(client, loginService);

    return { service, clientMock };
}

describe('contentSystemLayoutLabelService', () => {
    /** @characterization */
    it('returns the labels of the list route', async () => {
        const { service, clientMock } = createService();
        const labels: ContentSystemLayoutLabel[] = [
            { id: 'label-legal', name: 'Legal', color: 'grey', itemCount: 1 },
        ];

        clientMock.onGet(LABEL_URL).reply(200, { labels });

        await expect(service.getLabels()).resolves.toEqual(labels);
    });

    /** @characterization */
    it('returns no labels when the response has none', async () => {
        const { service, clientMock } = createService();

        clientMock.onGet(LABEL_URL).reply(200, {});

        await expect(service.getLabels()).resolves.toEqual([]);
    });

    /** @characterization */
    it('sends a new label to the create route and returns it', async () => {
        const { service, clientMock } = createService();

        clientMock.onPost(LABEL_URL).reply(200, { id: 'label-legal', name: 'Legal', color: 'grey' });

        await expect(service.createLabel({ name: 'Legal', color: 'grey' })).resolves.toEqual({
            id: 'label-legal',
            name: 'Legal',
            color: 'grey',
        });
        expect(JSON.parse(clientMock.history.post[0].data as string)).toEqual({ name: 'Legal', color: 'grey' });
    });

    /** @characterization */
    it('sends the name and the colour of a label to the route of this label', async () => {
        const { service, clientMock } = createService();

        clientMock.onPatch(`${LABEL_URL}/label-legal`).reply(200, { id: 'label-legal', name: 'Law', color: 'purple' });

        await expect(service.updateLabel('label-legal', { name: 'Law', color: 'purple' })).resolves.toEqual({
            id: 'label-legal',
            name: 'Law',
            color: 'purple',
        });
        expect(JSON.parse(clientMock.history.patch[0].data as string)).toEqual({ name: 'Law', color: 'purple' });
    });

    /** @characterization */
    it('deletes a label through the route of this label', async () => {
        const { service, clientMock } = createService();

        clientMock.onDelete(`${LABEL_URL}/label-legal`).reply(204);

        await expect(service.deleteLabel('label-legal')).resolves.toBeUndefined();
        expect(clientMock.history.delete).toHaveLength(1);
    });

    /** @characterization */
    it('rejects when the server rejects a request', async () => {
        const { service, clientMock } = createService();

        clientMock.onDelete(`${LABEL_URL}/label-legal`).reply(404, {
            errors: [{ code: 'CONTENT_SYSTEM__LAYOUT_LABEL_NOT_FOUND' }],
        });

        await expect(service.deleteLabel('label-legal')).rejects.toMatchObject({ response: { status: 404 } });
    });

    /** @characterization */
    it('sends a label that exists and the items to the assign route and returns the result', async () => {
        const { service, clientMock } = createService();
        const result = {
            label: { id: 'label-legal', name: 'Legal', color: 'grey' },
            created: false,
            assigned: 1,
            notAssigned: 1,
            notAssignedLayoutIds: ['layout-2'],
        };
        const payload = {
            labelId: 'label-legal',
            layoutIds: [
                'layout-1',
                'layout-2',
            ],
        };

        clientMock.onPost(`${LABEL_URL}/assign`).reply(200, result);

        await expect(service.assign(payload)).resolves.toEqual(result);
        expect(JSON.parse(clientMock.history.post[0].data as string)).toEqual(payload);
    });

    /** @characterization */
    it('sends a new label and the items to the assign route', async () => {
        const { service, clientMock } = createService();
        const payload = { label: { name: 'Summer', color: 'yellow' as const }, layoutIds: ['layout-1'] };

        clientMock.onPost(`${LABEL_URL}/assign`).reply(200, {
            label: { id: 'label-summer', name: 'Summer', color: 'yellow' },
            created: true,
            assigned: 1,
            notAssigned: 0,
            notAssignedLayoutIds: [],
        });

        await expect(service.assign(payload)).resolves.toMatchObject({ created: true, label: { id: 'label-summer' } });
        expect(JSON.parse(clientMock.history.post[0].data as string)).toEqual(payload);
    });

    /** @characterization */
    it('sends the label and the items to the unassign route and returns the result', async () => {
        const { service, clientMock } = createService();
        const result = { unassigned: 1, notUnassigned: 0, notUnassignedLayoutIds: [] };

        clientMock.onPost(`${LABEL_URL}/unassign`).reply(200, result);

        await expect(service.unassign('label-legal', ['layout-1'])).resolves.toEqual(result);
        expect(JSON.parse(clientMock.history.post[0].data as string)).toEqual({
            labelId: 'label-legal',
            layoutIds: ['layout-1'],
        });
    });
});
