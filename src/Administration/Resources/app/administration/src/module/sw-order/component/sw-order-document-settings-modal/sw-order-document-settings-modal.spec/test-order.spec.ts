/**
 * @sw-package after-sales
 */
import { mount, type VueWrapper } from '@vue/test-utils';
import { allowDeprecation } from 'test/_helper_/deprecations';

const reserve = jest.fn(() => Promise.resolve({ number: '1000' }));

let mountedWrapper: VueWrapper | undefined;

async function createWrapper(component: string, technicalName: string, isTest = true) {
    const wrapper = mount(await wrapTestComponent(component, { sync: true }), {
        props: {
            order: {
                id: 'order-id',
                orderNumber: '10000',
                salesChannelId: 'sales-channel-id',
                isTest,
                documents: [
                    {
                        id: 'invoice-id',
                        documentType: { technicalName: 'invoice' },
                        config: { custom: { invoiceNumber: 'TEST-10000' } },
                    },
                ],
                lineItems: [{ id: 'credit-id', type: 'credit', label: 'Credit', quantity: 1, totalPrice: -10 }],
            },
            currentDocumentType: { technicalName },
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
                'sw-data-grid': true,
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
 * Documents of test orders take their numbers from the order number and never touch a number range.
 * @behavior
 * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
 */
describe('src/module/sw-order/component/sw-order-document-settings-modal test order', () => {
    beforeEach(() => {
        allowDeprecation(/The component "sw-order-document-settings-([a-z-]+-)?modal" is deprecated/);
        reserve.mockClear();
    });

    afterEach(() => {
        mountedWrapper?.unmount();
        mountedWrapper = undefined;
    });

    /** @behavior */
    it.each([
        ['sw-order-document-settings-modal', 'invoice'],
        ['sw-order-document-settings-invoice-modal', 'invoice'],
        ['sw-order-document-settings-credit-note-modal', 'credit_note'],
        ['sw-order-document-settings-delivery-note-modal', 'delivery_note'],
        ['sw-order-document-settings-storno-modal', 'storno'],
    ])('should leave the document number of %s empty instead of previewing one', async (component, technicalName) => {
        const wrapper = await createWrapper(component, technicalName);
        const numberField = wrapper.find(`.${component}__document-number`);
        const numberInput = numberField.find('input');

        expect(reserve).not.toHaveBeenCalled();
        expect((numberInput.element as HTMLInputElement).value).toBe('');
        expect(numberInput.attributes('disabled')).toBeDefined();
        expect(numberField.text()).toContain('sw-order.documentModal.hintTestOrderDocumentNumber');
    });

    /** @behavior */
    it.each([
        ['sw-order-document-settings-modal', 'invoice', {}],
        ['sw-order-document-settings-delivery-note-modal', 'delivery_note', { deliveryNoteNumber: '' }],
    ])('should create the document of %s without reserving a number', async (component, technicalName, custom) => {
        const wrapper = await createWrapper(component, technicalName);

        await wrapper.find('.sw-order-document-settings-modal__create').trigger('click');
        await flushPromises();

        expect(reserve).not.toHaveBeenCalled();
        expect(wrapper.emitted('document-create')?.[0]?.[0]).toMatchObject({ documentNumber: '', custom });
    });

    /** @behavior */
    it.each([
        ['sw-order-document-settings-storno-modal', 'storno', 'stornoNumber'],
        ['sw-order-document-settings-credit-note-modal', 'credit_note', 'creditNoteNumber'],
    ])(
        'should create the document of %s for an invoice without reserving a number',
        async (component, technicalName, numberKey) => {
            const wrapper = await createWrapper(component, technicalName);

            await wrapper.find(`.${component}__invoice-select input`).trigger('click');
            await wrapper.find('.mt-select-result-list-popover .mt-select-result').trigger('click');
            await flushPromises();

            await wrapper.find('.sw-order-document-settings-modal__create').trigger('click');
            await flushPromises();

            const [documentConfig, , referencedDocumentId] = wrapper.emitted('document-create')?.[0] ?? [];

            expect(reserve).not.toHaveBeenCalled();
            expect(documentConfig).toMatchObject({
                documentNumber: '',
                custom: { [numberKey]: '', invoiceNumber: 'TEST-10000' },
            });
            expect(referencedDocumentId).toBe('invoice-id');
        },
    );

    /** @characterization */
    it('should still reserve the previewed number when creating the delivery note of a live order', async () => {
        const wrapper = await createWrapper('sw-order-document-settings-delivery-note-modal', 'delivery_note', false);

        await wrapper.find('.sw-order-document-settings-modal__create').trigger('click');
        await flushPromises();

        expect(reserve).toHaveBeenLastCalledWith('document_delivery_note', 'sales-channel-id', false);
        expect(wrapper.emitted('document-create')?.[0]?.[0]).toMatchObject({
            documentNumber: '1000',
            custom: { deliveryNoteNumber: '1000' },
        });
    });

    /** @characterization */
    it('should still preview a number in the cancellation invoice modal of a live order', async () => {
        await createWrapper('sw-order-document-settings-storno-modal', 'storno', false);

        expect(reserve).toHaveBeenCalledWith('document_storno', 'sales-channel-id', true);
    });
});
