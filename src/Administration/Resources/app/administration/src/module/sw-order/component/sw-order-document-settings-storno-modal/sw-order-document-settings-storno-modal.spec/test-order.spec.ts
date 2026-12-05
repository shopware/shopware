/**
 * @sw-package after-sales
 */
import { mount, type VueWrapper } from '@vue/test-utils';
import { allowDeprecation } from 'test/_helper_/deprecations';

const reserve = jest.fn(() => Promise.resolve({ number: '1000' }));

let mountedWrapper: VueWrapper | undefined;

async function createWrapper() {
    const wrapper = mount(await wrapTestComponent('sw-order-document-settings-storno-modal', { sync: true }), {
        props: {
            order: {
                id: 'order-id',
                orderNumber: '10000',
                salesChannelId: 'sales-channel-id',
                isTest: true,
                documents: [
                    {
                        id: 'invoice-id',
                        documentType: { technicalName: 'invoice' },
                        config: { custom: { invoiceNumber: 'TEST-10000' } },
                    },
                ],
                lineItems: [],
            },
            currentDocumentType: { technicalName: 'storno' },
            isLoadingDocument: false,
            isLoadingPreview: false,
        },
        global: {
            stubs: {
                'sw-modal': {
                    template: '<div class="sw-modal"><slot></slot><slot name="modal-footer"></slot></div>',
                },
                'sw-container': {
                    template: '<div class="sw-container"><slot></slot></div>',
                },
                'sw-button-group': {
                    template: '<div class="sw-button-group"><slot></slot></div>',
                },
                'sw-context-button': true,
                'sw-context-menu-item': true,
                'sw-upload-listener': true,
                'sw-media-upload-v2': true,
                'sw-media-modal-v2': true,
                'mt-datepicker': true,
            },
            provide: {
                numberRangeService: { reserve },
                repositoryFactory: {
                    create: () => ({}),
                },
            },
        },
    });

    mountedWrapper = wrapper;
    await flushPromises();

    return wrapper;
}

/**
 * Cancellation invoices of test orders take their numbers from the order number and never touch a number range.
 * @behavior
 * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
 */
describe('src/module/sw-order/component/sw-order-document-settings-storno-modal test order', () => {
    beforeEach(() => {
        allowDeprecation(/The component "sw-order-document-settings-(storno-)?modal" is deprecated/);
        reserve.mockClear();
    });

    afterEach(() => {
        mountedWrapper?.unmount();
        mountedWrapper = undefined;
    });

    /** @behavior */
    it('should leave the cancellation number empty instead of previewing one', async () => {
        const wrapper = await createWrapper();
        const numberField = wrapper.find('.sw-order-document-settings-storno-modal__document-number');
        const numberInput = numberField.find('input');

        expect(reserve).not.toHaveBeenCalled();
        expect((numberInput.element as HTMLInputElement).value).toBe('');
        expect(numberInput.attributes('disabled')).toBeDefined();
        expect(numberField.text()).toContain('sw-order.documentModal.hintTestOrderDocumentNumber');
    });

    /** @behavior */
    it('should create the cancellation invoice without reserving a number', async () => {
        const wrapper = await createWrapper();

        await wrapper.find('.sw-order-document-settings-storno-modal__invoice-select input').trigger('click');
        await wrapper.find('.mt-select-result-list-popover .mt-select-result').trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-document-settings-modal__create').trigger('click');
        await flushPromises();

        const [documentConfig, , referencedDocumentId] = wrapper.emitted('document-create')?.[0] ?? [];

        expect(reserve).not.toHaveBeenCalled();
        expect(documentConfig).toMatchObject({
            documentNumber: '',
            custom: { stornoNumber: '', invoiceNumber: 'TEST-10000' },
        });
        expect(referencedDocumentId).toBe('invoice-id');
    });
});
