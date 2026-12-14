import { mount } from '@vue/test-utils';
import component from './index';

/**
 * @sw-package after-sales
 */

const orderFixture = {
    id: '1234',
    documents: [
        {
            type: 'invoice',
            number: '1000',
        },
    ],
    lineItems: [],
    orderNumber: '10000',
    salesChannelId: 'sales-channel-id',
    taxStatus: 'gross',
    versionId: 'order-version-id',
};

const orderWithShipmentsFixture = {
    ...orderFixture,
    primaryOrderDeliveryId: 'first-shipment',
    deliveries: [
        { id: 'shipping-discount', position: 3, shippingCosts: { totalPrice: -4.99 } },
        { id: 'second-shipment', position: 2, shippingCosts: { totalPrice: 4.99 } },
        { id: 'first-shipment', position: 1, shippingCosts: { totalPrice: 0 } },
    ],
};

const deliveryNoteDocumentTypes = {
    invoice: { formats: ['pdf'] },
    delivery_note: { formats: ['pdf'] },
};

async function createWrapper(props = {}) {
    const {
        order = orderFixture,
        numberRangeReserveMock = jest.fn().mockResolvedValue({ number: '1000' }),
        supportedDocumentTypes = {
            invoice: {
                formats: [
                    'pdf',
                    'html',
                    'zugferd_embedded_pdf',
                    'zugferd_xml',
                ],
            },
            storno: {
                formats: ['pdf', 'html'],
            },
        },
    } = props;

    return mount(component, {
        props: {
            order: order,
            documentType: props.documentType ?? null,
            isLoadingDocument: false,
            isLoadingPreview: false,
        },
        global: {
            provide: {
                documentV2Service: {
                    getAvailableDocumentTypes: () => Promise.resolve(supportedDocumentTypes),
                    createEmptyDocumentConfig: (technicalName) => {
                        return {
                            documentComment: '',
                            documentDate: '1970-01-01T00:00:00.000Z',
                            documentNumber: '',
                            requestedFileFormats: [],
                            ...(technicalName === 'delivery_note' && {
                                deliveryDate: '1970-01-02T00:00:00.000Z',
                                orderDeliveryId: null,
                            }),
                        };
                    },
                    getDocumentFamily: (documentType) => documentType,
                    getDocumentNumberRangeType: (documentType) => documentType,
                    sortFileFormats: (formats) => formats,
                    getFileFormatSnippet: (format) => `${format}--snippet`,
                    getDocumentTypeLabel: (technicalName) => `${technicalName}--type-snippet`,
                    filterDocumentsByTypes: (documents, types) =>
                        documents.filter((document) => types.includes(document.type)),
                    getDocumentNumbersByTypes: (documents, types) =>
                        documents
                            .filter((document) => types.some((type) => document.type === type))
                            .map((document) => document.number),
                    getPreferredFileFormat: (formats, defaultFormat) => formats[0] ?? defaultFormat,
                },
                numberRangeService: {
                    reserve: numberRangeReserveMock,
                },
            },
        },
    });
}

async function selectOption(wrapper, fieldClass, value) {
    await wrapper.find(`${fieldClass} .mt-select-selection-list__input`).trigger('click');
    await flushPromises();

    await wrapper.find(`${fieldClass} .mt-select-option--${value}`).trigger('click');
    await flushPromises();
}

async function selectPdfDocumentOfType(wrapper, technicalName) {
    await selectOption(wrapper, '.sw-order-create-document-modal__document-type', technicalName);
    await selectOption(wrapper, '.sw-order-create-document-modal__file-formats', 'pdf');
}

async function previewCancellationInvoiceOf(wrapper, invoiceNumber) {
    await wrapper.find('.sw-order-create-document-modal__document-type .mt-select-selection-list__input').trigger('click');
    await flushPromises();

    await wrapper.find('.sw-order-create-document-modal__document-type .mt-select-option--storno').trigger('click');
    await flushPromises();

    await wrapper.find('.sw-order-create-document-modal__file-formats .mt-select-selection-list__input').trigger('click');
    await flushPromises();

    await wrapper.find('.sw-order-create-document-modal__file-formats .mt-select-option--pdf').trigger('click');
    await flushPromises();

    await wrapper
        .find('.sw-order-create-document-modal__referenced-document-number .mt-select-selection-list__input')
        .trigger('click');
    await flushPromises();

    await wrapper
        .find(
            `.sw-order-create-document-modal__referenced-document-number .mt-select-result-list .mt-select-option--${invoiceNumber}`,
        )
        .trigger('click');
    await flushPromises();

    await wrapper.find('.sw-order-create-document-modal__preview-button').trigger('click');
}

