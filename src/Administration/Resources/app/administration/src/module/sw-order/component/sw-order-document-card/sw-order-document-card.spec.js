/* eslint-disable sw-test-rules/test-file-max-lines-warning, sw-test-rules/test-file-max-lines-error */

/**
 * @sw-package after-sales
 */
import { config, mount } from '@vue/test-utils';
import EntityCollection from 'src/core/data/entity-collection.data';
import { createPinia, setActivePinia } from 'pinia';
import DocumentV2Service, { DOCUMENT_TYPES } from '../../service/documentV2.service';
import { allowDeprecation, deprecations } from 'test/_helper_/deprecations';
import DocumentApiService from 'src/core/service/api/document.api.service';

function getCollection(entity, collection) {
    return new EntityCollection(
        `/${entity}`,
        entity,
        null,
        { isShopwareContext: true },
        collection,
        collection.length,
        null,
    );
}

const orderFixture = {
    id: '1234',
    documents: [],
    taxStatus: 'gross',
    orderNumber: '10000',
    amountNet: 80,
    amountGross: 100,
    lineItems: [],
    deepLinkCode: 'abcdef',
    versionId: 'order-version-id',
};

const documentFixture = {
    orderId: 'order1',
    sent: true,
    documentMediaFileId: null,
    documentType: {
        id: '1',
        name: 'Invoice',
        technicalName: 'invoice',
    },
    config: {
        documentNumber: '1000',
        documentDate: '2023/01/01',
    },
    id: 'document1',
    deepLinkCode: 'abcd',
    documentMediaFile: {
        id: '1234',
        fileExtension: 'pdf',
    },
    documentA11yMediaFile: {
        id: '12345',
        fileExtension: 'html',
    },
};

const documentV2Fixture = {
    ...documentFixture,
    documentMediaFile: null,
    documentA11yMediaFile: null,
    documentFiles: [
        {
            documentFormat: 'html',
        },
        {
            documentFormat: 'zugferd_xml',
        },
    ],
};

const documentTypeFixture = [
    {
        id: '0',
        name: 'Delivery note',
        technicalName: 'delivery_note',
        translated: {
            name: 'Delivery note',
        },
    },
    {
        id: '1',
        name: 'Invoice',
        technicalName: 'invoice',
        translated: {
            name: 'Invoice',
        },
    },
    {
        id: '2',
        name: 'Cancellation invoice',
        technicalName: 'storno',
        translated: {
            name: 'Cancellation invoice',
        },
    },
    {
        id: '3',
        name: 'Credit note',
        technicalName: 'credit_note',
        translated: {
            name: 'Credit note',
        },
    },
];

const defaultProps = {
    order: orderFixture,
    isLoading: false,
};

const buttonDeleteClassEntityListing = '.sw-entity-listing__context-menu-edit-delete';
const buttonDeleteClassDocumentCard = '.sw-order-document-card__context-button-delete';

const actionMenuStubs = {
    'mt-action-menu': {
        template: '<div><slot /></div>',
    },
    'mt-action-menu-group': {
        template: '<div><slot /></div>',
    },
    'mt-action-menu-item': {
        props: {
            disabled: {
                type: Boolean,
                required: false,
                default: false,
            },
        },
        emits: ['select'],
        template: `
            <button
                type="button"
                :class="$attrs.class"
                :disabled="disabled"
                @click="$emit('select', $event)"
            >
                <slot />
            </button>
        `,
    },
    'mt-dropdown-menu-root': {
        template: '<div><slot /></div>',
    },
    'mt-dropdown-menu-trigger': {
        template: '<div><slot name="button" /><slot /></div>',
    },
    'mt-dropdown-menu-portal': {
        template: '<div><slot /></div>',
    },
    'mt-dropdown-menu-sub': {
        template: '<div><slot /></div>',
    },
};

let documentSearchMock;
let documentDeleteMock;
let createDocumentMock;
let createDocumentV2Mock;
let uploadDocumentV2Mock;
let getDocumentV2Mock;
let getDocumentLegacyMock;
let getDocumentArchiveV2Mock;
let getDocumentPreviewV2Mock;
let documentService;

/**
 * The real legacy document service, so the card's own `setListener()` call runs its deprecation guard, with the
 * requests it would send replaced by mocks.
 */
function createDocumentService() {
    documentService = new DocumentApiService({}, { getToken: () => 'token' });
    documentService.getDocument = (...args) => getDocumentLegacyMock(...args);
    documentService.createDocument = (...args) => createDocumentMock(...args);

    return documentService;
}

async function createWrapper(props = defaultProps, routeName = 'sw.order.detail.details', additionalStubs = {}) {
    documentSearchMock = jest.fn().mockResolvedValue(getCollection('document_type', documentTypeFixture));
    documentDeleteMock = jest.fn().mockResolvedValue([]);
    createDocumentMock = jest.fn().mockResolvedValue({
        data: {
            documentId: '1234',
            documentDeepLink: '12341234',
        },
    });
    createDocumentV2Mock = jest.fn().mockResolvedValue({
        documentId: '1234',
        documentDeepLink: '12341234',
        formats: ['html'],
    });
    uploadDocumentV2Mock = jest.fn().mockResolvedValue({
        documentId: '1234',
        deepLinkCode: '12341234',
        formats: ['pdf'],
    });
    getDocumentV2Mock = jest.fn().mockResolvedValue({
        file: 'https://shopware.test/dummny.html',
        fileName: 'dummy.html',
    });
    getDocumentLegacyMock = jest.fn().mockResolvedValue({
        data: 'https://shopware.test/dummny.pdf',
        headers: {
            'content-disposition': 'attachment; filename=dummy.pdf',
        },
    });
    getDocumentArchiveV2Mock = jest.fn().mockResolvedValue({
        file: 'https://shopware.test/documents.zip',
        fileName: 'documents.zip',
    });
    getDocumentPreviewV2Mock = jest.fn().mockResolvedValue({
        file: 'https://shopware.test/dummny.html',
        fileName: 'dummy.html',
    });

    const wrapper = mount(await wrapTestComponent('sw-order-document-card', { sync: true }), {
        props,
        global: {
            stubs: {
                'sw-entity-listing': await wrapTestComponent('sw-entity-listing', { sync: true }),
                'sw-order-document-settings-modal': await wrapTestComponent('sw-order-document-settings-modal', {
                    sync: true,
                }),
                'sw-order-document-settings-credit-note-modal': await wrapTestComponent(
                    'sw-order-document-settings-credit-note-modal',
                    { sync: true },
                ),
                'sw-order-document-settings-delivery-note-modal': await wrapTestComponent(
                    'sw-order-document-settings-delivery-note-modal',
                    { sync: true },
                ),
                'sw-order-document-settings-invoice-modal': await wrapTestComponent(
                    'sw-order-document-settings-invoice-modal',
                    { sync: true },
                ),
                'sw-order-document-settings-storno-modal': await wrapTestComponent(
                    'sw-order-document-settings-storno-modal',
                    { sync: true },
                ),
                'sw-loader': await wrapTestComponent('sw-loader'),
                ...additionalStubs,
            },
            provide: {
                documentService: createDocumentService(),
                documentV2ApiService: {
                    setListener: () => ({}),
                    getDocument: (...args) => getDocumentV2Mock(...args),
                    getDocumentArchive: (...args) => getDocumentArchiveV2Mock(...args),
                    previewDocument: (...args) => getDocumentPreviewV2Mock(...args),
                    createDocument: (...args) => createDocumentV2Mock(...args),
                    uploadDocument: (...args) => uploadDocumentV2Mock(...args),
                },
                documentV2Service: {
                    getPreferredFileFormat: (formats, defaultFormat) => formats[0] ?? defaultFormat,
                    getFileFormatSnippet: (format) => `${format}--snippet`,
                    sortFileFormats: (formats) => [...formats],
                    getAvailableDocumentTypes: () => Promise.resolve({}),
                    getErrorTranslation: () => null,
                    getDocumentTypeLabel: (technicalName, label) => label?.['en-GB'] ?? `${technicalName}--type-snippet`,
                    getDocumentFamily: (technicalName) => new DocumentV2Service().getDocumentFamily(technicalName),
                },
                numberRangeService: {
                    reserve: () => Promise.resolve({ number: '1000' }),
                },
                repositoryFactory: {
                    create: (entity) => ({
                        search: (...args) => {
                            if (entity === 'document_type') {
                                return Promise.resolve(getCollection('document_type', documentTypeFixture));
                            }

                            return documentSearchMock(...args);
                        },
                        get: () => {
                            if (entity === 'document') {
                                return Promise.resolve(documentTypeFixture);
                            }

                            return Promise.resolve({});
                        },
                        save: () => Promise.resolve({}),
                        searchIds: () => Promise.resolve({ total: 0, data: [] }),
                        delete: (...args) => documentDeleteMock(...args),
                    }),
                },
                searchRankingService: {
                    isValidTerm: (term) => {
                        return term && term.trim().length >= 1;
                    },
                },
            },
            mocks: {
                $route: {
                    query: '',
                    name: routeName,
                    meta: {
                        $module: {
                            icon: 'regular-content',
                        },
                    },
                },
            },
            directives: {
                tooltip: {
                    beforeMount(el, binding) {
                        el.setAttribute('tooltip-message', binding.value.message);
                    },
                    mounted(el, binding) {
                        el.setAttribute('tooltip-message', binding.value.message);
                    },
                    updated(el, binding) {
                        el.setAttribute('tooltip-message', binding.value.message);
                    },
                },
            },
        },
    });

    await flushPromises();

    return wrapper;
}

