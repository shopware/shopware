/**
 * @sw-package framework
 */

import MockAdapter from 'axios-mock-adapter';
import ContentSystemLayoutDraftMutationApiService from './content-system-layout-draft-mutation.api.service';
import createLoginService from '../login.service';
import createHTTPClient from '../../factory/http.factory';

function createService(): { service: ContentSystemLayoutDraftMutationApiService; clientMock: MockAdapter } {
    const context = Shopware.Context?.api || {};
    const client = createHTTPClient(context);
    const clientMock = new MockAdapter(client);
    const loginService = createLoginService(client, context);

    return {
        service: new ContentSystemLayoutDraftMutationApiService(client, loginService),
        clientMock,
    };
}

describe('contentSystemLayoutDraftMutationService', () => {
    it('diagnoses a draft layout with its root source and root associations', async () => {
        const { service, clientMock } = createService();
        const payload = {
            layout: [{ id: 'text', component: 'Sw:Content:Text' }],
            rootAssociations: ['media', 'manufacturer.media'],
            rootSource: 'category',
        };
        const response = {
            resolutions: {},
            diagnostics: {
                wellFormed: true,
                resolvable: false,
                violations: [
                    {
                        code: 'invalid_mapping',
                        scope: 'binding',
                        severity: 'error',
                        elementId: 'text',
                        key: 'text',
                        message: 'Invalid mapping',
                        candidates: [],
                    },
                ],
            },
        };

        clientMock.onPost('/_action/content-system/layout/diagnose', payload).reply(200, response);

        await expect(service.diagnose(payload)).resolves.toEqual(response);
    });

    it.each([
        [
            'mapProperty',
            'map-property',
            { elementId: 'element-1', propertyKey: 'text', source: { type: 'root', id: 'product', path: 'name' } },
        ],
        [
            'unmapProperty',
            'unmap-property',
            { elementId: 'element-1', propertyKey: 'text' },
        ],
    ] as const)('posts %s to the dedicated endpoint', async (method, endpoint, operationPayload) => {
        const { service, clientMock } = createService();
        const payload = { layout: [], rootAssociations: ['media'], rootSource: 'product', ...operationPayload };
        const response = {
            layout: [],
            rootAssociations: ['media', 'manufacturer'],
            resolutions: {},
            diagnostics: { wellFormed: true, resolvable: true, violations: [] },
            affectedElementIds: ['element-1'],
            orphaned: [],
            droppedWiring: [],
            droppedProperties: {},
        };

        clientMock.onPost(`/_action/content-system/layout/${endpoint}`, payload).reply(200, response);

        await expect(service[method](payload as never)).resolves.toEqual(response);
    });
});
