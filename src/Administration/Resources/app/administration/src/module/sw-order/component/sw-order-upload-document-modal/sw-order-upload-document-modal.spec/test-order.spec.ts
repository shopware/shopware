/**
 * @sw-package after-sales
 */
import { mount, type VueWrapper } from '@vue/test-utils';

type ChildEmitter = {
    vm: { $emit: (event: string, ...args: unknown[]) => void };
};

const reserve = jest.fn(() => Promise.resolve({ number: '1000' }));

let mountedWrapper: VueWrapper | undefined;

async function createWrapper({ isTest = true } = {}) {
    const wrapper = mount(await wrapTestComponent('sw-order-upload-document-modal', { sync: true }), {
        props: {
            order: {
                id: 'order-id',
                orderNumber: '10000',
                salesChannelId: 'sales-channel-id',
                isTest,
                documents: [],
                lineItems: [],
            },
            documentType: { technicalName: 'invoice' },
            isLoadingDocument: false,
        },
        global: {
            stubs: {
                'sw-upload-listener': true,
                'sw-media-upload-v2': {
                    name: 'SwMediaUploadV2Stub',
                    emits: ['media-upload-add-file', 'media-upload-remove-image'],
                    template: '<div class="sw-media-upload-v2"></div>',
                },
            },
            provide: {
                documentV2Service: {
                    getAvailableDocumentTypes: () => Promise.resolve({ invoice: { formats: ['pdf'] } }),
                    createEmptyDocumentConfig: () => ({
                        documentComment: '',
                        documentDate: '1970-01-01T00:00:00.000Z',
                        documentNumber: '',
                        requestedFileFormats: [],
                    }),
                    getDocumentFamily: (documentType: string | null) => documentType,
                    getDocumentNumberRangeType: (documentType: string) => documentType,
                    sortFileFormats: (formats: string[]) => formats,
                    getFileFormatSnippet: (format: string) => `${format}--snippet`,
                    getDocumentTypeLabel: (technicalName: string) => `${technicalName}--type-snippet`,
                    getDocumentNumbersByTypes: () => [],
                    getPreferredFileFormat: (formats: string[], defaultFormat: string) => formats[0] ?? defaultFormat,
                },
                numberRangeService: { reserve },
                repositoryFactory: {
                    create: () => ({ get: jest.fn() }),
                },
            },
        },
    });

    mountedWrapper = wrapper;
    await flushPromises();

    return wrapper;
}

/**
 * Documents of test orders take their numbers from the order number and never touch a number range.
 * @behavior
 * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
 */
describe('src/module/sw-order/component/sw-order-upload-document-modal test order', () => {
    beforeEach(() => {
        reserve.mockClear();
    });

    afterEach(() => {
        mountedWrapper?.unmount();
        mountedWrapper = undefined;
    });

    /** @behavior */
    it('should leave the document number empty instead of previewing one', async () => {
        const wrapper = await createWrapper();
        const numberField = wrapper.find('.sw-order-upload-document-modal__document-number');
        const numberInput = numberField.find('input');

        expect(reserve).not.toHaveBeenCalled();
        expect((numberInput.element as HTMLInputElement).value).toBe('');
        expect(numberInput.attributes('disabled')).toBeDefined();
        expect(numberField.text()).toContain('sw-order.documentModal.hintTestOrderDocumentNumber');
        expect(numberField.text()).not.toContain('global.notification.notificationSaveErrorMessageRequiredField');
    });

    /** @behavior */
    it('should upload the document without reserving a number', async () => {
        const wrapper = await createWrapper();

        await wrapper.find('.sw-order-upload-document-modal__file-format .mt-select-selection-list__input').trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-upload-document-modal__file-format .mt-select-option--pdf').trigger('click');
        await flushPromises();

        const file = { id: 'media-id', fileName: 'document', fileExtension: 'pdf' };
        const fileInput = wrapper.findComponent({ name: 'SwMediaUploadV2Stub' }) as unknown as ChildEmitter;
        fileInput.vm.$emit('media-upload-add-file', [file]);
        await flushPromises();

        await wrapper.find('.sw-order-upload-document-modal__upload-button').trigger('click');
        await flushPromises();

        expect(reserve).not.toHaveBeenCalled();
        expect(wrapper.emitted('document-upload')?.[0]?.[0]).toEqual(
            expect.objectContaining({
                documentNumber: '',
                requestedFileFormats: ['pdf'],
            }),
        );
        expect(wrapper.emitted('document-upload')?.[0]?.[2]).toEqual(file);
    });

    /** @characterization */
    it('should still require the document number of a live order', async () => {
        const wrapper = await createWrapper({ isTest: false });
        const numberField = wrapper.find('.sw-order-upload-document-modal__document-number');
        const numberInput = numberField.find('input');

        expect((numberInput.element as HTMLInputElement).value).toBe('1000');

        await numberInput.setValue('');

        expect(numberField.text()).toContain('global.notification.notificationSaveErrorMessageRequiredField');
    });
});