describe('src/module/sw-order/component/sw-order-document-card', () => {
    let wrapper;

    beforeAll(() => {
        global.activeAclRoles = [];

        global.allowedErrors.push({
            method: 'warn',
            msgCheck: (msg) => {
                if (typeof msg !== 'string') {
                    return false;
                }

                return msg.includes('[sw-data-grid] Can not resolve accessor');
            },
        });

        setActivePinia(createPinia());
    });

    beforeEach(() => {
        allowDeprecation('sw-order-document-card.convertStoreEventToVueEvent() is deprecated');
    });

    afterEach(() => {
        global.activeAclRoles = [];
    });

    it('should have an disabled create new button when missing acl roles', async () => {
        wrapper = await createWrapper();

        const createNewButton = wrapper.findComponent('.sw-order-document-grid-button');
        expect(createNewButton.attributes('disabled')).toBeDefined();
    });

    it('should not have an disabled create new button', async () => {
        global.activeAclRoles = ['order.editor', 'document.viewer'];

        wrapper = await createWrapper();

        const createNewButton = wrapper.find('.sw-order-document-grid-button');
        expect(createNewButton.attributes().disabled).toBeUndefined();
    });

    // @deprecated tag:v6.9.0 - Test will be removed with document generation v1.
    it.deprecated('DOCUMENT_GENERATION_REWORK').each([
        {
            parameters: { number: '1001', documentType: 'invoice' },
            expected:
                'sw-order.documentCard.error.DOCUMENT__NUMBER_ALREADY_EXISTS {"number":"1001","documentType":"invoice--type-snippet"}',
        },
        {
            parameters: [],
            expected: 'server message',
        },
    ])('should show the document number already exists error for $parameters', async ({ parameters, expected }) => {
        const translate = jest
            .spyOn(config.global.mocks, '$t')
            .mockImplementation((key, values) => (values ? `${key} ${JSON.stringify(values)}` : key));

        const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');

        wrapper = await createWrapper();

        documentService.$listener({
            action: 'create-document-fail',
            payload: {
                code: 'DOCUMENT__NUMBER_ALREADY_EXISTS',
                detail: 'server message',
                meta: { parameters },
            },
        });

        expect(notificationSpy).toHaveBeenCalledWith(expect.objectContaining({ variant: 'error', message: expected }));

        translate.mockRestore();
        notificationSpy.mockRestore();
    });

    it('should save document when the event return finished', async () => {
        wrapper = await createWrapper();

        await wrapper.vm.convertStoreEventToVueEvent({
            action: 'create-document-finished',
        });

        await flushPromises();

        expect(wrapper.vm.showModal).toBeFalsy();
        expect(wrapper.emitted('document-save')).toBeTruthy();
    });

    /**
     * The documents card kept a broken state after the last document was deleted.
     * @regression
     * @see https://github.com/shopware/shopware/issues/20920
     */
    describe('deleting the last document', () => {
        /** @regression */
        it('should offer creating a document once the last document of the order was deleted', async () => {
            global.activeAclRoles = [
                'order.editor',
                'document.viewer',
            ];

            wrapper = await createWrapper({
                ...defaultProps,
                order: {
                    ...orderFixture,
                    documents: [documentFixture],
                },
            });
            await flushPromises();

            documentSearchMock.mockResolvedValue(getCollection('document', []));
            await wrapper.vm.onDeleteDocument(documentFixture.id);
            await flushPromises();

            expect(wrapper.find('.mt-empty-state').exists()).toBe(true);
            expect(wrapper.vm.showCreateDocumentButton).toBe(true);
            expect(wrapper.vm.showCardFilter).toBe(false);
            expect(wrapper.vm.emptyStateTitle).toBe('sw-order.documentCard.messageEmptyTitle');
            expect(wrapper.find('.sw-order-document-card__empty-state .mt-button').exists()).toBe(true);
        });

        /** @regression */
        it('should show the empty state right after the listing deleted the last document', async () => {
            global.activeAclRoles = [
                'order.editor',
                'document.viewer',
            ];

            wrapper = await createWrapper({
                ...defaultProps,
                order: {
                    ...orderFixture,
                    documents: [documentFixture],
                },
            });
            await flushPromises();
            await wrapper.setData({
                documents: getCollection('document', [documentFixture]),
            });

            const listing = wrapper.findComponent('.sw-order-document-card__grid');
            expect(listing.exists()).toBe(true);

            documentSearchMock.mockResolvedValue(getCollection('document', []));
            listing.vm.$emit('delete-item-finish', documentFixture.id);
            await flushPromises();

            expect(wrapper.find('.sw-order-document-card__grid').exists()).toBe(false);
            expect(wrapper.find('.mt-empty-state').exists()).toBe(true);
            expect(wrapper.vm.showCreateDocumentButton).toBe(true);
            expect(wrapper.vm.showCardFilter).toBe(false);
        });
    });

    it('should keep the search when a search term matches no document', async () => {
        wrapper = await createWrapper({
            ...defaultProps,
            order: {
                ...orderFixture,
                documents: [documentFixture],
            },
        });
        await flushPromises();

        wrapper.vm.onSearchTermChange('no-match');
        await flushPromises();

        expect(wrapper.vm.showCardFilter).toBe(true);
        expect(wrapper.vm.showCreateDocumentButton).toBe(false);
        expect(wrapper.vm.emptyStateTitle).toBe('sw-order.documentCard.messageNoDocumentFound');
    });

    // Legacy document generation remains supported while DOCUMENT_GENERATION_REWORK is toggleable.
    it.deprecated('DOCUMENT_GENERATION_REWORK')(
        'should show the select document type modal after clicking on the create new button',
        async () => {
            global.activeAclRoles = ['order.editor', 'document.viewer'];

            wrapper = await createWrapper();

            const createNewButton = wrapper.find('.sw-order-document-grid-button');
            await createNewButton.trigger('click');

            expect(wrapper.find('sw-order-select-document-type-modal').exists()).toBeTruthy();
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should show the reworked create document modal when the feature flag is active',
        async () => {
            global.activeAclRoles = ['order.editor', 'document.viewer'];

            wrapper = await createWrapper();

            const createNewButton = wrapper.find('.sw-order-document-grid-button');
            await createNewButton.trigger('click');

            const createDocumentModal = wrapper.find('sw-order-create-document-modal');
            expect(createDocumentModal.exists()).toBeTruthy();
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should show the upload document modal from the generate button dropdown',
        async () => {
            global.activeAclRoles = ['order.editor', 'document.viewer'];

            wrapper = await createWrapper();

            await wrapper.find('.sw-order-document-grid-button-upload').trigger('click');
            await flushPromises();

            expect(wrapper.find('sw-order-upload-document-modal').exists()).toBeTruthy();
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should show Send document modal when click on Send document option',
        async () => {
            global.activeAclRoles = ['api_send_email', 'document.viewer'];

            wrapper = await createWrapper(defaultProps, 'sw.order.detail.details', actionMenuStubs);

            await wrapper.setData({
                documents: getCollection('document', [documentFixture]),
            });
            expect(wrapper.find('.sw-data-grid').exists()).toBeTruthy();

            const sendDocumentButton = wrapper.find('.sw-order-document-card__context-button-send');
            await sendDocumentButton.trigger('click');
            await flushPromises();

            const sendDocumentModal = wrapper.find('sw-order-send-document-modal');
            expect(sendDocumentModal.exists()).toBeTruthy();
            expect(wrapper.vm.sendDocument).toEqual(documentFixture);
        },
    );

    it('should show file types on order documents route', async () => {
        global.activeAclRoles = ['document.viewer'];

        wrapper = await createWrapper(defaultProps, 'sw.order.detail.documents');

        await wrapper.setData({
            documents: getCollection('document', [documentFixture]),
        });

        const columns = wrapper.findAll('.sw-data-grid__cell--header');
        // 5 data columns + 1 action column
        expect(columns).toHaveLength(6);
        expect(columns[3].text()).toBe('sw-order.documentCard.labelAvailableFormats');
    });

    it('should derive available formats from V2 document files', async () => {
        wrapper = await createWrapper(defaultProps, 'sw.order.detail.documents');

        expect(wrapper.vm.availableFormatsFilter(documentV2Fixture)).toBe('html--snippet, zugferd_xml--snippet');
    });

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should only show the download all action when multiple formats are available',
        async () => {
            wrapper = await createWrapper(defaultProps, 'sw.order.detail.documents');

            await wrapper.setData({
                documents: getCollection('document', [
                    {
                        ...documentFixture,
                        documentMediaFile: { fileExtension: 'pdf' },
                        documentA11yMediaFile: null,
                    },
                ]),
            });

            expect(wrapper.find('.sw-order-document-card__context-button-download-all-formats').exists()).toBe(false);
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should download a V2 archive when using the download all action with the feature flag active',
        async () => {
            global.activeAclRoles = ['document.viewer'];
            URL.createObjectURL = jest.fn().mockReturnValue('blob:download');
            const dispatchEventSpy = jest.spyOn(HTMLAnchorElement.prototype, 'dispatchEvent').mockImplementation(() => true);
            wrapper = await createWrapper(defaultProps, 'sw.order.detail.documents');

            await wrapper.setData({
                documents: getCollection('document', [
                    {
                        ...documentFixture,
                        documentFiles: [
                            {
                                documentFormat: 'html',
                            },
                            {
                                documentFormat: 'pdf',
                            },
                        ],
                        documentMediaFile: null,
                        documentA11yMediaFile: null,
                    },
                ]),
            });

            await wrapper.find('.sw-order-document-card__actions-button').trigger('click');
            await flushPromises();

            // The download-formats action is a nested sub-menu teleported into document.body, opened by
            // clicking its parent trigger - it cannot be reached via wrapper.find().
            document.body.querySelector('.sw-order-document-card__context-button-download-pdf')?.click();
            await flushPromises();

            document.body.querySelector('.sw-order-document-card__context-button-download-all-formats')?.click();
            await flushPromises();

            expect(getDocumentArchiveV2Mock).toHaveBeenCalledWith(['document1']);
            dispatchEventSpy.mockRestore();
        },
    );

    // Legacy document generation remains supported while DOCUMENT_GENERATION_REWORK is toggleable.
    it.deprecated('DOCUMENT_GENERATION_REWORK')(
        'should render the legacy context menu actions when the feature flag is inactive',
        async () => {
            wrapper = await createWrapper();

            await wrapper.setData({
                documents: getCollection('document', [documentFixture]),
            });

            expect(wrapper.find('sw-context-menu-item.sw-order-document-card__context-button-open-pdf').exists()).toBe(true);
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should render the reworked action menu when the feature flag is active',
        async () => {
            wrapper = await createWrapper();

            await wrapper.setData({
                documents: getCollection('document', [documentFixture]),
            });

            await wrapper.find('.sw-order-document-card__actions-button').trigger('click');

            expect(document.body.querySelector('.mt-action-menu')).not.toBeNull();
            expect(wrapper.find('.sw-context-menu-item.sw-order-document-card__context-button-open-pdf').exists()).toBe(
                false,
            );
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should open an existing document through the V2 endpoint when the feature flag is active',
        async () => {
            global.activeAclRoles = ['document.viewer'];
            const dispatchEventSpy = jest.spyOn(HTMLAnchorElement.prototype, 'dispatchEvent').mockImplementation(() => true);

            wrapper = await createWrapper(defaultProps, 'sw.order.detail.details', actionMenuStubs);

            await wrapper.setData({
                documents: getCollection('document', [documentFixture]),
            });

            await wrapper.find('.sw-order-document-card__context-button-open-format').trigger('click');
            await flushPromises();

            expect(getDocumentV2Mock).toHaveBeenCalledWith(documentFixture.id, 'pdf');
            expect(getDocumentLegacyMock).not.toHaveBeenCalled();
            dispatchEventSpy.mockRestore();
        },
    );

    // Legacy document generation remains supported while DOCUMENT_GENERATION_REWORK is toggleable.
    it.deprecated('DOCUMENT_GENERATION_REWORK')(
        'should open an existing document through the legacy endpoint when the feature flag is inactive',
        async () => {
            global.activeAclRoles = ['document.viewer'];
            URL.createObjectURL = jest.fn().mockReturnValue('blob:legacy-document');
            const dispatchEventSpy = jest.spyOn(HTMLAnchorElement.prototype, 'dispatchEvent').mockImplementation(() => true);

            wrapper = await createWrapper();

            await wrapper.setData({
                documents: getCollection('document', [documentFixture]),
            });

            await wrapper.find('.sw-order-document-card__context-button-open-pdf').trigger('click');
            await flushPromises();

            expect(getDocumentLegacyMock).toHaveBeenCalledWith(
                documentFixture.id,
                documentFixture.deepLinkCode,
                expect.any(Object),
                true,
                'pdf',
            );
            expect(getDocumentV2Mock).not.toHaveBeenCalled();
            dispatchEventSpy.mockRestore();
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should download an existing document through the V2 endpoint when the feature flag is active',
        async () => {
            global.activeAclRoles = ['document.viewer'];
            const dispatchEventSpy = jest.spyOn(HTMLAnchorElement.prototype, 'dispatchEvent').mockImplementation(() => true);

            wrapper = await createWrapper(defaultProps, 'sw.order.detail.details', actionMenuStubs);

            await wrapper.setData({
                documents: getCollection('document', [documentFixture]),
            });

            await wrapper.find('.sw-order-document-card__context-button-download-format').trigger('click');
            await flushPromises();

            expect(getDocumentV2Mock).toHaveBeenCalledWith(documentFixture.id, 'pdf');
            expect(getDocumentLegacyMock).not.toHaveBeenCalled();
            dispatchEventSpy.mockRestore();
        },
    );

    // Legacy document generation remains supported while DOCUMENT_GENERATION_REWORK is toggleable.
    it.deprecated('DOCUMENT_GENERATION_REWORK')(
        'should download an existing document through the legacy endpoint when the feature flag is inactive',
        async () => {
            global.activeAclRoles = ['document.viewer'];
            URL.createObjectURL = jest.fn().mockReturnValue('blob:legacy-document');
            const dispatchEventSpy = jest.spyOn(HTMLAnchorElement.prototype, 'dispatchEvent').mockImplementation(() => true);

            wrapper = await createWrapper();

            await wrapper.setData({
                documents: getCollection('document', [documentFixture]),
            });

            await wrapper.find('.sw-order-document-card__context-button-download-pdf').trigger('click');
            await flushPromises();

            expect(getDocumentLegacyMock).toHaveBeenCalledWith(
                documentFixture.id,
                documentFixture.deepLinkCode,
                expect.any(Object),
                true,
                'pdf',
            );
            expect(getDocumentV2Mock).not.toHaveBeenCalled();
            dispatchEventSpy.mockRestore();
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK']).each([
        [
            'changed automatic number',
            '',
            '1001',
            true,
        ],
        [
            'unchanged automatic number',
            '',
            '1000',
            false,
        ],
        [
            'manual number',
            'manual',
            'manual',
            false,
        ],
        [
            'failed creation',
            '',
            null,
            false,
        ],
    ])('notifies appropriately for %s', async (scenario, documentNumber, assignedNumber, shouldNotify) => {
        global.activeAclRoles = ['order.editor', 'document.viewer'];
        wrapper = await createWrapper(defaultProps, 'sw.order.detail.details', {
            'sw-order-create-document-modal': {
                emits: ['update:documentType', 'document-create'],
                template: '<div class="create-document-modal" />',
            },
        });
        await wrapper.find('.sw-order-document-grid-button').trigger('click');
        const modal = wrapper.findComponent('.create-document-modal');
        modal.vm.$emit('update:documentType', { technicalName: 'invoice' });
        await flushPromises();

        if (assignedNumber === null) {
            createDocumentV2Mock.mockRejectedValueOnce(new Error('Invalid document configuration'));
        } else {
            createDocumentV2Mock.mockResolvedValueOnce({
                documentId: '1234',
                documentNumber: assignedNumber,
                formats: ['html'],
            });
        }
        const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        modal.vm.$emit(
            'document-create',
            {
                documentNumber,
                documentNumberPreview: '1000',
                requestedFileFormats: ['html'],
                documentDate: '2026-07-06T00:00:00.000Z',
                documentComment: '',
            },
            '',
        );
        await flushPromises();

        expect(createDocumentV2Mock).toHaveBeenCalledWith(
            '1234',
            'invoice',
            ['html'],
            documentNumber,
            '2026-07-06T00:00:00.000Z',
            '',
            undefined,
            null,
            undefined,
        );
        const numberChangedNotification = expect.objectContaining({
            variant: 'info',
            message: 'sw-order.documentCard.info.DOCUMENT__NUMBER_WAS_CHANGED',
        });
        if (shouldNotify) {
            expect(notificationSpy).toHaveBeenCalledWith(numberChangedNotification);
        } else {
            expect(notificationSpy).not.toHaveBeenCalledWith(numberChangedNotification);
        }
        notificationSpy.mockRestore();
        wrapper.unmount();
    });

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should use the V2 create endpoint when the feature flag is active',
        async () => {
            URL.createObjectURL = jest.fn().mockReturnValue('blob:download');
            const dispatchEventSpy = jest.spyOn(HTMLAnchorElement.prototype, 'dispatchEvent').mockImplementation(() => true);

            wrapper = await createWrapper();

            await wrapper.setData({
                currentDocumentType: {
                    technicalName: 'invoice',
                },
            });

            await wrapper.vm.onCreateDocument(
                {
                    documentComment: '',
                    documentDate: '2026-07-06T00:00:00.000Z',
                    documentNumber: '1000',
                    requestedFileFormats: ['html'],
                },
                'download',
            );

            expect(createDocumentMock).not.toHaveBeenCalled();
            expect(createDocumentV2Mock).toHaveBeenCalledWith(
                '1234',
                'invoice',
                ['html'],
                '1000',
                '2026-07-06T00:00:00.000Z',
                '',
                undefined,
                null,
                undefined,
            );
            expect(getDocumentV2Mock).toHaveBeenCalledWith('1234', 'html');
            dispatchEventSpy.mockRestore();
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should download the V2 archive after creating multiple formats',
        async () => {
            URL.createObjectURL = jest.fn().mockReturnValue('blob:download');
            const dispatchEventSpy = jest.spyOn(HTMLAnchorElement.prototype, 'dispatchEvent').mockImplementation(() => true);

            wrapper = await createWrapper();

            createDocumentV2Mock.mockResolvedValueOnce({
                documentId: '1234',
                deepLinkCode: '12341234',
                formats: ['html', 'pdf'],
            });

            await wrapper.setData({
                currentDocumentType: {
                    technicalName: 'invoice',
                },
            });

            await wrapper.vm.onCreateDocument(
                {
                    documentComment: '',
                    documentDate: '2026-07-06T00:00:00.000Z',
                    documentNumber: '1000',
                    requestedFileFormats: ['html', 'pdf'],
                },
                'download',
            );

            expect(createDocumentMock).not.toHaveBeenCalled();
            expect(createDocumentV2Mock).toHaveBeenCalledWith(
                '1234',
                'invoice',
                ['html', 'pdf'],
                '1000',
                '2026-07-06T00:00:00.000Z',
                '',
                undefined,
                null,
                undefined,
            );
            expect(getDocumentV2Mock).not.toHaveBeenCalled();
            expect(getDocumentArchiveV2Mock).toHaveBeenCalledWith(['1234']);
            dispatchEventSpy.mockRestore();
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should open the send modal after creating a V2 document',
        async () => {
            wrapper = await createWrapper();

            await wrapper.setData({
                currentDocumentType: {
                    technicalName: 'invoice',
                },
            });

            await wrapper.vm.onCreateDocument(
                {
                    documentComment: '',
                    documentDate: '2026-07-06T00:00:00.000Z',
                    documentNumber: '1000',
                    requestedFileFormats: ['html'],
                },
                'send',
            );
            await flushPromises();

            expect(createDocumentMock).not.toHaveBeenCalled();
            expect(createDocumentV2Mock).toHaveBeenCalledWith(
                '1234',
                'invoice',
                ['html'],
                '1000',
                '2026-07-06T00:00:00.000Z',
                '',
                undefined,
                null,
                undefined,
            );
            expect(wrapper.vm.showSendDocumentModal).toBe(true);
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should use the V2 upload endpoint for uploaded custom documents',
        async () => {
            wrapper = await createWrapper();

            await wrapper.setData({
                currentDocumentType: {
                    technicalName: 'invoice',
                },
            });

            const file = new File(['pdf'], 'document.pdf', { type: 'application/pdf' });

            await wrapper.vm.onUploadDocument(
                {
                    documentComment: '',
                    documentDate: '2026-07-06T00:00:00.000Z',
                    documentMediaFileId: null,
                    documentNumber: '1000',
                    requestedFormats: ['pdf'],
                },
                null,
                file,
            );

            expect(createDocumentV2Mock).not.toHaveBeenCalled();
            expect(createDocumentMock).not.toHaveBeenCalled();
            expect(uploadDocumentV2Mock).toHaveBeenCalledWith(
                '1234',
                'order-version-id',
                'invoice',
                'pdf',
                '1000',
                null,
                file,
            );
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should use the V2 preview endpoint when the feature flag is active',
        async () => {
            URL.createObjectURL = jest.fn().mockReturnValue('blob:preview');

            wrapper = await createWrapper();

            await wrapper.setData({
                currentDocumentType: {
                    technicalName: 'invoice',
                },
            });

            await wrapper.vm.onPreview(
                {
                    documentComment: '',
                    documentDate: '2026-07-06T00:00:00.000Z',
                    documentNumber: '1000',
                },
                'html',
            );

            expect(getDocumentPreviewV2Mock).toHaveBeenCalledWith(
                '1234',
                'invoice',
                'html',
                '1000',
                '2026-07-06T00:00:00.000Z',
                '',
                null,
                undefined,
                undefined,
            );
        },
    );

    /**
     * Credit note and cancellation previews rendered against the latest invoice of the order,
     * because the referenced invoice was not sent.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23894
     */
    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should preview a V2 document against the selected invoice',
        async () => {
            URL.createObjectURL = jest.fn().mockReturnValue('blob:preview');
            global.activeAclRoles = ['order.editor', 'document.viewer'];

            wrapper = await createWrapper(defaultProps, 'sw.order.detail.details', {
                'sw-order-create-document-modal': {
                    emits: ['update:documentType', 'preview-show'],
                    template: '<div class="create-document-modal" />',
                },
            });
            await wrapper.find('.sw-order-document-grid-button').trigger('click');
            const modal = wrapper.findComponent('.create-document-modal');
            modal.vm.$emit('update:documentType', { technicalName: 'storno' });
            await flushPromises();

            modal.vm.$emit(
                'preview-show',
                {
                    documentComment: '',
                    documentDate: '2026-07-06T00:00:00.000Z',
                    documentNumber: '1000',
                },
                'html',
                'older-invoice-id',
            );
            await flushPromises();

            expect(getDocumentPreviewV2Mock).toHaveBeenCalledWith(
                '1234',
                'storno',
                'html',
                '1000',
                '2026-07-06T00:00:00.000Z',
                '',
                'older-invoice-id',
                undefined,
                undefined,
            );
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should not fail when the V2 preview endpoint handles an error',
        async () => {
            wrapper = await createWrapper();

            getDocumentPreviewV2Mock.mockResolvedValue(undefined);

            await wrapper.setData({
                currentDocumentType: {
                    technicalName: 'invoice',
                },
            });

            await expect(
                wrapper.vm.onPreview(
                    {
                        documentComment: '',
                        documentDate: '2026-07-06T00:00:00.000Z',
                        documentNumber: '1000',
                    },
                    'html',
                ),
            ).resolves.toBeUndefined();
            expect(wrapper.vm.isLoadingPreview).toBe(false);
        },
    );

    it('should show attach column when attachView is true', async () => {
        global.activeAclRoles = ['document.viewer'];
        wrapper = await createWrapper();

        await wrapper.setData({
            documents: getCollection('document', [documentFixture]),
        });

        let columns = wrapper.findAll('.sw-data-grid__cell--header');
        // 4 data columns + 1 action column
        expect(columns).toHaveLength(5);

        await wrapper.setProps({
            attachView: true,
        });

        columns = wrapper.findAll('.sw-data-grid__cell--header');
        expect(columns).toHaveLength(6);
        expect(columns[4].text()).toBe('sw-order.documentCard.labelAttach');
    });

    it('should show card filter when order has document', async () => {
        global.activeAclRoles = [];

        wrapper = await createWrapper();

        expect(wrapper.find('sw-card-filter').exists()).toBeFalsy();

        await wrapper.setProps({
            order: {
                documents: getCollection('document', [documentFixture]),
            },
        });

        await wrapper.setData({
            documents: getCollection('document', [documentFixture]),
        });

        expect(wrapper.find('sw-card-filter').exists()).toBeTruthy();
    });

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should change sent status when click on "Mark as unsent" context menu',
        async () => {
            global.activeAclRoles = ['document.viewer'];

            wrapper = await createWrapper(defaultProps, 'sw.order.detail.details', actionMenuStubs);

            await wrapper.setData({
                documents: getCollection('document', [documentFixture]),
            });

            expect(wrapper.find('.sw-data-grid__cell--sent sw-data-grid-column-boolean').attributes('value')).toBe('true');

            // Mark as sent option is disabled
            const markSentButton = wrapper.find('.sw-order-document-card__context-button-mark-sent');
            expect(markSentButton.element.disabled).toBe(true);

            // Mark as unsent
            const markUnsentButton = wrapper.find('.sw-order-document-card__context-button-mark-unsent');
            await markUnsentButton.trigger('click');

            expect(wrapper.find('.sw-data-grid__cell--sent sw-data-grid-column-boolean').attributes('value')).toBeFalsy();
            expect(markUnsentButton.element.disabled).toBe(true);
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should change sent status when click on "Mark as sent" context menu',
        async () => {
            global.activeAclRoles = ['document.viewer'];

            wrapper = await createWrapper(defaultProps, 'sw.order.detail.details', actionMenuStubs);

            await wrapper.setData({
                documents: getCollection('document', [
                    {
                        ...documentFixture,
                        sent: false,
                    },
                ]),
            });

            const spyMarkDocumentAsSent = jest.spyOn(wrapper.vm, 'markDocumentAsSent');

            expect(wrapper.find('.sw-data-grid__cell--sent sw-data-grid-column-boolean').attributes('value')).toBe('false');

            // Mark as unsent option is disabled
            const markUnsentButton = wrapper.find('.sw-order-document-card__context-button-mark-unsent');
            expect(markUnsentButton.element.disabled).toBe(true);

            // Mark as unsent
            const markSentButton = wrapper.find('.sw-order-document-card__context-button-mark-sent');
            await markSentButton.trigger('click');

            expect(spyMarkDocumentAsSent).toHaveBeenCalledTimes(1);
            expect(markSentButton.element.disabled).toBe(true);
        },
    );

    // @deprecated tag:v6.9.0 - Test will be removed with document generation v1.
    it.deprecated('DOCUMENT_GENERATION_REWORK')(
        'should show Send mail modal when choosing option Create and send in Create document modal',
        async () => {
            global.activeAclRoles = ['order.editor'];

            wrapper = await createWrapper();

            await wrapper.setData({
                currentDocumentType: {
                    id: '1',
                    name: 'Invoice',
                    technicalName: 'invoice',
                    translated: {
                        name: 'Invoice',
                    },
                },
                showModal: true,
            });

            expect(wrapper.find('.sw-modal[title="sw-order.documentModal.modalTitle - Invoice"]').exists()).toBeTruthy();

            await wrapper.find('.sw-order-document-settings-invoice-modal__document-number input').setValue('1000');
            expect(wrapper.find('.sw-order-document-settings-invoice-modal__document-number input').element.value).toBe(
                '1000',
            );

            await wrapper.find('.sw-order-document-settings-modal__send-button').trigger('click');
            await flushPromises();

            expect(wrapper.find('sw-order-send-document-modal').exists()).toBeTruthy();
        },
    );

    // @deprecated tag:v6.9.0 - Test will be removed with document generation v1.
    it.deprecated('DOCUMENT_GENERATION_REWORK')(
        'should call downloadDocument method when choosing option Create and download in Create document modal',
        async () => {
            global.activeAclRoles = ['order.editor'];

            wrapper = await createWrapper();

            wrapper.vm.downloadDocument = jest.fn();

            await wrapper.setData({
                currentDocumentType: {
                    id: '1',
                    name: 'Invoice',
                    technicalName: 'invoice',
                    translated: {
                        name: 'Invoice',
                    },
                },
                showModal: true,
            });

            expect(wrapper.find('.sw-modal[title="sw-order.documentModal.modalTitle - Invoice"]').exists()).toBeTruthy();

            await wrapper.find('.sw-order-document-settings-invoice-modal__document-number input').setValue('1000');
            expect(wrapper.find('.sw-order-document-settings-invoice-modal__document-number input').element.value).toBe(
                '1000',
            );

            await wrapper.find('.sw-order-document-settings-modal__download-button').trigger('click');
            await flushPromises();

            expect(wrapper.vm.downloadDocument).toHaveBeenCalled();
            wrapper.vm.downloadDocument.mockRestore();
        },
    );

    // Legacy document generation remains supported while DOCUMENT_GENERATION_REWORK is toggleable.
    it.deprecated('DOCUMENT_GENERATION_REWORK').each([
        {
            technicalName: DOCUMENT_TYPES.ZUGFERD_INVOICE,
            inputSelector: '.sw-order-document-settings-invoice-modal__document-number input',
            invoice: false,
        },
        {
            technicalName: DOCUMENT_TYPES.ZUGFERD_CANCELLATION_INVOICE,
            inputSelector: '.sw-order-document-settings-storno-modal__document-number input',
            invoice: true,
        },
        {
            technicalName: DOCUMENT_TYPES.ZUGFERD_CREDIT_NOTE,
            inputSelector: '.sw-order-document-settings-credit-note-modal__document-number input',
            invoice: true,
        },
    ])(
        'should call downloadDocument with xml fileType for $technicalName',
        async ({ technicalName, inputSelector, invoice }) => {
            global.activeAclRoles = ['order.editor'];

            wrapper = await createWrapper({
                ...defaultProps,
                order: {
                    ...orderFixture,
                    documents: [
                        {
                            documentType: {
                                technicalName: DOCUMENT_TYPES.INVOICE,
                            },
                            config: {
                                custom: {
                                    documentNumber: '1000',
                                },
                            },
                        },
                    ],
                },
            });

            const downloadDocumentSpy = jest.spyOn(wrapper.vm, 'downloadDocument').mockImplementation(() => {});

            await wrapper.setData({
                currentDocumentType: {
                    id: '5',
                    technicalName,
                    name: 'test',
                    translated: { name: 'test' },
                },
                showModal: true,
            });

            await flushPromises();
            await wrapper.find(inputSelector).setValue('1000');

            if (invoice) {
                await wrapper.find('.mt-select__selection').trigger('click');
                await wrapper.find('.mt-select-result-list .mt-select-result').trigger('click');
            }

            await wrapper.find('.sw-order-document-settings-modal__download-button').trigger('click');
            await flushPromises();

            expect(downloadDocumentSpy).toHaveBeenCalledWith(expect.any(String), expect.any(String), 'xml');
            downloadDocumentSpy.mockRestore();
        },
    );

    // Legacy document generation remains supported while DOCUMENT_GENERATION_REWORK is toggleable.
    it.deprecated('DOCUMENT_GENERATION_REWORK')(
        'should call downloadDocument with pdf fileType for regular invoice',
        async () => {
            global.activeAclRoles = ['order.editor'];

            wrapper = await createWrapper();

            const downloadDocumentSpy = jest.spyOn(wrapper.vm, 'downloadDocument').mockImplementation(() => {});

            await wrapper.setData({
                currentDocumentType: {
                    id: '1',
                    name: 'Invoice',
                    technicalName: 'invoice',
                    translated: { name: 'Invoice' },
                },
                showModal: true,
            });

            await wrapper.find('.sw-order-document-settings-invoice-modal__document-number input').setValue('1000');
            await wrapper.find('.sw-order-document-settings-modal__download-button').trigger('click');
            await flushPromises();

            expect(downloadDocumentSpy).toHaveBeenCalledWith(expect.any(String), expect.any(String), 'pdf');
            downloadDocumentSpy.mockRestore();
        },
    );

    it('should show permission tooltip message on Create document button correctly', async () => {
        global.activeAclRoles = [];

        wrapper = await createWrapper();

        const buttonCreate = wrapper.find('.sw-order-document-grid-button');
        expect(buttonCreate.attributes('tooltip-message')).toBe('sw-privileges.tooltip.warning');
        expect(buttonCreate.attributes('disabled')).toBeDefined();
    });

    it('should show order unsaved tooltip message on Create document button correctly', async () => {
        global.activeAclRoles = ['order.editor', 'document.viewer'];

        wrapper = await createWrapper();

        Shopware.Store.get('swOrderDetail').editing = true;
        await flushPromises();

        const buttonCreate = wrapper.findComponent('.sw-order-document-grid-button');
        expect(buttonCreate.attributes()['tooltip-message']).toBe('sw-order.documentTab.tooltipSaveBeforeCreateDocument');
        expect(buttonCreate.attributes('disabled')).toBeDefined();
    });

    it('should search documents with criteria queries', async () => {
        global.activeAclRoles = [];

        wrapper = await createWrapper();

        expect(wrapper.vm.documentCriteria.term).toBeNull();
        expect(wrapper.vm.documentCriteria.queries).toEqual([]);

        await wrapper.setData({
            term: '1000',
        });

        expect(wrapper.vm.documentCriteria.term).toBe('1000');
        expect(wrapper.vm.documentCriteria.queries).toEqual([
            {
                score: 500,
                query: {
                    type: 'contains',
                    field: 'config.documentDate',
                    value: '1000',
                },
            },
            {
                score: 500,
                query: {
                    type: 'equals',
                    field: 'config.documentNumber',
                    value: '1000',
                },
            },
        ]);
    });

    /**
     * The documents card kept showing the previous order's documents after switching orders.
     * @regression
     * @see https://github.com/shopware/shopware/issues/21619
     */
    describe('switching orders', () => {
        /** @regression */
        it('should load the documents of the new order when the order changes', async () => {
            wrapper = await createWrapper();

            const otherOrderDocument = { ...documentFixture, id: 'other-order-document', orderId: 'other-order' };
            documentSearchMock.mockClear();
            documentSearchMock.mockResolvedValue(getCollection('document', [otherOrderDocument]));

            await wrapper.setProps({
                order: { ...orderFixture, id: 'other-order' },
            });
            await flushPromises();

            expect(documentSearchMock).toHaveBeenCalledTimes(1);
            expect(documentSearchMock.mock.calls[0][0].filters).toEqual([
                { type: 'equals', field: 'order.id', value: 'other-order' },
            ]);
            expect(wrapper.vm.documents).toHaveLength(1);
            expect(wrapper.vm.documents.first().id).toBe('other-order-document');
        });

        /** @regression */
        it('should ignore documents of the previous order that arrive after the order changed', async () => {
            wrapper = await createWrapper();

            const previousOrderDocument = { ...documentFixture, id: 'previous-order-document' };
            const otherOrderDocument = { ...documentFixture, id: 'other-order-document', orderId: 'other-order' };
            let resolvePreviousOrderSearch;
            documentSearchMock.mockReset();
            documentSearchMock
                .mockReturnValueOnce(
                    new Promise((resolve) => {
                        resolvePreviousOrderSearch = resolve;
                    }),
                )
                .mockResolvedValueOnce(getCollection('document', [otherOrderDocument]));

            wrapper.vm.getList();
            await wrapper.setProps({
                order: { ...orderFixture, id: 'other-order' },
            });
            await flushPromises();

            resolvePreviousOrderSearch(getCollection('document', [previousOrderDocument]));
            await flushPromises();

            expect(wrapper.vm.documents).toHaveLength(1);
            expect(wrapper.vm.documents.first().id).toBe('other-order-document');
        });
    });

    it('should not reload the documents when the order is updated without changing its id', async () => {
        wrapper = await createWrapper();
        documentSearchMock.mockClear();

        await wrapper.setProps({
            order: { ...orderFixture, orderNumber: '10001' },
        });
        await flushPromises();

        expect(documentSearchMock).not.toHaveBeenCalled();
    });

    /**
     * Document type names were empty when the content language lacked a translation.
     * @regression
     * @see https://github.com/shopware/shopware/pull/20936
     */
    it('should label a document with the translated document type when the current language has no name', async () => {
        const wrapper = await createWrapper();

        expect(
            wrapper.vm.documentTypeLabel({
                documentType: { name: null, technicalName: 'invoice', translated: { name: 'Invoice' } },
            }),
        ).toBe('Invoice');
    });

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK']).each([
        [DOCUMENT_TYPES.ZUGFERD_INVOICE, DOCUMENT_TYPES.INVOICE],
        [DOCUMENT_TYPES.ZUGFERD_EMBEDDED_INVOICE, DOCUMENT_TYPES.INVOICE],
        [DOCUMENT_TYPES.ZUGFERD_CREDIT_NOTE, DOCUMENT_TYPES.CREDIT_NOTE],
        [DOCUMENT_TYPES.ZUGFERD_EMBEDDED_CREDIT_NOTE, DOCUMENT_TYPES.CREDIT_NOTE],
        [DOCUMENT_TYPES.ZUGFERD_CANCELLATION_INVOICE, DOCUMENT_TYPES.CANCELLATION_INVOICE],
        [DOCUMENT_TYPES.ZUGFERD_EMBEDDED_CANCELLATION_INVOICE, DOCUMENT_TYPES.CANCELLATION_INVOICE],
        [DOCUMENT_TYPES.INVOICE, DOCUMENT_TYPES.INVOICE],
        [DOCUMENT_TYPES.DELIVERY_NOTE, DOCUMENT_TYPES.DELIVERY_NOTE],
    ])('should label a %s document by its family %s', async (typeName, family) => {
        wrapper = await createWrapper(defaultProps, 'sw.order.detail.documents');

        await wrapper.setData({
            documents: getCollection('document', [{ ...documentFixture, typeName }]),
        });
        await flushPromises();

        expect(wrapper.find('.sw-data-grid__row--0 .sw-data-grid__cell--typeName').text()).toBe(`${family}--type-snippet`);
    });

    // The attach view has no formats column, so the document type is all that tells ZUGFeRD documents apart.
    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should label a legacy ZUGFeRD document by its own type in the attach view',
        async () => {
            wrapper = await createWrapper({ ...defaultProps, attachView: true });

            await wrapper.setData({
                documents: getCollection('document', [
                    { ...documentFixture, typeName: DOCUMENT_TYPES.ZUGFERD_EMBEDDED_INVOICE },
                ]),
            });
            await flushPromises();

            expect(wrapper.find('.sw-data-grid__row--0 .sw-data-grid__cell--typeName').text()).toBe(
                `${DOCUMENT_TYPES.ZUGFERD_EMBEDDED_INVOICE}--type-snippet`,
            );
        },
    );

    // Legacy document generation remains supported while DOCUMENT_GENERATION_REWORK is toggleable.
    // Its formats column shows a plain and a ZUGFeRD embedded invoice alike as PDF.
    it.deprecated('DOCUMENT_GENERATION_REWORK')(
        'should label a legacy ZUGFeRD document by its own type with document generation v1',
        async () => {
            wrapper = await createWrapper(defaultProps, 'sw.order.detail.documents');

            await wrapper.setData({
                documents: getCollection('document', [
                    { ...documentFixture, typeName: DOCUMENT_TYPES.ZUGFERD_EMBEDDED_INVOICE },
                ]),
            });
            await flushPromises();

            expect(wrapper.find('.sw-data-grid__row--0 .sw-data-grid__cell--documentType-name').text()).toBe(
                `${DOCUMENT_TYPES.ZUGFERD_EMBEDDED_INVOICE}--type-snippet`,
            );
        },
    );

    it('should exclude app-provided document types from documentTypeCriteria', async () => {
        global.activeAclRoles = [];
        wrapper = await createWrapper();

        expect(wrapper.vm.documentTypeCriteria.filters).toContainEqual({
            type: 'not',
            operator: 'AND',
            queries: [
                {
                    type: 'equals',
                    field: 'technicalName',
                    value: 'app_provided',
                },
            ],
        });
    });

    it('should render the only pdf on available formats column', async () => {
        wrapper = await createWrapper(defaultProps, 'sw.order.detail.documents');

        await wrapper.setData({
            documents: getCollection('document', [
                { ...documentFixture, documentMediaFile: { fileExtension: 'pdf' }, documentA11yMediaFile: null },
            ]),
        });

        await flushPromises();

        const row = wrapper.find('.sw-data-grid__row--0');
        const fileTypes = row.find('.sw-data-grid__cell--fileTypes');

        expect(fileTypes.text()).toBe('pdf--snippet');
    });

    it('should render html and pdf on available formats column', async () => {
        wrapper = await createWrapper(defaultProps, 'sw.order.detail.documents');

        await wrapper.setData({
            documents: getCollection('document', [
                {
                    ...documentFixture,
                    documentMediaFile: {
                        fileExtension: 'pdf',
                    },
                    documentA11yMediaFile: {
                        fileExtension: 'html',
                    },
                },
            ]),
        });

        await flushPromises();

        const row = wrapper.find('.sw-data-grid__row--0');
        const fileTypes = row.find('.sw-data-grid__cell--fileTypes');

        expect(fileTypes.text()).toBe('pdf--snippet, html--snippet');
    });

    /**
     * A ZUGFeRD-only document was listed with an extra PDF, because its deprecated primary media file
     * points at the same media as its ZUGFeRD document file.
     * @regression
     * @see https://github.com/shopware/shopware/issues/23515
     */
    it('should not list the legacy media files of a V2 document as extra formats on available formats column', async () => {
        wrapper = await createWrapper(defaultProps, 'sw.order.detail.documents');

        await wrapper.setData({
            documents: getCollection('document', [
                {
                    ...documentFixture,
                    documentFiles: [
                        { documentFormat: 'zugferd_embedded_pdf', mediaId: 'zugferdMedia' },
                        { documentFormat: 'html', mediaId: 'htmlMedia' },
                    ],
                    documentMediaFileId: 'zugferdMedia',
                    documentMediaFile: { id: 'zugferdMedia', fileExtension: 'pdf' },
                    documentA11yMediaFileId: 'htmlMedia',
                    documentA11yMediaFile: { id: 'htmlMedia', fileExtension: 'html' },
                },
            ]),
        });

        await flushPromises();

        const row = wrapper.find('.sw-data-grid__row--0');
        const fileTypes = row.find('.sw-data-grid__cell--fileTypes');

        expect(fileTypes.text()).toBe('zugferd_embedded_pdf--snippet, html--snippet');
    });

    /**
     * Formats generated by document generation v1 and v2 for the same document are all listed,
     * so switching between both versions keeps every generated file reachable.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23744#discussion_r4838468595
     */
    it('should list a legacy media file of another generation next to the V2 formats on available formats column', async () => {
        wrapper = await createWrapper(defaultProps, 'sw.order.detail.documents');

        await wrapper.setData({
            documents: getCollection('document', [
                {
                    ...documentFixture,
                    documentFiles: [
                        { documentFormat: 'zugferd_embedded_pdf', mediaId: 'zugferdMedia' },
                    ],
                    documentMediaFileId: 'legacyPdfMedia',
                    documentMediaFile: { id: 'legacyPdfMedia', fileExtension: 'pdf' },
                    documentA11yMediaFileId: null,
                    documentA11yMediaFile: null,
                },
            ]),
        });

        await flushPromises();

        const row = wrapper.find('.sw-data-grid__row--0');
        const fileTypes = row.find('.sw-data-grid__cell--fileTypes');

        expect(fileTypes.text()).toBe('zugferd_embedded_pdf--snippet, pdf--snippet');
    });

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should render the delete-button when attachView is false',
        async () => {
            global.activeAclRoles = ['document.deleter'];

            wrapper = await createWrapper(defaultProps, 'sw.order.detail.details', actionMenuStubs);

            await wrapper.setData({
                documents: getCollection('document', [documentFixture]),
            });

            const deleteButton = wrapper.find(buttonDeleteClassDocumentCard);
            expect(deleteButton.exists()).toBe(true);
            expect(deleteButton.element.disabled).toBe(false);
        },
    );

    it('should disable the delete-button when attachView is true', async () => {
        global.activeAclRoles = ['document.deleter'];

        wrapper = await createWrapper(
            {
                ...defaultProps,
                attachView: true,
            },
            'sw.order.detail.documents',
        );

        await wrapper.setData({
            documents: getCollection('document', [documentFixture]),
        });

        const deleteButton = wrapper.find(buttonDeleteClassEntityListing);
        expect(deleteButton.exists()).toBe(true);
        expect(deleteButton.attributes('disabled')).toBe('true');
    });

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should have a disabled delete-button with missing permissions',
        async () => {
            global.activeAclRoles = ['document.viewer'];

            wrapper = await createWrapper(defaultProps, 'sw.order.detail.documents', actionMenuStubs);

            await wrapper.setData({
                documents: getCollection('document', [documentFixture]),
            });

            const deleteButton = wrapper.find(buttonDeleteClassDocumentCard);
            expect(deleteButton.exists()).toBe(true);
            expect(deleteButton.element.disabled).toBe(true);
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should open the delete confirmation modal when delete button was clicked',
        async () => {
            global.activeAclRoles = ['document.deleter'];

            wrapper = await createWrapper(defaultProps, 'sw.order.detail.details', actionMenuStubs);

            await wrapper.setData({
                documents: getCollection('document', [documentFixture]),
            });

            expect(wrapper.find('.sw-modal').exists()).toBe(false);

            await wrapper.find(buttonDeleteClassDocumentCard).trigger('click');

            await flushPromises();

            expect(wrapper.find('.sw-modal').exists()).toBe(true);
            expect(wrapper.find('.mt-banner--attention').exists()).toBe(true);

            const message = wrapper.find('.mt-banner__message');
            expect(message.exists()).toBe(true);
            expect(message.text()).toBe('sw-order.documentCard.confirmDeleteText');

            expect(wrapper.find('.mt-button--secondary').exists()).toBe(true);
            expect(wrapper.find('.mt-button--critical').exists()).toBe(true);
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should remove the document from the list when delete was successful',
        async () => {
            global.activeAclRoles = ['document.deleter'];

            wrapper = await createWrapper(defaultProps, 'sw.order.detail.details', actionMenuStubs);

            await wrapper.setData({
                documents: getCollection('document', [documentFixture]),
            });

            documentSearchMock.mockResolvedValue(getCollection('document', []));

            expect(wrapper.findAll('.sw-data-grid__body .sw-data-grid__row')).toHaveLength(1);

            await wrapper.find(buttonDeleteClassDocumentCard).trigger('click');

            await flushPromises();

            await wrapper.find('.mt-button--critical').trigger('click');

            await flushPromises();

            expect(wrapper.find('.sw-modal').exists()).toBe(false);
            expect(wrapper.findAll('.sw-data-grid__body .sw-data-grid__row')).toHaveLength(0);
        },
    );

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'should not remove the document from the list when delete return an exception',
        async () => {
            global.activeAclRoles = ['document.deleter'];

            wrapper = await createWrapper(defaultProps, 'sw.order.detail.details', actionMenuStubs);

            await wrapper.setData({
                documents: getCollection('document', [documentFixture]),
            });

            documentDeleteMock.mockRejectedValue({
                response: {
                    data: {
                        errors: [
                            {
                                status: '422',
                                code: 'ERROR_CODE',
                                detail: 'Detailed error message',
                                title: 'Error Title',
                            },
                        ],
                    },
                },
            });

            expect(wrapper.findAll('.sw-data-grid__body .sw-data-grid__row')).toHaveLength(1);

            await wrapper.find(buttonDeleteClassDocumentCard).trigger('click');

            await flushPromises();

            await wrapper.find('.mt-button--critical').trigger('click');

            await flushPromises();

            expect(wrapper.findAll('.sw-data-grid__body .sw-data-grid__row')).toHaveLength(1);
        },
    );

    // @deprecated tag:v6.9.0 - Test will be removed with document generation v1.
    it.deprecated('DOCUMENT_GENERATION_REWORK').each([
        {
            technicalName: DOCUMENT_TYPES.INVOICE,
            expectedSelector: '.sw-order-document-settings-invoice-modal__document-number',
        },
        {
            technicalName: DOCUMENT_TYPES.DELIVERY_NOTE,
            expectedSelector: '.sw-order-document-settings-delivery-note-modal__document-number',
        },
        {
            technicalName: DOCUMENT_TYPES.CREDIT_NOTE,
            expectedSelector: '.sw-order-document-settings-credit-note-modal__document-number',
        },
        {
            technicalName: DOCUMENT_TYPES.CANCELLATION_INVOICE,
            expectedSelector: '.sw-order-document-settings-storno-modal__document-number',
        },
        {
            technicalName: DOCUMENT_TYPES.ZUGFERD_INVOICE,
            expectedSelector: '.sw-order-document-settings-invoice-modal__document-number',
        },
        {
            technicalName: DOCUMENT_TYPES.ZUGFERD_EMBEDDED_INVOICE,
            expectedSelector: '.sw-order-document-settings-invoice-modal__document-number',
        },
        {
            technicalName: DOCUMENT_TYPES.ZUGFERD_CANCELLATION_INVOICE,
            expectedSelector: '.sw-order-document-settings-storno-modal__document-number',
        },
        {
            technicalName: DOCUMENT_TYPES.ZUGFERD_CREDIT_NOTE,
            expectedSelector: '.sw-order-document-settings-credit-note-modal__document-number',
        },
        {
            technicalName: DOCUMENT_TYPES.ZUGFERD_EMBEDDED_CREDIT_NOTE,
            expectedSelector: '.sw-order-document-settings-credit-note-modal__document-number',
        },
    ])('should render correct modal type for $technicalName', async ({ technicalName, expectedSelector }) => {
        wrapper = await createWrapper();

        await wrapper.setData({
            currentDocumentType: {
                id: '5',
                technicalName,
                name: 'test',
                translated: { name: 'test' },
            },
            showModal: true,
        });

        await flushPromises();

        expect(wrapper.find(expectedSelector).exists()).toBe(true);
    });

    it.activeFeatureFlags(['DOCUMENT_GENERATION_REWORK'])(
        'renders the resolved document type label in the grid type column',
        async () => {
            wrapper = await createWrapper(defaultProps, 'sw.order.detail.documents');

            await wrapper.setData({
                supportedDocumentTypes: { swag_warranty: { formats: ['pdf'], label: { 'en-GB': 'Warranty' } } },
                documents: getCollection('document', [
                    documentFixture,
                    {
                        ...documentFixture,
                        id: 'document-app',
                        documentType: { id: '2', name: 'App document', technicalName: 'app_provided' },
                        typeName: 'swag_warranty',
                    },
                ]),
            });
            await flushPromises();

            expect(wrapper.find('.sw-data-grid__row--0 .sw-data-grid__cell--typeName').text()).toBe('Invoice');
            expect(wrapper.find('.sw-data-grid__row--1 .sw-data-grid__cell--typeName').text()).toBe('Warranty');
        },
    );

    describe('core use of the deprecated document generation v1 members', () => {
        const legacyInvoiceType = {
            id: '1',
            name: 'Invoice',
            technicalName: DOCUMENT_TYPES.INVOICE,
            translated: { name: 'Invoice' },
        };

        /**
         * Lets the legacy document service run its own guarded methods, with their requests answered by `httpClient`.
         */
        function useLegacyDocumentRequests(httpClient) {
            delete documentService.createDocument;
            delete documentService.getDocument;
            documentService.httpClient = httpClient;
        }

        afterEach(() => {
            Shopware.Component.getOverrideRegistry().delete('sw-order-document-card');
        });

        /**
         * @characterization
         * @deprecated tag:v6.9.0 - Test will be removed with document generation v1.
         */
        it.deprecated('DOCUMENT_GENERATION_REWORK')(
            'applies an override of documentModal and listens to the legacy document service without reporting it',
            async () => {
                Shopware.Feature.silence('V6_9_0_0', () =>
                    Shopware.Component.override('sw-order-document-card', {
                        computed: {
                            documentModal() {
                                this.$super('documentModal');

                                return 'sw-order-document-settings-modal';
                            },
                        },
                    }),
                );
                const setListener = jest.spyOn(DocumentApiService.prototype, 'setListener');

                wrapper = await createWrapper();

                await wrapper.setData({
                    currentDocumentType: {
                        id: '1',
                        name: 'Invoice',
                        technicalName: DOCUMENT_TYPES.INVOICE,
                        translated: { name: 'Invoice' },
                    },
                    showModal: true,
                });
                await flushPromises();

                expect(wrapper.find('.sw-order-document-settings-modal').exists()).toBe(true);
                expect(wrapper.find('.sw-order-document-settings-invoice-modal__document-number').exists()).toBe(false);
                expect(setListener).toHaveBeenCalledTimes(1);
                expect(deprecations).not.toHaveTriggered('sw-order-document-card.');
                expect(deprecations).not.toHaveTriggered('documentService.setListener()');

                setListener.mockRestore();
            },
        );

        /**
         * @characterization
         * @deprecated tag:v6.9.0 - Test will be removed with document generation v1.
         */
        it.deprecated('DOCUMENT_GENERATION_REWORK')(
            'applies an override of onPrepareDocument and offers the legacy document types without reporting them',
            async () => {
                const onPrepareDocument = jest.fn();
                Shopware.Feature.silence('V6_9_0_0', () =>
                    Shopware.Component.override('sw-order-document-card', {
                        methods: {
                            onPrepareDocument() {
                                onPrepareDocument();

                                return this.$super('onPrepareDocument');
                            },
                        },
                    }),
                );
                global.activeAclRoles = ['order.editor', 'document.viewer'];
                Shopware.Store.get('swOrderDetail').editing = false;

                wrapper = await createWrapper(defaultProps, 'sw.order.detail.details', {
                    'sw-order-select-document-type-modal': await wrapTestComponent('sw-order-select-document-type-modal', {
                        sync: true,
                    }),
                });

                await wrapper.find('.sw-order-document-grid-button').trigger('click');
                await flushPromises();
                await wrapper.find('[data-analytics-id="sw-order-select-document-type-modal.select"]').trigger('click');
                await flushPromises();

                expect(onPrepareDocument).toHaveBeenCalledTimes(1);
                expect(wrapper.find('.sw-order-document-settings-modal').exists()).toBe(true);
                expect(deprecations).not.toHaveTriggered('sw-order-document-card.');
                expect(deprecations).not.toHaveTriggered('sw-order-select-document-type-modal');
            },
        );

        /**
         * @characterization
         * @deprecated tag:v6.9.0 - Test will be removed with document generation v1.
         */
        it.deprecated('DOCUMENT_GENERATION_REWORK')(
            'applies an override of onCancelCreation and closes the legacy document modal without reporting it',
            async () => {
                const onCancelCreation = jest.fn();
                Shopware.Feature.silence('V6_9_0_0', () =>
                    Shopware.Component.override('sw-order-document-card', {
                        methods: {
                            onCancelCreation() {
                                onCancelCreation();

                                return this.$super('onCancelCreation');
                            },
                        },
                    }),
                );

                wrapper = await createWrapper();
                await wrapper.setData({ currentDocumentType: legacyInvoiceType, showModal: true });

                await wrapper
                    .find('[data-analytics-id="sw-order-document-settings-modal.cancel-and-close-modal"]')
                    .trigger('click');
                await flushPromises();

                expect(onCancelCreation).toHaveBeenCalledTimes(1);
                expect(wrapper.find('.sw-order-document-settings-modal').exists()).toBe(false);
                expect(deprecations).not.toHaveTriggered('sw-order-document-card.');
            },
        );

        /**
         * @characterization
         * @deprecated tag:v6.9.0 - Test will be removed with document generation v1.
         */
        it.deprecated('DOCUMENT_GENERATION_REWORK')(
            'applies overrides of createDocument and convertStoreEventToVueEvent and creates a legacy document without reporting them',
            async () => {
                const createDocument = jest.fn();
                const convertStoreEventToVueEvent = jest.fn();
                Shopware.Feature.silence('V6_9_0_0', () =>
                    Shopware.Component.override('sw-order-document-card', {
                        methods: {
                            createDocument(...args) {
                                createDocument(...args);

                                return this.$super('createDocument', ...args);
                            },
                            convertStoreEventToVueEvent(event) {
                                convertStoreEventToVueEvent(event);

                                return this.$super('convertStoreEventToVueEvent', event);
                            },
                        },
                    }),
                );
                global.activeAclRoles = ['order.editor'];
                const post = jest.fn().mockResolvedValue({
                    data: { data: [{ documentId: '1234', documentDeepLink: '12341234' }] },
                });

                wrapper = await createWrapper();
                useLegacyDocumentRequests({ post });
                await wrapper.setData({ currentDocumentType: legacyInvoiceType, showModal: true });

                await wrapper.find('.sw-order-document-settings-invoice-modal__document-number input').setValue('1000');
                await wrapper.find('.sw-order-document-settings-modal__create').trigger('click');
                await flushPromises();

                expect(createDocument).toHaveBeenCalledTimes(1);
                expect(post).toHaveBeenCalledWith(
                    '_action/order/document/invoice/create',
                    expect.any(Array),
                    expect.any(Object),
                );
                expect(convertStoreEventToVueEvent).toHaveBeenCalledWith(
                    expect.objectContaining({ action: 'create-document-finished' }),
                );
                expect(wrapper.emitted('document-save')).toHaveLength(1);
                expect(deprecations).not.toHaveTriggered('sw-order-document-card.');
                expect(deprecations).not.toHaveTriggered('documentService.');
            },
        );

        /**
         * @characterization
         * @deprecated tag:v6.9.0 - Test will be removed with document generation v1.
         */
        it.deprecated('DOCUMENT_GENERATION_REWORK')(
            'previews a legacy document without reporting the legacy document service',
            async () => {
                global.activeAclRoles = ['order.editor'];
                URL.createObjectURL = jest.fn().mockReturnValue('blob:legacy-preview');
                const dispatchEvent = jest
                    .spyOn(HTMLAnchorElement.prototype, 'dispatchEvent')
                    .mockImplementation(() => true);
                const get = jest.fn().mockResolvedValue({ data: 'legacy-preview' });

                wrapper = await createWrapper();
                useLegacyDocumentRequests({ get });
                await wrapper.setData({ currentDocumentType: legacyInvoiceType, showModal: true });

                await wrapper.find('.sw-order-document-settings-invoice-modal__document-number input').setValue('1000');
                await wrapper.find('.sw-order-document-settings-modal__preview-button').trigger('click');
                await flushPromises();

                expect(get).toHaveBeenCalledWith(
                    `/_action/order/${orderFixture.id}/${orderFixture.deepLinkCode}/document/invoice/preview`,
                    expect.any(Object),
                );
                expect(dispatchEvent).toHaveBeenCalledTimes(1);
                expect(deprecations).not.toHaveTriggered('documentService.');

                dispatchEvent.mockRestore();
            },
        );

        /**
         * @characterization
         * @deprecated tag:v6.9.0 - Test will be removed with document generation v1.
         */
        it.deprecated('DOCUMENT_GENERATION_REWORK')(
            'applies an override of openDocument and opens and downloads a legacy document without reporting them',
            async () => {
                const openDocument = jest.fn();
                Shopware.Feature.silence('V6_9_0_0', () =>
                    Shopware.Component.override('sw-order-document-card', {
                        methods: {
                            openDocument(...args) {
                                openDocument(...args);

                                return this.$super('openDocument', ...args);
                            },
                        },
                    }),
                );
                global.activeAclRoles = ['document.viewer'];
                URL.createObjectURL = jest.fn().mockReturnValue('blob:legacy-document');
                const dispatchEvent = jest
                    .spyOn(HTMLAnchorElement.prototype, 'dispatchEvent')
                    .mockImplementation(() => true);
                const get = jest.fn().mockResolvedValue({
                    data: 'legacy-document',
                    headers: { 'content-disposition': 'attachment; filename=dummy.pdf' },
                });

                wrapper = await createWrapper();
                useLegacyDocumentRequests({ get });
                await wrapper.setData({ documents: getCollection('document', [documentFixture]) });

                await wrapper.find('.sw-order-document-card__context-button-open-pdf').trigger('click');
                await wrapper.find('.sw-order-document-card__context-button-download-pdf').trigger('click');
                await flushPromises();

                expect(openDocument).toHaveBeenCalledTimes(1);
                expect(get).toHaveBeenCalledTimes(2);
                expect(dispatchEvent).toHaveBeenCalledTimes(2);
                expect(deprecations).not.toHaveTriggered('sw-order-document-card.');
                expect(deprecations).not.toHaveTriggered('documentService.');

                dispatchEvent.mockRestore();
            },
        );

        /**
         * @characterization
         * @deprecated tag:v6.9.0 - Test will be removed with document generation v1.
         */
        it.deprecated('DOCUMENT_GENERATION_REWORK')(
            'reports only the card members when an extension calls createDocument and openDocument itself',
            async () => {
                Shopware.Component.override('sw-order-document-card', {
                    methods: {
                        async onOpenDocument(id, deepLink, fileType) {
                            await this.createDocument(this.order.id, 'invoice', {}, null, null);
                            this.openDocument(id, deepLink, fileType);
                        },
                    },
                });
                global.activeAclRoles = ['document.viewer'];
                URL.createObjectURL = jest.fn().mockReturnValue('blob:legacy-document');
                const dispatchEvent = jest
                    .spyOn(HTMLAnchorElement.prototype, 'dispatchEvent')
                    .mockImplementation(() => true);
                const post = jest.fn().mockResolvedValue({ data: { documentId: 'legacy-document' } });
                const get = jest.fn().mockResolvedValue({ data: 'legacy-document' });

                wrapper = await createWrapper();
                useLegacyDocumentRequests({ post, get });
                await wrapper.setData({ documents: getCollection('document', [documentFixture]) });

                await wrapper.find('.sw-order-document-card__context-button-open-pdf').trigger('click');
                await flushPromises();

                expect(post).toHaveBeenCalledTimes(1);
                expect(get).toHaveBeenCalledTimes(1);
                expect(deprecations).toHaveTriggered('sw-order-document-card.createDocument() is deprecated.');
                expect(deprecations).toHaveTriggered('sw-order-document-card.openDocument() is deprecated.');
                expect(deprecations).not.toHaveTriggered('documentService.');

                dispatchEvent.mockRestore();
            },
        );
    });
});
