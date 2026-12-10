import DocumentV2ApiService from './documentV2.api.service';
import createLoginService from '../login.service';
import createHTTPClient from '../../factory/http.factory';
import MockAdapter from 'axios-mock-adapter';

/**
 * @sw-package after-sales
 */

function createDocumentV2ApiService() {
    const client = createHTTPClient();
    const clientMock = new MockAdapter(client);
    const loginService = createLoginService(client, Shopware.Context.api);
    const documentV2ApiService = new DocumentV2ApiService(client, loginService);

    return { documentV2ApiService, clientMock };
}

describe('documentV2ApiService', () => {
    it('is registered correctly', async () => {
        const { documentV2ApiService } = createDocumentV2ApiService();

        expect(documentV2ApiService).toBeInstanceOf(DocumentV2ApiService);
        expect(documentV2ApiService.name).toBe('documentV2ApiService');
    });

    it('loads the support metadata', async () => {
        const { documentV2ApiService, clientMock } = createDocumentV2ApiService();

        clientMock.onGet('/_action/order/document-v2/available-types').reply(200, {
            documentTypes: {
                invoice: {
                    formats: ['html', 'zugferd_xml'],
                },
            },
        });

        const availableDocumentTypesResponse = await documentV2ApiService.getAvailableTypes();

        expect(clientMock.history.get[0].url).toBe('/_action/order/document-v2/available-types');
        expect(availableDocumentTypesResponse).toEqual({
            documentTypes: {
                invoice: {
                    formats: ['html', 'zugferd_xml'],
                },
            },
        });
    });

    it('creates a document with the selected formats', async () => {
        const { documentV2ApiService, clientMock } = createDocumentV2ApiService();

        const orderId = '4a4a687257644d52bf481b4c20e59213';

        clientMock.onPost('/_action/order/document-v2/create').reply(200, {
            documentId: '4d03324edcd0490b9180df8161c9167f',
            documentNumber: '1000',
            deepLinkCode: 'COp6DlWc2JgUn3XOb7QzKXWcWIVrH8XN',
            formats: ['html', 'zugferd_xml'],
        });

        const createDocumentResponse = await documentV2ApiService.createDocument(
            orderId,
            'invoice',
            ['html', 'zugferd_xml'],
            '1000',
            '2021-02-22T04:34:56.441Z',
            '',
        );

        expect(createDocumentResponse).toStrictEqual({
            deepLinkCode: 'COp6DlWc2JgUn3XOb7QzKXWcWIVrH8XN',
            documentId: '4d03324edcd0490b9180df8161c9167f',
            documentNumber: '1000',
            formats: ['html', 'zugferd_xml'],
        });
    });

    it('uploads a document from an existing media file', async () => {
        const { documentV2ApiService, clientMock } = createDocumentV2ApiService();

        clientMock.onPost('/_action/order/document-v2/upload').reply(200, {
            documentId: '4d03324edcd0490b9180df8161c9167f',
            deepLinkCode: 'COp6DlWc2JgUn3XOb7QzKXWcWIVrH8XN',
            formats: ['pdf'],
        });

        await documentV2ApiService.uploadDocument(
            '4a4a687257644d52bf481b4c20e59213',
            '4d03324edcd0490b9180df8161c9167f',
            'invoice',
            'pdf',
            '1000',
            'media-id',
            null,
            'referenced-document-id',
        );

        expect(clientMock.history.post[0].url).toBe('/_action/order/document-v2/upload');
        expect(JSON.parse(clientMock.history.post[0].data)).toEqual({
            orderId: '4a4a687257644d52bf481b4c20e59213',
            orderVersionId: '4d03324edcd0490b9180df8161c9167f',
            documentType: 'invoice',
            format: 'pdf',
            documentNumber: '1000',
            mediaId: 'media-id',
        });
    });

    it('uploads a document from a binary file body', async () => {
        const { documentV2ApiService, clientMock } = createDocumentV2ApiService();
        const file = new File(['test document'], 'invoice.final.pdf', {
            type: 'application/pdf',
        });

        clientMock.onPost('/_action/order/document-v2/upload').reply(200, {
            documentId: '4d03324edcd0490b9180df8161c9167f',
            deepLinkCode: 'COp6DlWc2JgUn3XOb7QzKXWcWIVrH8XN',
            formats: ['pdf'],
        });

        await documentV2ApiService.uploadDocument(
            '4a4a687257644d52bf481b4c20e59213',
            '4d03324edcd0490b9180df8161c9167f',
            'invoice',
            'pdf',
            '1000',
            null,
            file,
        );

        expect(clientMock.history.post[0].url).toBe('/_action/order/document-v2/upload');
        expect(clientMock.history.post[0].data).toBe(file);
        expect(clientMock.history.post[0].headers['Content-Type']).toBe('application/pdf');
        expect(clientMock.history.post[0].params).toEqual({
            orderId: '4a4a687257644d52bf481b4c20e59213',
            orderVersionId: '4d03324edcd0490b9180df8161c9167f',
            documentType: 'invoice',
            format: 'pdf',
            documentNumber: '1000',
            mediaId: null,
            extension: 'pdf',
            fileName: 'invoice.final',
        });
    });

    it('previews a document with the selected format', async () => {
        const { documentV2ApiService, clientMock } = createDocumentV2ApiService();

        clientMock.onPost('/_action/order/document-v2/preview').reply(200, {
            content: '<html></html>',
        });

        await documentV2ApiService.previewDocument(
            '4a4a687257644d52bf481b4c20e59213',
            'invoice',
            'html',
            '1000',
            '2021-02-22T04:34:56.441Z',
            '',
            null,
            null,
            null,
            {
                'sw-language-id': 'language-id',
            },
        );

        expect(clientMock.history.post[0].url).toBe('/_action/order/document-v2/preview');
        expect(clientMock.history.post[0].headers['sw-language-id']).toBe('language-id');
        expect(JSON.parse(clientMock.history.post[0].data)).toEqual({
            orderId: '4a4a687257644d52bf481b4c20e59213',
            documentType: 'invoice',
            format: 'html',
            documentNumber: '1000',
            documentDate: '2021-02-22T04:34:56.441Z',
            documentComment: '',
        });
    });

    /** @characterization */
    it('creates the delivery note of one shipment', async () => {
        const { documentV2ApiService, clientMock } = createDocumentV2ApiService();

        clientMock.onPost('/_action/order/document-v2/create').reply(200, {});

        await documentV2ApiService.createDocument(
            '4a4a687257644d52bf481b4c20e59213',
            'delivery_note',
            ['pdf'],
            '1000',
            '2021-02-22T04:34:56.441Z',
            '',
            '2021-02-23T04:34:56.441Z',
            null,
            'a5c1b1e1a37f4dd5b2c6d0b5f7a9a8e1',
        );

        expect(JSON.parse(clientMock.history.post[0].data)).toEqual({
            orderId: '4a4a687257644d52bf481b4c20e59213',
            documentType: 'delivery_note',
            formats: ['pdf'],
            documentNumber: '1000',
            documentDate: '2021-02-22T04:34:56.441Z',
            documentComment: '',
            deliveryDate: '2021-02-23T04:34:56.441Z',
            orderDeliveryId: 'a5c1b1e1a37f4dd5b2c6d0b5f7a9a8e1',
        });
    });

    /**
     * The preview of a delivery note dropped the delivery date, so the generation always failed.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23876
     */
    it('previews the delivery note of one shipment with its delivery date', async () => {
        const { documentV2ApiService, clientMock } = createDocumentV2ApiService();

        clientMock.onPost('/_action/order/document-v2/preview').reply(200, {});

        await documentV2ApiService.previewDocument(
            '4a4a687257644d52bf481b4c20e59213',
            'delivery_note',
            'pdf',
            '1000',
            '2021-02-22T04:34:56.441Z',
            '',
            null,
            '2021-02-23T04:34:56.441Z',
            'a5c1b1e1a37f4dd5b2c6d0b5f7a9a8e1',
        );

        expect(JSON.parse(clientMock.history.post[0].data)).toEqual({
            orderId: '4a4a687257644d52bf481b4c20e59213',
            documentType: 'delivery_note',
            format: 'pdf',
            documentNumber: '1000',
            documentDate: '2021-02-22T04:34:56.441Z',
            documentComment: '',
            deliveryDate: '2021-02-23T04:34:56.441Z',
            orderDeliveryId: 'a5c1b1e1a37f4dd5b2c6d0b5f7a9a8e1',
        });
    });

    /**
     * Credit note and cancellation previews rendered against the latest invoice of the order,
     * because the referenced invoice was not sent.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23894
     */
    it('previews a document against the referenced invoice', async () => {
        const { documentV2ApiService, clientMock } = createDocumentV2ApiService();

        clientMock.onPost('/_action/order/document-v2/preview').reply(200, {
            content: '<html></html>',
        });

        await documentV2ApiService.previewDocument(
            '4a4a687257644d52bf481b4c20e59213',
            'storno',
            'html',
            '1000',
            '2021-02-22T04:34:56.441Z',
            '',
            'referenced-invoice-id',
        );

        expect(JSON.parse(clientMock.history.post[0].data)).toEqual({
            orderId: '4a4a687257644d52bf481b4c20e59213',
            documentType: 'storno',
            format: 'html',
            documentNumber: '1000',
            documentDate: '2021-02-22T04:34:56.441Z',
            documentComment: '',
            referencedDocumentId: 'referenced-invoice-id',
        });
    });

    it('emits a document failed event when previewing fails', async () => {
        const { documentV2ApiService, clientMock } = createDocumentV2ApiService();

        const errorBody = {
            errors: [
                {
                    code: 'DOCUMENT__UNSUPPORTED_DOCUMENT_FORMAT',
                    detail: 'Unsupported document format.',
                },
            ],
        };

        clientMock.onPost('/_action/order/document-v2/preview').reply(() => {
            return [
                400,
                new Blob([JSON.stringify(errorBody)], {
                    type: 'application/json',
                }),
            ];
        });

        let thrownError = null;

        try {
            await documentV2ApiService.previewDocument(
                '4a4a687257644d52bf481b4c20e59213',
                'invoice',
                'html',
                '1000',
                '2021-02-22T04:34:56.441Z',
                '',
            );
        } catch (error) {
            thrownError = error;
        }

        expect(thrownError).toEqual(new Error('Request failed with status code 400'));
    });

    it('downloads a document file', async () => {
        const { documentV2ApiService, clientMock } = createDocumentV2ApiService();
        const documentId = '4a4a687257644d52bf481b4c20e59213';
        const format = 'pdf';

        clientMock.onGet(`/_action/order/document-v2/${documentId}/download/${format}`).reply(200, '');

        await documentV2ApiService.getDocument(documentId, format);

        expect(clientMock.history.get[0].url).toBe(`/_action/order/document-v2/${documentId}/download/${format}`);
    });

    it('downloads all document files as archive for a single document', async () => {
        const { documentV2ApiService, clientMock } = createDocumentV2ApiService();
        const documentId = '4a4a687257644d52bf481b4c20e59213';

        clientMock.onPost('/_action/order/document-v2/download-archive').reply(200, '');

        await documentV2ApiService.getDocumentArchive([documentId]);

        expect(clientMock.history.post[0].url).toBe('/_action/order/document-v2/download-archive');
        expect(JSON.parse(clientMock.history.post[0].data)).toEqual({ documentIds: [documentId] });
    });

    it('downloads all document files as archive for multiple documents', async () => {
        const { documentV2ApiService, clientMock } = createDocumentV2ApiService();
        const documentIds = ['4a4a687257644d52bf481b4c20e59213', '5b5b798368755e63c0592c5d31f6a324'];

        clientMock.onPost('/_action/order/document-v2/download-archive').reply(200, '');

        await documentV2ApiService.getDocumentArchive(documentIds);

        expect(clientMock.history.post[0].url).toBe('/_action/order/document-v2/download-archive');
        expect(JSON.parse(clientMock.history.post[0].data)).toEqual({ documentIds });
    });

    it('loads the number range pattern collisions', async () => {
        const { documentV2ApiService, clientMock } = createDocumentV2ApiService();
        const response = { collisions: [{ id: 'other-id', name: 'Invoices shop B' }] };

        clientMock.onGet('/_action/order/document-v2/number-range-pattern-collisions').reply(200, response);

        const collisions = await documentV2ApiService.getNumberRangePatternCollisions(
            'number-range-type-id',
            'INV-{n}',
            'number-range-id',
        );

        expect(clientMock.history.get[0].url).toBe('/_action/order/document-v2/number-range-pattern-collisions');
        expect(clientMock.history.get[0].params).toEqual({
            numberRangeTypeId: 'number-range-type-id',
            pattern: 'INV-{n}',
            numberRangeId: 'number-range-id',
        });
        expect(collisions).toEqual(response);
    });
});
