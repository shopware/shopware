/**
 * @sw-package discovery
 */
import { flushPromises, mount } from '@vue/test-utils';
import 'src/module/sw-media/mixin/media-grid-listener.mixin';

let createdMedia = null;

class Repository {
    constructor(entityName, amounts, total) {
        this.#entityName = entityName;
        this.#amounts = amounts;
        this.#total = total;
    }

    #entityName = '';

    #amounts = [];

    #total;

    invocation = 0;

    lastUsedCriteria;

    get() {
        return Promise.resolve(createdMedia);
    }

    search(criteria) {
        const desiredAmount = this.#amounts[this.invocation];

        this.invocation += 1;
        this.lastUsedCriteria = criteria;

        const data = [];

        if (desiredAmount === null) {
            return Promise.reject();
        }

        for (let i = 0; i < desiredAmount; i += 1) {
            data.push({
                id: `${this.#entityName}-${this.invocation}-${i}`,
                getEntityName: () => this.#entityName,
            });
        }

        if (this.#total !== undefined) {
            data.total = this.#total;
        }

        return Promise.resolve(data);
    }
}

let lastMediaRepository;

async function createWrapper({ mediaAmount = [5], folderAmount = [5], limit = 5, mediaTotal, folderTotal } = {}) {
    const mediaRepositoryMock = new Repository('media', mediaAmount, mediaTotal);
    lastMediaRepository = mediaRepositoryMock;
    const folderRepositoryMock = new Repository('media_folder', folderAmount, folderTotal);

    const props = { selection: [] };
    if (limit !== null) {
        props.limit = limit;
    }

    return mount(await wrapTestComponent('sw-media-library', { sync: true }), {
        props,
        global: {
            renderStubDefaultSlot: true,
            stubs: {
                'sw-media-display-options': true,
                'sw-media-entity-mapper': true,
                'sw-media-grid': true,
                'sw-empty-state': true,
                'sw-skeleton': true,
                'sw-media-folder-item': true,
                'router-link': true,
                'sw-extension-teaser-popover': true,
            },

            provide: {
                repositoryFactory: {
                    create: (repositoryName) => {
                        switch (repositoryName) {
                            case 'media':
                                return mediaRepositoryMock;
                            case 'media_folder':
                                return folderRepositoryMock;
                            case 'media_folder_configuration':
                                return {};
                            default:
                                throw new Error(`No Repository found for ${repositoryName}`);
                        }
                    },
                },
                mediaService: {},
                searchRankingService: {
                    isValidTerm: (term) => {
                        return term && term.trim().length >= 1;
                    },
                },
            },
        },
    });
}

const allUsageReads = [
    'tag:read',
    'product_media:read',
    'product:read',
    'product_document:read',
    'product_document_translation:read',
    'category:read',
    'landing_page:read',
    'product_manufacturer:read',
    'mail_template_media:read',
    'mail_template:read',
    'document_base_config:read',
    'user:read',
    'payment_method:read',
    'shipping_method:read',
    'cms_page:read',
    'cms_section:read',
    'cms_block:read',
    'cms_slot:read',
];

