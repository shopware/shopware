import DocumentApiService from 'src/core/service/api/document.api.service';
import createLoginService from 'src/core/service/login.service';
import createHTTPClient from 'src/core/factory/http.factory';
import MockAdapter from 'axios-mock-adapter';
import { allowDeprecation, deprecations } from 'test/_helper_/deprecations';

/**
 * @sw-package checkout
 */

function getDocumentApiService() {
    const client = createHTTPClient();
    const clientMock = new MockAdapter(client);
    const loginService = createLoginService(client, Shopware.Context.api);

    const documentApiService = new DocumentApiService(client, loginService);
    return { documentApiService, clientMock };
}

function expectCreateDocumentFinished({ action }) {
    expect(action).toBe('create-document-finished');
}

function expectCreateDocumentFailed({ action }) {
    expect(action).toBe('create-document-fail');
}

describe('documentService', () => {
    beforeEach(() => {
        allowDeprecation(/^documentService\.\w+\(\) is deprecated/);
    });

    it('is registered correctly', async () => {
        const { documentApiService } = getDocumentApiService();
        expect(documentApiService).toBeInstanceOf(DocumentApiService);
    });

    it('is sending create document request correctly', async () => {
        const { documentApiService, clientMock } = getDocumentApiService();

        documentApiService.setListener(expectCreateDocumentFinished);

        const orderId = '4a4a687257644d52bf481b4c20e59213';
        let createRequestSent = false;

        clientMock
            .onPost('/_action/order/document/invoice/create', [
                {
                    orderId,
                    config: {
                        custom: { invoiceNumber: '1000' },
                        documentNumber: '1000',
                        documentComment: '',
                        documentDate: '2021-02-22T04:34:56.441Z',
                    },
                    referencedDocumentId: null,
                },
            ])
            .reply(() => {
                createRequestSent = true;
                return [
                    200,
                    {
                        data: [
                            {
                                documentId: '4d03324edcd0490b9180df8161c9167f',
                                documentDeepLink: 'COp6DlWc2JgUn3XOb7QzKXWcWIVrH8XN',
                            },
                        ],
                    },
                ];
            });

        const params = {
            custom: {
                invoiceNumber: '1000',
            },
            documentNumber: '1000',
            documentComment: '',
            documentDate: '2021-02-22T04:34:56.441Z',
        };

        await documentApiService.createDocument(orderId, 'invoice', params, null, {}, {});

        await flushPromises();
        expect(createRequestSent).toBeTruthy();
    });

    it('is sending create document request correctly with file', async () => {
        const { documentApiService, clientMock } = getDocumentApiService();

        documentApiService.setListener(expectCreateDocumentFinished);

        const orderId = '4a4a687257644d52bf481b4c20e59213';

        const config = {
            custom: {
                invoiceNumber: '1000',
            },
            documentNumber: '1000',
            documentComment: '',
            documentDate: '2021-02-22T04:34:56.441Z',
        };

        const documentId = '4d03324edcd0490b9180df8161c9167f';
        let createRequestSent = false;
        let uploadRequestSent = false;

        clientMock
            .onPost('/_action/order/document/invoice/create', [
                {
                    orderId,
                    config: {
                        custom: { invoiceNumber: '1000' },
                        documentNumber: '1000',
                        documentComment: '',
                        documentDate: '2021-02-22T04:34:56.441Z',
                    },
                    referencedDocumentId: null,
                    static: true,
                },
            ])
            .reply(() => {
                createRequestSent = true;
                return [
                    200,
                    {
                        data: [
                            {
                                documentId,
                                documentDeepLink: 'COp6DlWc2JgUn3XOb7QzKXWcWIVrH8XN',
                            },
                        ],
                    },
                ];
            });

        const file = new File(['test document'], 'upload_file.pdf', {
            type: 'application/pdf',
        });

        clientMock
            .onPost(`/_action/document/${documentId}/upload?fileName=${config.documentNumber}_upload_file&extension=pdf`)
            .reply(() => {
                uploadRequestSent = true;

                return [
                    200,
                    {
                        documentId: '4d03324edcd0490b9180df8161c9167f',
                        documentDeepLink: 'COp6DlWc2JgUn3XOb7QzKXWcWIVrH8XN',
                    },
                ];
            });

        await documentApiService.createDocument(orderId, 'invoice', config, null, null, {}, file);

        await flushPromises();

        expect(createRequestSent).toBeTruthy();
        expect(uploadRequestSent).toBeTruthy();
    });

    it('is sending create document request return error', async () => {
        const { documentApiService, clientMock } = getDocumentApiService();

        documentApiService.setListener(expectCreateDocumentFailed);

        const mockCreateDocumentEvent = jest.fn();
        documentApiService.setListener(mockCreateDocumentEvent);

        const orderId = '4a4a687257644d52bf481b4c20e59213';
        let requestSentCount = 0;

        clientMock.onPost('/_action/order/document/invoice/create').reply(() => {
            requestSentCount += 1;

            return [
                400,
                {
                    errors: [
                        {
                            status: '400',
                            code: 'DOCUMENT__NUMBER_ALREADY_EXISTS',
                            title: 'Bad Request',
                            detail: 'Document number 1000 has already been allocated.',
                            meta: {
                                parameters: {
                                    number: '1000',
                                },
                            },
                        },
                    ],
                },
            ];
        });

        const config = {
            custom: {
                invoiceNumber: '1000',
            },
            documentNumber: '1000',
            documentComment: '',
            documentDate: '2021-02-22T04:34:56.441Z',
        };

        await documentApiService.createDocument(orderId, 'invoice', config);

        clientMock.onPost('/_action/order/document/invoice/create').reply(() => {
            requestSentCount += 1;

            return [
                200,
                {
                    errors: {
                        [orderId]: {
                            status: '400',
                            code: 'DOCUMENT__NUMBER_ALREADY_EXISTS',
                            title: 'Bad Request',
                            detail: 'Document number 1000 has already been allocated.',
                            meta: {
                                parameters: {
                                    number: '1000',
                                },
                            },
                        },
                    },
                },
            ];
        });

        await documentApiService.createDocument(orderId, 'invoice', config);

        await flushPromises();

        expect(requestSentCount).toBe(2);
    });

    it('calls getDocumentPreview with correct endpoint', async () => {
        const { documentApiService, clientMock } = getDocumentApiService();

        let didRequest = false;
        const orderId = '4a4a687257644d52bf481b4c20e59213';
        const orderDeepLink = 'DEEP_LINK';
        const type = 'invoice';

        clientMock.onGet(`/_action/order/${orderId}/${orderDeepLink}/document/${type}/preview`).reply(() => {
            didRequest = true;

            return [
                200,
                {
                    documentId: '4d03324edcd0490b9180df8161c9167f',
                    documentDeepLink: 'COp6DlWc2JgUn3XOb7QzKXWcWIVrH8XN',
                },
            ];
        });

        documentApiService.getDocumentPreview(orderId, orderDeepLink, type, {});
        expect(didRequest).toBeTruthy();
    });

    it('handles an error when getDocumentPreview is being called', async () => {
        const { documentApiService, clientMock } = getDocumentApiService();

        documentApiService.setListener(expectCreateDocumentFailed);

        let didRequest = false;
        const orderId = '4a4a687257644d52bf481b4c20e59213';
        const orderDeepLink = 'DEEP_LINK';
        const type = 'invoice';
        const errorBody = {
            errors: [
                {
                    detail: 'some-error-detail',
                },
            ],
        };

        clientMock.onGet(`/_action/order/${orderId}/${orderDeepLink}/document/${type}/preview`).reply(() => {
            didRequest = true;

            return [
                500,
                new Blob([JSON.stringify(errorBody)], {
                    type: 'application/json',
                }),
            ];
        });

        documentApiService.getDocumentPreview(orderId, orderDeepLink, type, {});
        expect(didRequest).toBeTruthy();
    });

    /**
     * @characterization
     * @deprecated tag:v6.9.0 - Test will be removed with document generation v1.
     */
    it.deprecated('DOCUMENT_GENERATION_REWORK')(
        'notifies the listener about failed documents without reporting createDocumentEvent()',
        async () => {
            const { documentApiService, clientMock } = getDocumentApiService();
            const listener = jest.fn();
            documentApiService.setListener(listener);
            const error = { code: 'DOCUMENT__NUMBER_ALREADY_EXISTS' };

            clientMock.onPost('/_action/order/document/invoice/create').reply(400, { errors: [error] });
            clientMock
                .onGet('/_action/order/order-id/DEEP_LINK/document/invoice/preview')
                .reply(500, new Blob([JSON.stringify({ errors: [error] })], { type: 'application/json' }));

            await documentApiService.createDocument('order-id', 'invoice', {});
            await documentApiService.getDocumentPreview('order-id', 'DEEP_LINK', 'invoice', {});

            expect(listener).toHaveBeenNthCalledWith(1, { action: 'create-document-fail', payload: error });
            expect(listener).toHaveBeenNthCalledWith(2, { action: 'create-document-fail', payload: error });
            expect(deprecations).not.toHaveTriggered('documentService.createDocumentEvent()');
        },
    );

    it('calls getDocument with correct endpoint', async () => {
        const { documentApiService, clientMock } = getDocumentApiService();

        let didRequest = false;
        const documentId = '4a4a687257644d52bf481b4c20e59213';
        const deepLink = 'DEEP_LINK';
        const fileType = 'pdf';

        clientMock.onGet(`/_action/document/${documentId}/${deepLink}?fileType=${fileType}`).reply(() => {
            didRequest = true;

            return [200, ''];
        });

        documentApiService.getDocument(documentId, deepLink, {});
        expect(didRequest).toBeTruthy();
    });
});
