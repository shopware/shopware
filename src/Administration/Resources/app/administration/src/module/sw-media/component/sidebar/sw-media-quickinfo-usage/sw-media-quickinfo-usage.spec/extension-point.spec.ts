/**
 * @sw-package discovery
 */
import { mount, RouterLinkStub, type VueWrapper } from '@vue/test-utils';

function createMedia(id: string, overrides: Record<string, unknown> = {}) {
    return {
        id,
        getEntityName: () => 'media',
        productMedia: [],
        productDocumentTranslations: [],
        categories: [],
        productManufacturers: [],
        mailTemplateMedia: [],
        documentBaseConfigs: [],
        avatarUsers: [],
        paymentMethods: [],
        shippingMethods: [],
        cmsBlocks: [],
        cmsSections: [],
        cmsPages: [],
        ...overrides,
    };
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

describe('sw-media-quickinfo-usage extension point', () => {
    let wrapper: VueWrapper | undefined;
    const modules = Shopware.Module.getModuleRegistry();
    const originalManufacturerModule = modules.get('sw-manufacturer');

    beforeEach(() => {
        modules.delete('sw-manufacturer');
        /** @private */
        Shopware.Module.register('sw-manufacturer', {
            type: 'core',
            name: 'manufacturer',
            title: 'Manufacturer',
            icon: 'regular-products',
            routes: { detail: { component: 'sw-manufacturer-detail', path: 'detail/:id' } },
        });
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = undefined;
        Shopware.Store.get('extensionComponentSections').$reset();
        modules.delete('sw-manufacturer');
        if (originalManufacturerModule) {
            modules.set('sw-manufacturer', originalManufacturerModule);
        }
    });

    async function createWrapper(item = createMedia('model')) {
        wrapper = mount(await wrapTestComponent('sw-media-quickinfo-usage', { sync: true }), {
            props: { item },
            global: {
                stubs: {
                    'router-link': RouterLinkStub,
                    'mt-loader': true,
                    'sw-extension-component-section': await wrapTestComponent('sw-extension-component-section', {
                        sync: true,
                    }),
                    'sw-iframe-renderer': {
                        props: ['src', 'locationId'],
                        template: '<div class="sw-iframe-renderer" :data-location-id="locationId" />',
                    },
                },
                provide: {
                    repositoryFactory: { create: () => ({ search: () => Promise.resolve([]) }) },
                },
            },
        });
        await flushPromises();

        return wrapper;
    }

    it('renders the sections apps add below the usage list', async () => {
        addAppSection('sw-media-quickinfo-usage', 'app-usage');

        await createWrapper(
            createMedia('model', {
                productManufacturers: [{ id: 'manufacturer', translated: { name: 'Manufacturer' } }],
            }),
        );

        const list = wrapper!.get('.sw-media-quickinfo-usage__list');
        const section = wrapper!.get('.sw-iframe-renderer');
        expect(section.attributes('data-location-id')).toBe('app-usage');
        expect(list.element.compareDocumentPosition(section.element)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    });

    it('renders the sections apps add when core finds no usage', async () => {
        addAppSection('sw-media-quickinfo-usage', 'app-usage');

        await createWrapper(createMedia('unused-model'));

        expect(wrapper!.find('.sw-media-quickinfo-usage__info-not-used').exists()).toBe(true);
        expect(wrapper!.get('.sw-iframe-renderer').attributes('data-location-id')).toBe('app-usage');
    });

    it('publishes the id of the media it shows', async () => {
        await createWrapper(createMedia('model'));

        expect(publishedData('sw-media-quickinfo-usage__mediaId')).toBe('model');
    });

    it('publishes the id of another media when it is selected', async () => {
        await createWrapper(createMedia('model'));

        await wrapper!.setProps({ item: createMedia('other-model') });
        await flushPromises();

        expect(publishedData('sw-media-quickinfo-usage__mediaId')).toBe('other-model');
    });
});