describe('src/module/sw-media/component/sw-media-library/index', () => {
    beforeEach(() => {
        global.activeAclRoles = [...allUsageReads];
    });

    it('should load a further page of folders and media via "Load more"', async () => {
        const wrapper = await createWrapper({
            folderAmount: [5, 5, 3],
            mediaAmount: [5, 5, 3],
            folderTotal: 13,
            mediaTotal: 13,
        });
        await flushPromises();

        // First page is loaded, more than one further page remains
        expect(wrapper.vm.subFolders).toHaveLength(5);
        expect(wrapper.vm.items).toHaveLength(5);
        expect(wrapper.vm.itemLoaderDone).toBe(false);
        expect(wrapper.vm.folderLoaderDone).toBe(false);

        // "Load more" cannot finish everything, so both buttons are offered
        expect(wrapper.get('.sw-media-library__load-more-button').exists()).toBe(true);
        expect(wrapper.get('.sw-media-library__load-all-button').exists()).toBe(true);

        // Load one more page of folders and media
        wrapper.vm.loadNextItems();
        await flushPromises();

        expect(wrapper.vm.subFolders).toHaveLength(10);
        expect(wrapper.vm.items).toHaveLength(10);

        // Now only one page remains, so "Load more" is hidden and only "Load all" stays
        expect(wrapper.find('.sw-media-library__load-more-button').exists()).toBe(false);
        expect(wrapper.get('.sw-media-library__load-all-button').exists()).toBe(true);
    });

    it('should load every remaining element via "Load all"', async () => {
        const wrapper = await createWrapper({
            folderAmount: [5, 5, 3],
            mediaAmount: [5, 5, 3],
            folderTotal: 13,
            mediaTotal: 13,
        });
        await flushPromises();

        const loadAllButton = wrapper.get('.sw-media-library__load-all-button');
        expect(loadAllButton.exists()).toBe(true);

        // Load everything in one go
        await wrapper.vm.loadAll();
        await flushPromises();

        expect(wrapper.vm.subFolders).toHaveLength(13);
        expect(wrapper.vm.items).toHaveLength(13);
        expect(wrapper.vm.itemLoaderDone).toBe(true);
        expect(wrapper.vm.folderLoaderDone).toBe(true);

        // Both buttons disappear once everything is loaded
        expect(wrapper.find('.sw-media-library__load-all-button').exists()).toBe(false);
        expect(wrapper.find('.sw-media-library__load-more-button').exists()).toBe(false);
    });

    it('should only show "Load all" when a single "Load more" would already load everything', async () => {
        const wrapper = await createWrapper({
            folderAmount: [5, 3],
            mediaAmount: [5, 3],
            folderTotal: 8,
            mediaTotal: 8,
        });
        await flushPromises();

        // One more page per loader would finish everything
        expect(wrapper.vm.loadMoreLoadsEverything).toBe(true);
        expect(wrapper.vm.showLoadMoreButton).toBe(false);
        expect(wrapper.vm.showLoadAllButton).toBe(true);

        expect(wrapper.find('.sw-media-library__load-more-button').exists()).toBe(false);
        expect(wrapper.get('.sw-media-library__load-all-button').exists()).toBe(true);
    });

    it('should show no load buttons when everything fits on the first page', async () => {
        const wrapper = await createWrapper({
            folderAmount: [3],
            mediaAmount: [2],
            folderTotal: 3,
            mediaTotal: 2,
        });
        await flushPromises();

        expect(wrapper.vm.allLoaded).toBe(true);
        expect(wrapper.find('.sw-media-library__load-more-button').exists()).toBe(false);
        expect(wrapper.find('.sw-media-library__load-all-button').exists()).toBe(false);
    });

    it('should limit association loading to 25', async () => {
        const wrapper = await createWrapper();

        await wrapper.vm.nextMedia();

        const usedCriteria = wrapper.vm.mediaRepository.lastUsedCriteria;

        expect(wrapper.vm.mediaRepository.invocation).toBe(2);

        [
            'tags',
            'productMedia.product',
            'categories',
            'productManufacturers.products',
            'mailTemplateMedia.mailTemplate',
            'documentBaseConfigs',
            'avatarUsers',
            'paymentMethods',
            'shippingMethods',
            'cmsBlocks.section.page',
            'cmsSections.page',
            'cmsPages',
        ].forEach((association) => {
            const associationParts = association.split('.');

            let path = null;
            associationParts.forEach((currentPart) => {
                path = path ? `${path}.${currentPart}` : currentPart;

                expect(usedCriteria.getAssociation(path).getLimit()).toBe(25);
            });
        });
    });

    it('includes document translations in media list requests', async () => {
        const search = jest.spyOn(Repository.prototype, 'search');
        let wrapper;
        try {
            wrapper = await createWrapper();
            await flushPromises();
            const request = search.mock.calls.find(
                ([usedCriteria]) => usedCriteria.parse().associations?.productDocumentTranslations,
            );
            const [criteria, context] = request ?? [];
            expect(criteria).toBeDefined();
            expect(context?.inheritance).not.toBe(true);
            const associations = criteria.parse().associations;
            expect(associations).not.toHaveProperty('productDocumentTranslations.limit');
            expect(associations.productDocumentTranslations).not.toHaveProperty('associations');
            expect(associations.productMedia.limit).toBe(25);
        } finally {
            wrapper?.unmount();
            search.mockRestore();
        }
    });

    it('should show the load more button if the folder request fails', async () => {
        const wrapper = await createWrapper({
            folderAmount: [null, 3],
            mediaAmount: [3, undefined],
        });
        await flushPromises();

        // Check that it starts with the correct amounts
        expect(wrapper.vm.subFolders).toHaveLength(0);
        expect(wrapper.vm.items).toHaveLength(3);
        expect(wrapper.vm.selectableItems).toHaveLength(3);

        // Check that additional media and folders can be loaded
        expect(wrapper.vm.itemLoaderDone).toBe(true);
        expect(wrapper.vm.folderLoaderDone).toBe(false);

        // Initiate another load
        let loadMoreButton = wrapper.get('.sw-media-library__load-more-button');
        expect(loadMoreButton.exists()).toBe(true);
        wrapper.vm.loadNextItems();
        await flushPromises();

        // Check that appropriate amounts were loaded
        expect(wrapper.vm.subFolders).toHaveLength(3);
        expect(wrapper.vm.items).toHaveLength(3);
        expect(wrapper.vm.selectableItems).toHaveLength(6);

        // Check that additional folders can be loaded, but not media
        expect(wrapper.vm.itemLoaderDone).toBe(true);
        expect(wrapper.vm.folderLoaderDone).toBe(true);

        loadMoreButton = wrapper.find('.sw-media-library__load-more-button');
        expect(loadMoreButton.exists()).toBe(false);
    });

    it('should show the load more button if the media request fails', async () => {
        const wrapper = await createWrapper({
            folderAmount: [3, undefined],
            mediaAmount: [null, 3],
        });
        await flushPromises();

        // Check that it starts with the correct amounts
        expect(wrapper.vm.subFolders).toHaveLength(3);
        expect(wrapper.vm.items).toHaveLength(0);
        expect(wrapper.vm.selectableItems).toHaveLength(3);

        // Check that additional media and folders can be loaded
        expect(wrapper.vm.itemLoaderDone).toBe(false);
        expect(wrapper.vm.folderLoaderDone).toBe(true);

        // Initiate another load
        let loadMoreButton = wrapper.get('.sw-media-library__load-more-button');
        expect(loadMoreButton.exists()).toBe(true);
        wrapper.vm.loadNextItems();
        await flushPromises();

        // Check that appropriate amounts were loaded
        expect(wrapper.vm.subFolders).toHaveLength(3);
        expect(wrapper.vm.items).toHaveLength(3);
        expect(wrapper.vm.selectableItems).toHaveLength(6);

        // Check that additional folders can be loaded, but not media
        expect(wrapper.vm.itemLoaderDone).toBe(true);
        expect(wrapper.vm.folderLoaderDone).toBe(true);

        loadMoreButton = wrapper.find('.sw-media-library__load-more-button');
        expect(loadMoreButton.exists()).toBe(false);
    });

    // @deprecated tag:v6.8.0 - The test will be removed with the legacy media-library sort criterion.
    it.deprecated('v6.8.0.0')('should have a computed property for nextMediaCriteria', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.vm.nextMediaCriteria.parse()).toEqual({
            page: 1,
            limit: 5,
            term: '',
            filter: [{ type: 'equals', field: 'mediaFolderId', value: null }],
            sort: [{ field: 'fileName', order: 'asc', naturalSorting: false }],
            associations: {
                tags: { limit: 25, 'total-count-mode': 1 },
                productMedia: {
                    limit: 25,
                    associations: expect.any(Object),
                    'total-count-mode': 1,
                },
                productDocumentTranslations: {
                    'total-count-mode': 1,
                },
                categories: { limit: 25, 'total-count-mode': 1 },
                productManufacturers: {
                    limit: 25,
                    associations: expect.any(Object),
                    'total-count-mode': 1,
                },
                mailTemplateMedia: {
                    limit: 25,
                    associations: expect.any(Object),
                    'total-count-mode': 1,
                },
                documentBaseConfigs: { limit: 25, 'total-count-mode': 1 },
                avatarUsers: { limit: 25, 'total-count-mode': 1 },
                paymentMethods: { limit: 25, 'total-count-mode': 1 },
                shippingMethods: { limit: 25, 'total-count-mode': 1 },
                cmsBlocks: {
                    limit: 25,
                    associations: expect.any(Object),
                    'total-count-mode': 1,
                },
                cmsSections: {
                    limit: 25,
                    associations: expect.any(Object),
                    'total-count-mode': 1,
                },
                cmsPages: { limit: 25, 'total-count-mode': 1 },
            },
            'total-count-mode': 1,
        });
    });

    it.activeFeatureFlags(['v6.8.0.0'])('should use created at descending for nextMediaCriteria', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.vm.nextMediaCriteria.parse()).toEqual({
            page: 1,
            limit: 5,
            term: '',
            filter: [{ type: 'equals', field: 'mediaFolderId', value: null }],
            sort: [{ field: 'createdAt', order: 'desc', naturalSorting: false }],
            associations: {
                tags: { limit: 25, 'total-count-mode': 1 },
                productMedia: {
                    limit: 25,
                    associations: expect.any(Object),
                    'total-count-mode': 1,
                },
                productDocumentTranslations: {
                    'total-count-mode': 1,
                },
                categories: { limit: 25, 'total-count-mode': 1 },
                productManufacturers: {
                    limit: 25,
                    associations: expect.any(Object),
                    'total-count-mode': 1,
                },
                mailTemplateMedia: {
                    limit: 25,
                    associations: expect.any(Object),
                    'total-count-mode': 1,
                },
                documentBaseConfigs: { limit: 25, 'total-count-mode': 1 },
                avatarUsers: { limit: 25, 'total-count-mode': 1 },
                paymentMethods: { limit: 25, 'total-count-mode': 1 },
                shippingMethods: { limit: 25, 'total-count-mode': 1 },
                cmsBlocks: {
                    limit: 25,
                    associations: expect.any(Object),
                    'total-count-mode': 1,
                },
                cmsSections: {
                    limit: 25,
                    associations: expect.any(Object),
                    'total-count-mode': 1,
                },
                cmsPages: { limit: 25, 'total-count-mode': 1 },
            },
            'total-count-mode': 1,
        });
    });

    it('should have a computed property for nextFoldersCriteria', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.vm.nextFoldersCriteria.parse()).toEqual({
            page: 1,
            limit: 5,
            term: '',
            filter: [{ type: 'equals', field: 'parentId', value: null }],
            sort: [{ field: 'name', order: 'asc', naturalSorting: false }],
            'total-count-mode': 1,
        });
    });

    it.activeFeatureFlags(['v6.8.0.0'])(
        'should sort folders by name ascending when media defaults to created at descending',
        async () => {
            const wrapper = await createWrapper();

            expect(wrapper.vm.nextFoldersCriteria.parse().sort).toEqual([
                { field: 'name', order: 'asc', naturalSorting: false },
            ]);
        },
    );

    it('should default the limit to 100 for folders and media', async () => {
        const wrapper = await createWrapper({ limit: null });

        expect(wrapper.vm.limit).toBe(100);
        expect(wrapper.vm.nextFoldersCriteria.limit).toBe(100);
        expect(wrapper.vm.nextMediaCriteria.limit).toBe(100);
    });

    it('should return filters from filter registry', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.vm.assetFilter).toEqual(expect.any(Function));
    });

    /**
     * Reverting a media title or alt text change sent no update until the page was reloaded.
     * @regression
     * @see https://github.com/shopware/shopware/issues/10507
     */
    it('should refresh media item in items and selectedItems arrays', async () => {
        const wrapper = await createWrapper();

        const mockMediaItems = [
            {
                id: 'test-media-id-foo',
                getEntityName: () => 'media',
                title: 'Foo Title',
            },
            {
                id: 'test-media-id-bar',
                getEntityName: () => 'media',
                title: 'Bar Title',
            },
        ];

        wrapper.vm.items.push(...mockMediaItems);
        wrapper.vm.selectedItems.push(...mockMediaItems);

        const refreshMediaItem = {
            id: 'test-media-id-foo',
            getEntityName: () => 'media',
            title: 'New Title',
        };

        wrapper.vm.mediaRepository.get = jest.fn().mockResolvedValue(refreshMediaItem);

        await wrapper.vm.refreshItem(refreshMediaItem.id);

        expect(wrapper.vm.mediaRepository.get).toHaveBeenCalledWith(refreshMediaItem.id, expect.any(Object));
        expect(wrapper.vm.items).toContainEqual(refreshMediaItem);
        expect(wrapper.vm.selectedItems).toContainEqual(refreshMediaItem);
    });

    it('should handle refreshItem when media item not found in arrays', async () => {
        const wrapper = await createWrapper();

        const mockMediaItems = [
            {
                id: 'test-media-id-foo',
                getEntityName: () => 'media',
                title: 'Foo Title',
            },
            {
                id: 'test-media-id-bar',
                getEntityName: () => 'media',
                title: 'Bar Title',
            },
        ];

        wrapper.vm.items.push(...mockMediaItems);
        wrapper.vm.selectedItems.push(...mockMediaItems);

        const refreshMediaItem = {
            id: 'test-media-id-new',
            getEntityName: () => 'media',
            title: 'New Title',
        };

        wrapper.vm.mediaRepository.get = jest.fn().mockResolvedValue(refreshMediaItem);

        await wrapper.vm.refreshItem(refreshMediaItem.id);

        expect(wrapper.vm.mediaRepository.get).toHaveBeenCalledWith(refreshMediaItem.id, expect.any(Object));
        expect(wrapper.vm.items).not.toContainEqual(refreshMediaItem);
        expect(wrapper.vm.selectedItems).not.toContainEqual(refreshMediaItem);
    });

    /**
     * The WebVTT copy of a linked SubRip file is created outside of the library and shown right away.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4785462512
     */
    it('should list and select media that was created in the folder that is shown', async () => {
        createdMedia = { id: 'created-media', getEntityName: () => 'media', mediaFolderId: null };

        const wrapper = await createWrapper();
        await flushPromises();

        const listedCount = wrapper.findAll('sw-media-entity-mapper-stub').length;

        Shopware.Utils.EventBus.emit('sw-media-library-item-created', 'created-media');
        await flushPromises();

        expect(wrapper.findAll('sw-media-entity-mapper-stub')).toHaveLength(listedCount + 1);
        expect(wrapper.emitted('update:selection').at(-1)).toEqual([[createdMedia]]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4785462512
     */
    it('should select created media of another folder without listing it', async () => {
        createdMedia = { id: 'created-media', getEntityName: () => 'media', mediaFolderId: 'other-folder' };

        const wrapper = await createWrapper();
        await flushPromises();

        const listedCount = wrapper.findAll('sw-media-entity-mapper-stub').length;

        Shopware.Utils.EventBus.emit('sw-media-library-item-created', 'created-media');
        await flushPromises();

        expect(wrapper.findAll('sw-media-entity-mapper-stub')).toHaveLength(listedCount);
        expect(wrapper.emitted('update:selection').at(-1)).toEqual([[createdMedia]]);
    });

    it('should show Add folder button when canCreateFolder is true', async () => {
        const wrapper = await createWrapper();

        let addFolderButton = wrapper.find('.sw-media-index__create-folder-action');
        expect(addFolderButton.exists()).toBe(false);

        await wrapper.setProps({ allowCreateFolder: true });

        addFolderButton = wrapper.find('.sw-media-index__create-folder-action');
        expect(addFolderButton.exists()).toBe(true);
    });

    /** @characterization */
    it('only loads the usage associations the user may read', async () => {
        global.activeAclRoles = [
            'product_media:read',
            'product:read',
            'product_document:read',
            'product_document_translation:read',
            'user:read',
        ];
        await createWrapper();
        await flushPromises();

        expect(Object.keys(lastMediaRepository.lastUsedCriteria.parse().associations)).toEqual([
            'productMedia',
            'avatarUsers',
            'productDocumentTranslations',
        ]);
    });

    /** @characterization */
    it('loads no usage associations without reads on other areas', async () => {
        global.activeAclRoles = [];
        await createWrapper();
        await flushPromises();

        expect(lastMediaRepository.lastUsedCriteria.parse().associations).toBeUndefined();
    });
});
