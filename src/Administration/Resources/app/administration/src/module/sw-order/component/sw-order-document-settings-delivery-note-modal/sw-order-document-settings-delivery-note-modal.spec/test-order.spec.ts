/**
 * @sw-package after-sales
 */
import { mount, type VueWrapper } from '@vue/test-utils';
import { allowDeprecation } from 'test/_helper_/deprecations';

const reserve = jest.fn(() => Promise.resolve({ number: '1000' }));

let mountedWrapper: VueWrapper | undefined;

async function createWrapper({ isTest = true } = {}) {
    const wrapper = mount(await wrapTestComponent('sw-order-document-settings-delivery-note-modal', { sync: true }), {
        props: {
            order: {
                id: 'order-id',
                orderNumber: '10000',
                salesChannelId: 'sales-channel-id',
                isTest,
                documents: [],
                lineItems: [],
            },
            currentDocumentType: { technicalName: 'delivery_note' },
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
 * Delivery notes of test orders take their numbers from the order number and never touch a number range.
 * @behavior
 * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
 */
describe('src/module/sw-order/component/sw-order-document-settings-delivery-note-modal test order', () => {
    beforeEach(() => {
        allowDeprecation(/The component "sw-order-document-settings-(delivery-note-)?modal" is deprecated/);
        reserve.mockClear();
    });

    afterEach(() => {
        mountedWrapper?.unmount();
        mountedWrapper = undefined;
    });

    /** @behavior */
    it('should leave the delivery note number empty instead of previewing one', async () => {
        const wrapper = await createWrapper();
        const numberField = wrapper.find('.sw-order-document-settings-delivery-note-modal__document-number');
        const numberInput = numberField.find('input');

        expect(reserve).not.toHaveBeenCalled();
        expect((numberInput.element as HTMLInputElement).value).toBe('');
        expect(numberInput.attributes('disabled')).toBeDefined();
        expect(numberField.text()).toContain('sw-order.documentModal.hintTestOrderDocumentNumber');
    });

    /** @behavior */
    it('should create the delivery note without reserving a number', async () => {
        const wrapper = await createWrapper();

        await wrapper.find('.sw-order-document-settings-modal__create').trigger('click');
        await flushPromises();

        expect(reserve).not.toHaveBeenCalled();
        expect(wrapper.emitted('document-create')?.[0]?.[0]).toMatchObject({
            documentNumber: '',
            custom: { deliveryNoteNumber: '' },
        });
    });

    /** @characterization */
    it('should still reserve the previewed number when creating the delivery note of a live order', async () => {
        const wrapper = await createWrapper({ isTest: false });

        await wrapper.find('.sw-order-document-settings-modal__create').trigger('click');
        await flushPromises();

        expect(reserve).toHaveBeenLastCalledWith('document_delivery_note', 'sales-channel-id', false);
        expect(wrapper.emitted('document-create')?.[0]?.[0]).toMatchObject({
            documentNumber: '1000',
            custom: { deliveryNoteNumber: '1000' },
        });
    });
});
