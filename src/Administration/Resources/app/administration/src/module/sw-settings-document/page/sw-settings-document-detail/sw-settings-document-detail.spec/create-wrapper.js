/**
 * @sw-package after-sales
 */
import { mount } from '@vue/test-utils';

/** @private */
export const documentBaseConfigRepositoryMock = {
    create: () => {
        return {};
    },
    get: (id) => {
        const salesChannels = new Shopware.Data.EntityCollection('source', 'entity', Shopware.Context.api);

        if (id === 'documentConfigWithSalesChannels') {
            salesChannels.push({
                id: 'associationId1',
                salesChannelId: 'salesChannelId1',
            });

            return Promise.resolve({
                id: id,
                documentTypeId: 'documentTypeId1',
                salesChannels: salesChannels,
            });
        }

        if (id === 'documentConfigWithDocumentType') {
            return Promise.resolve({
                id: id,
                documentTypeId: 'documentTypeId1',
                salesChannels: salesChannels,
                documentType: { id: 'documentTypeId1' },
            });
        }

        if (id === 'documentConfigWithDocumentTypeAndSalesChannels') {
            salesChannels.push({
                id: 'associationId1',
                salesChannelId: 'salesChannelId1',
            });

            return Promise.resolve({
                id: id,
                documentTypeId: 'documentTypeId1',
                salesChannels: salesChannels,
                documentType: { id: 'documentTypeId1' },
            });
        }

        if (id === 'documentConfigWithDocumentFileTypes') {
            return Promise.resolve({
                id: id,
                documentTypeId: 'documentTypeId',
                config: {
                    fileTypes: ['pdf', 'html'],
                },
            });
        }

        if (id === 'documentConfigWithoutDocumentFileTypesArray') {
            return Promise.resolve({
                id: id,
                documentTypeId: 'documentTypeId',
                config: {},
            });
        }

        if (id.startsWith('documentConfigOfType-')) {
            return Promise.resolve({
                id: id,
                documentTypeId: 'documentTypeId1',
                salesChannels: salesChannels,
                documentType: { id: 'documentTypeId1', technicalName: id.replace('documentConfigOfType-', '') },
            });
        }

        if (id === 'documentConfigWithFormats') {
            return Promise.resolve({
                id: id,
                documentTypeId: 'documentTypeId1',
                config: {},
                documentType: { id: 'documentTypeId1', technicalName: 'invoice' },
                filenameInfixes: null,
            });
        }

        return Promise.resolve({
            id: id,
            documentTypeId: 'documentTypeId',
            config: {
                fileTypes: ['pdf'],
            },
        });
    },

    save: jest.fn(),
};

const salesChannelRepositoryMock = {
    search: () => {
        return [
            { id: 'salesChannelId1', name: 'salesChannel1' },
            { id: 'salesChannelId2', name: 'salesChannel2' },
        ];
    },
};

/** @private */
export const documentBaseConfigSalesChannelsRepositoryMock = {
    counter: 1,
    create: () => {
        const association = {
            id: `configSalesChannelId${documentBaseConfigSalesChannelsRepositoryMock.counter}`,
        };

        documentBaseConfigSalesChannelsRepositoryMock.counter += 1;

        return association;
    },
    search: () => {
        return Promise.resolve([]);
    },
};

/** @private */
export const documentV2ServiceMock = {
    getFileFormatSnippet: jest.fn((format) => `sw-order.components.createDocumentModal.fileFormats.${format}`),
    getAvailableDocumentTypes: jest.fn(() =>
        Promise.resolve({
            invoice: {
                formats: [
                    'html',
                    'pdf',
                    'zugferd_xml',
                    'zugferd_embedded_pdf',
                ],
            },
        }),
    ),
};

const repositoryMockFactory = (entity) => {
    if (entity === 'sales_channel') {
        return salesChannelRepositoryMock;
    }

    if (entity === 'document_base_config') {
        return documentBaseConfigRepositoryMock;
    }

    if (entity === 'document_base_config_sales_channel') {
        return documentBaseConfigSalesChannelsRepositoryMock;
    }

    return false;
};

/** @private */
export const createWrapper = async (
    customOptions,
    privileges = [],
    isDocumentGenerationReworkActive = false,
    extra = {},
) => {
    return mount(
        await wrapTestComponent('sw-settings-document-detail', {
            sync: true,
        }),
        {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'sw-page': {
                        template: `
                    <div class="sw-page">
                        <slot name="search-bar"></slot>
                        <slot name="smart-bar-back"></slot>
                        <slot name="smart-bar-header"></slot>
                        <slot name="smart-bar-actions"></slot>
                        <slot name="side-content"></slot>
                        <slot name="content"></slot>
                        <slot name="sidebar"></slot>
                        <slot></slot>
                    </div>
                `,
                    },
                    'sw-form-field-renderer': await wrapTestComponent('sw-form-field-renderer'),
                    ...extra.stubs,
                },
                mocks: extra.mocks,
                provide: {
                    repositoryFactory: {
                        create: (entity) => repositoryMockFactory(entity),
                    },
                    feature: {
                        isActive: (flag) => flag === 'DOCUMENT_GENERATION_REWORK' && isDocumentGenerationReworkActive,
                    },
                    acl: {
                        can: (key) => (key ? privileges.includes(key) : true),
                    },
                    customFieldDataProviderService: {
                        getCustomFieldSets: () => Promise.resolve([]),
                    },
                    documentV2Service: documentV2ServiceMock,
                },
            },
            ...customOptions,
        },
    );
};
