/**
 * @sw-package discovery
 */
import { mount, RouterLinkStub, type VueWrapper } from '@vue/test-utils';

function createMedia(id: string, overrides: Record<string, unknown> = {}) {
    return {
        id,
        fileName: `${id}.glb`,
        getEntityName: () => 'media',
        avatarUsers: [],
        categories: [],
        productMedia: [],
        productManufacturers: [],
        mailTemplateMedia: [],
        documentBaseConfigs: [],
        paymentMethods: [],
        shippingMethods: [],
        cmsBlocks: [],
        cmsSections: [],
        cmsPages: [],
        ...overrides,
    };
}

function createFolder(id: string) {
    return { id, name: id, getEntityName: () => 'media_folder' };
}

function publishedData(id: string) {
    return Shopware.ExtensionAPI.getPublishedDataSets().find((dataSet) => dataSet.id === id)?.data;
}

function addAppSection(positionId: string, locationId: string) {
    Shopware.Store.get('extensionComponentSections').addSection({
        component: 'div',
        positionId,
        src: 'http://app.test/index.html',
        props: { locationId },
        extensionName: 'TestApp',
    });
}

describe('sw-media-modal-delete extension point', () => {
    let wrapper: VueWrapper | undefined;

    afterEach(() => {
        wrapper?.unmount();
        wrapper = undefined;
        Shopware.Store.get('extensionComponentSections').$reset();
    });

    async function createWrapper(itemsToDelete: unknown[]) {
        wrapper = mount(await wrapTestComponent('sw-media-modal-delete', { sync: true }), {
            props: { itemsToDelete },
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'sw-extension-component-section': await wrapTestComponent('sw-extension-component-section', {
                        sync: true,
                    }),
                    'sw-iframe-renderer': {
                        props: ['src', 'locationId'],
                        template: '<div class="sw-iframe-renderer" :data-location-id="locationId" />',
                    },
                    'sw-media-media-item': true,
                    'sw-media-quickinfo-usage': await wrapTestComponent('sw-media-quickinfo-usage', { sync: true }),
                    'router-link': RouterLinkStub,
                    'sw-loader': true,
                },
                provide: {
                    repositoryFactory: { create: () => ({ search: () => Promise.resolve([]) }) },
                },
            },
        });
        await flushPromises();

        return wrapper;
    }

    function renderedLocations() {
        return wrapper!.findAll('.sw-iframe-renderer').map((frame) => frame.attributes('data-location-id'));
    }

    it.each([
        ['media', () => [createMedia('model')]],
        ['folder', () => [createFolder('folder')]],
        ['mixed', () => [createMedia('model'), createFolder('folder')]],
    ])('renders the sections apps add to the dialog for a %s selection', async (_selection, items) => {
        addAppSection('sw-media-modal-delete-usage', 'app-delete-usage');

        await createWrapper(items());

        expect(renderedLocations()).toEqual(['app-delete-usage']);
    });

    it('publishes the ids of the selected media, without media inside selected folders', async () => {
        await createWrapper([
            createMedia('first-model'),
            createFolder('folder'),
            createMedia('second-model'),
        ]);

        expect(publishedData('sw-media-modal-delete__mediaIds')).toEqual([
            'first-model',
            'second-model',
        ]);
    });

    it('renders an app once when the dialog shows where the selected media is used', async () => {
        addAppSection('sw-media-modal-delete-usage', 'app-delete-usage');
        addAppSection('sw-media-quickinfo-usage', 'app-usage');

        await createWrapper([createMedia('manual', { productDocumentTranslations: [{ productDocumentId: 'document' }] })]);

        expect(wrapper!.find('.sw-media-quickinfo-usage').exists()).toBe(true);
        expect(renderedLocations()).toEqual(['app-delete-usage']);
    });

    it('leaves the media id of the "Used in" list to the media sidebar', async () => {
        await createWrapper([createMedia('manual', { productDocumentTranslations: [{ productDocumentId: 'document' }] })]);

        expect(wrapper!.find('.sw-media-quickinfo-usage').exists()).toBe(true);
        expect(publishedData('sw-media-quickinfo-usage__mediaId')).toBeUndefined();
    });
});