describe('src/module/sw-order/component/sw-order-create-document-modal', () => {
    it('renders the empty state no document type is selected', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.find('.sw-order-create-document-modal__file-formats').classes()).toContain('is--disabled');
        expect(wrapper.find('.sw-order-create-document-modal__empty-state').exists()).toBeTruthy();
        expect(wrapper.find('.sw-order-create-document-modal__preview-button').attributes().disabled).toBeDefined();
        expect(wrapper.find('.sw-order-create-document-modal__preview-button-arrow').attributes().disabled).toBe('true');
        expect(wrapper.find('.sw-order-create-document-modal__create-button').attributes().disabled).toBeDefined();
        expect(wrapper.find('.sw-order-create-document-modal__create-button-arrow').attributes().disabled).toBe('true');
    });

    it('changes selectable file formats depending on the document type', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const documentTypeSelectInput = wrapper.find(
            '.sw-order-create-document-modal__document-type .mt-select-selection-list__input',
        );
        await documentTypeSelectInput.trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__document-type .mt-select-option--invoice').trigger('click');
        await flushPromises();

        const documentFormatSelectInput = wrapper.find(
            '.sw-order-create-document-modal__file-formats .mt-select-selection-list__input',
        );
        await documentFormatSelectInput.trigger('click');
        await flushPromises();

        const documentFormatInvoiceListElements = wrapper.findAll(
            '.sw-order-create-document-modal__file-formats .mt-select-result',
        );

        const documentFormatInvoiceListElementsText = documentFormatInvoiceListElements.map((element) => {
            return element.text();
        });

        expect(documentFormatInvoiceListElementsText).toEqual([
            'pdf--snippet',
            'html--snippet',
            'zugferd_embedded_pdf--snippet',
            'zugferd_xml--snippet',
        ]);

        await documentTypeSelectInput.trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__document-type .mt-select-option--storno').trigger('click');
        await flushPromises();

        await documentFormatSelectInput.trigger('click');
        await flushPromises();

        const documentFormatCancellationInvoiceListElements = wrapper.findAll(
            '.sw-order-create-document-modal__file-formats .mt-select-result',
        );

        const documentFormatCancellationInvoiceListElementsText = documentFormatCancellationInvoiceListElements.map(
            (element) => {
                return element.text();
            },
        );

        expect(documentFormatCancellationInvoiceListElementsText).toEqual(['pdf--snippet', 'html--snippet']);
    });

    it('does not preselect file formats after selecting a document type', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const documentTypeSelectInput = wrapper.find(
            '.sw-order-create-document-modal__document-type .mt-select-selection-list__input',
        );
        await documentTypeSelectInput.trigger('click');
        await flushPromises();

        const documentTypeInvoiceOption = wrapper.find(
            '.sw-order-create-document-modal__document-type .mt-select-option--invoice',
        );
        await documentTypeInvoiceOption.trigger('click');
        await flushPromises();

        const documentFileFormatSelectedElements = wrapper.findAll(
            '.sw-order-create-document-modal__file-formats .mt-select-selection-list__item-holder',
        );
        expect(documentFileFormatSelectedElements).toEqual([]);
    });

    it('keeps the form hidden while reserving the document number for a selected type', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__document-type .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__document-type .mt-select-option--invoice').trigger('click');

        const documentModal = wrapper.find('.sw-order-create-document-modal');

        expect(documentModal.attributes()['is-loading']).toBe('true');
        expect(wrapper.find('.sw-order-create-document-modal__content').exists()).toBe(false);

        await flushPromises();

        expect(documentModal.attributes()['is-loading']).toBe('false');

        const documentNumberInput = wrapper.find('.sw-order-create-document-modal__document-number input');
        expect(documentNumberInput.attributes()['value']).toBe('1000');
    });

    it('marks the invoice selector as required while configuring credit-note documents', async () => {
        const wrapper = await createWrapper({
            order: {
                ...orderFixture,
                documents: [
                    {
                        id: 'invoice-document-id',
                        config: {
                            custom: {
                                invoiceNumber: '1000',
                            },
                        },
                        documentType: {
                            technicalName: 'invoice',
                        },
                    },
                ],
                lineItems: [
                    {
                        id: 'credit-item-id',
                        type: 'credit',
                    },
                ],
            },
            searchIdsResult: [{ id: 'invoice-document-id' }],
            supportedDocumentTypes: {
                credit_note: {
                    formats: ['pdf'],
                },
            },
        });
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__document-type .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__document-type .mt-select-option--credit_note').trigger('click');
        await flushPromises();

        expect(
            wrapper.find('.sw-order-create-document-modal__referenced-document-number label').classes('is--required'),
        ).toBeDefined();
    });

    it('shows an error on the invoice selector when the selected invoice has no credit item', async () => {
        const wrapper = await createWrapper({
            order: {
                ...orderFixture,
                documents: [
                    {
                        type: 'invoice',
                        number: '1000',
                    },
                ],
                lineItems: [],
            },
            supportedDocumentTypes: {
                credit_note: {
                    formats: ['pdf'],
                },
            },
        });
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__document-type .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__document-type .mt-select-option--credit_note').trigger('click');
        await flushPromises();

        expect(wrapper.vm.referencedDocumentNumberErrorMessage).toEqual({
            detail: 'global.notification.notificationSaveErrorMessageRequiredField',
        });

        await wrapper
            .find('.sw-order-create-document-modal__referenced-document-number .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper
            .find(
                '.sw-order-create-document-modal__referenced-document-number .mt-select-result-list .mt-select-option--1000',
            )
            .trigger('click');
        await flushPromises();

        expect(wrapper.vm.referencedDocumentNumber).toBe('1000');
        expect(wrapper.vm.referencedDocumentNumberErrorMessage).toEqual({
            detail: 'sw-order.documentModal.errorInvoiceMissingCreditItem',
        });
        expect(wrapper.find('.sw-order-create-document-modal__referenced-document-number').text()).toContain(
            'sw-order.documentModal.errorInvoiceMissingCreditItem',
        );
    });

    /**
     * The Administration reserved a document number before generation, consuming it even on failure.
     * @regression
     * @see https://github.com/shopware/shopware/issues/20960
     */
    it.each(['1000', 'manual-number'])('submits document number %s without reserving it', async (documentNumber) => {
        const numberRangeReserveMock = jest.fn().mockResolvedValue({ number: '1000' });
        const wrapper = await createWrapper({ numberRangeReserveMock });
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__document-type .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__document-type .mt-select-option--invoice').trigger('click');
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__file-formats .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__file-formats .mt-select-option--html').trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__file-formats .mt-select-option--pdf').trigger('click');
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__file-formats .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        const numberInput = wrapper.find('.sw-order-create-document-modal__document-number input');
        await numberInput.setValue(documentNumber);
        await wrapper.find('.sw-order-create-document-modal__create-button').trigger('click');

        expect(wrapper.emitted()['document-create']).toBeTruthy();
        expect(wrapper.emitted()['document-create'][0][0]).toStrictEqual({
            documentComment: '',
            documentDate: '1970-01-01T00:00:00.000Z',
            documentNumber: documentNumber === '1000' ? '' : documentNumber,
            documentNumberPreview: '1000',
            requestedFileFormats: ['html', 'pdf'],
        });
        expect(numberRangeReserveMock).toHaveBeenCalledTimes(1);
        expect(numberRangeReserveMock).toHaveBeenCalledWith('document_invoice', 'sales-channel-id', true);
        expect(numberInput.element.value).toBe(documentNumber);
    });

    it('emits the send action when using the generate and send menu item', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__document-type .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__document-type .mt-select-option--invoice').trigger('click');
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__file-formats .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__file-formats .mt-select-option--pdf').trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__create-button-send').trigger('click');

        expect(wrapper.emitted()['document-create']).toBeTruthy();
        expect(wrapper.emitted()['document-create'][0][1]).toBe('send');
    });

    it('emits the download action when using the generate and download menu item', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__document-type .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__document-type .mt-select-option--invoice').trigger('click');
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__file-formats .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__file-formats .mt-select-option--pdf').trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__create-button-download').trigger('click');

        expect(wrapper.emitted()['document-create']).toBeTruthy();
        expect(wrapper.emitted()['document-create'][0][1]).toBe('download');
    });

    it('emits the document configuration when previewing a V2 document', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__document-type .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__document-type .mt-select-option--invoice').trigger('click');
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__file-formats .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__file-formats .mt-select-option--html').trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__file-formats .mt-select-option--pdf').trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__preview-button').trigger('click');

        expect(wrapper.emitted()['preview-show']).toBeTruthy();
        expect(wrapper.emitted()['preview-show'][0][0]).toStrictEqual({
            documentComment: '',
            documentDate: '1970-01-01T00:00:00.000Z',
            documentNumber: '1000',
            requestedFileFormats: ['html', 'pdf'],
        });

        expect(wrapper.emitted()['preview-show'][0][1]).toBe('html');
    });

    it('emits the document configuration when explicitly previewing a pdf V2 document', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__document-type .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__document-type .mt-select-option--invoice').trigger('click');
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__file-formats .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__file-formats .mt-select-option--html').trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__file-formats .mt-select-option--pdf').trigger('click');
        await flushPromises();

        const previewOptions = wrapper.findAll('.sw-order-create-document-modal__preview-button-option');
        expect(previewOptions).toHaveLength(2);

        await previewOptions[1].trigger('click');

        expect(wrapper.emitted()['preview-show']).toBeTruthy();
        expect(wrapper.emitted()['preview-show'][0][0]).toStrictEqual({
            documentComment: '',
            documentDate: '1970-01-01T00:00:00.000Z',
            documentNumber: '1000',
            requestedFileFormats: ['html', 'pdf'],
        });

        expect(wrapper.emitted()['preview-show'][0][1]).toBe('pdf');
    });

    /**
     * Credit note and cancellation previews rendered against the latest invoice of the order,
     * because the referenced invoice was not sent.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23894
     */
    it('emits the selected invoice when previewing a cancellation invoice', async () => {
        const wrapper = await createWrapper({
            order: {
                ...orderFixture,
                documents: [
                    { id: 'older-invoice-id', documentNumber: '1000', type: 'invoice', number: '1000' },
                    { id: 'latest-invoice-id', documentNumber: '1001', type: 'invoice', number: '1001' },
                ],
            },
        });
        await flushPromises();

        await previewCancellationInvoiceOf(wrapper, '1000');

        expect(wrapper.emitted('preview-show')[0][2]).toBe('older-invoice-id');
    });

    /**
     * The invoice was looked up by its number among all documents of the order,
     * so a delivery note with the same number was sent as the referenced invoice.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23894
     */
    it('emits the invoice, not a delivery note with the same number, when previewing a cancellation invoice', async () => {
        const wrapper = await createWrapper({
            order: {
                ...orderFixture,
                documents: [
                    { id: 'delivery-note-id', documentNumber: '1000', type: 'delivery_note', number: '1000' },
                    { id: 'invoice-id', documentNumber: '1000', type: 'invoice', number: '1000' },
                ],
            },
        });
        await flushPromises();

        await previewCancellationInvoiceOf(wrapper, '1000');

        expect(wrapper.emitted('preview-show')[0][2]).toBe('invoice-id');
    });

    it('should clear the selected referenced document when switching between document types', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__document-type .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__document-type .mt-select-option--storno').trigger('click');
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__document-type .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__referenced-document-number .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper
            .find(
                '.sw-order-create-document-modal__referenced-document-number .mt-select-result-list .mt-select-option--1000',
            )
            .trigger('click');
        await flushPromises();

        expect(
            wrapper
                .find('.sw-order-create-document-modal__referenced-document-number .mt-select-selection-list__input')
                .attributes('value'),
        ).toBe('1000');

        await wrapper.find('.sw-order-create-document-modal__document-type .mt-select-option--invoice').trigger('click');
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__document-type .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__document-type .mt-select-option--storno').trigger('click');
        await flushPromises();

        expect(
            wrapper
                .find('.sw-order-create-document-modal__referenced-document-number .mt-select-selection-list__input')
                .attributes('value'),
        ).toBeUndefined();
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('creates and previews the delivery note of the selected shipment', async () => {
        const wrapper = await createWrapper({
            order: orderWithShipmentsFixture,
            supportedDocumentTypes: deliveryNoteDocumentTypes,
        });
        await flushPromises();

        await selectPdfDocumentOfType(wrapper, 'delivery_note');

        await wrapper.find('.sw-order-create-document-modal__shipment .mt-select-selection-list__input').trigger('click');
        await flushPromises();

        const options = wrapper.findAll('.sw-order-create-document-modal__shipment .mt-select-result');
        expect(options.map((option) => option.attributes('data-testid'))).toEqual([
            'mt-select-option--',
            'mt-select-option--first-shipment',
            'mt-select-option--second-shipment',
        ]);

        await wrapper.find('.sw-order-create-document-modal__shipment .mt-select-option--second-shipment').trigger('click');
        await flushPromises();

        await wrapper.find('.sw-order-create-document-modal__preview-button').trigger('click');
        await wrapper.find('.sw-order-create-document-modal__create-button').trigger('click');

        expect(wrapper.emitted('preview-show')[0][0].orderDeliveryId).toBe('second-shipment');
        expect(wrapper.emitted('document-create')[0][0].orderDeliveryId).toBe('second-shipment');
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('creates the delivery note of the whole order when it is selected', async () => {
        const wrapper = await createWrapper({
            order: orderWithShipmentsFixture,
            supportedDocumentTypes: deliveryNoteDocumentTypes,
        });
        await flushPromises();

        await selectPdfDocumentOfType(wrapper, 'delivery_note');

        expect(wrapper.find('.sw-order-create-document-modal__shipment input').element.value).toBe(
            'sw-order.documentModal.labelWholeOrder',
        );

        await selectOption(wrapper, '.sw-order-create-document-modal__shipment', 'second-shipment');
        await selectOption(wrapper, '.sw-order-create-document-modal__shipment', '');

        await wrapper.find('.sw-order-create-document-modal__create-button').trigger('click');

        expect(wrapper.emitted('document-create')[0][0].orderDeliveryId).toBeNull();
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('does not offer a shipment for an order with one shipment', async () => {
        const wrapper = await createWrapper({
            order: {
                ...orderWithShipmentsFixture,
                deliveries: orderWithShipmentsFixture.deliveries.filter(({ id }) => id !== 'second-shipment'),
            },
            supportedDocumentTypes: deliveryNoteDocumentTypes,
        });
        await flushPromises();

        await selectPdfDocumentOfType(wrapper, 'delivery_note');

        expect(wrapper.find('.sw-order-create-document-modal__delivery-date').exists()).toBe(true);
        expect(wrapper.find('.sw-order-create-document-modal__shipment').exists()).toBe(false);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('does not offer a shipment for other document types', async () => {
        const wrapper = await createWrapper({
            order: orderWithShipmentsFixture,
            supportedDocumentTypes: deliveryNoteDocumentTypes,
        });
        await flushPromises();

        await selectPdfDocumentOfType(wrapper, 'invoice');

        expect(wrapper.find('.sw-order-create-document-modal__document-number').exists()).toBe(true);
        expect(wrapper.find('.sw-order-create-document-modal__shipment').exists()).toBe(false);
    });

    it('lists app-provided document types from the registry as selectable', async () => {
        const wrapper = await createWrapper({
            supportedDocumentTypes: {
                invoice: { formats: ['pdf'] },
                swag_warranty: {
                    formats: ['pdf', 'html'],
                },
            },
        });
        await flushPromises();

        await wrapper
            .find('.sw-order-create-document-modal__document-type .mt-select-selection-list__input')
            .trigger('click');
        await flushPromises();

        expect(
            wrapper.find('.sw-order-create-document-modal__document-type .mt-select-option--swag_warranty').exists(),
        ).toBe(true);

        await wrapper
            .find('.sw-order-create-document-modal__document-type .mt-select-option--swag_warranty')
            .trigger('click');
        await flushPromises();

        expect(wrapper.emitted()['update:documentType']).toBeTruthy();
        expect(wrapper.emitted()['update:documentType'].at(-1)[0]).toStrictEqual({ technicalName: 'swag_warranty' });
    });
});
