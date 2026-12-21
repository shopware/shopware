/**
 * @sw-package discovery
 */
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, type ComponentPublicInstance } from 'vue';

type EntityName = 'media' | 'media_folder';

interface SearchCriteria {
    page: number;
    term: string | null;
    filters: { value: string | null }[];
}

interface PendingSearch {
    entityName: EntityName;
    folderId: string | null;
    term: string | null;
    page: number;
    resolve: (result: unknown[]) => void;
}

const THEME_FOLDER_ID = 'theme-folder-id';
const OTHER_FOLDER_ID = 'other-folder-id';
const SEARCH_DEBOUNCE_MS = 400;

// The component is plain JavaScript, so TypeScript cannot derive its props.
type Wrapper = VueWrapper<ComponentPublicInstance<{ initialFolderId: string | null }>>;

const searchStub = defineComponent({
    inheritAttrs: false,
    emits: ['update:modelValue'],
    template: '<div></div>',
});

let pendingSearches: PendingSearch[] = [];

function createRepository(entityName: EntityName) {
    return {
        search: (criteria: SearchCriteria) => {
            return new Promise((resolve) => {
                pendingSearches.push({
                    entityName,
                    // A term search is not limited to a folder.
                    folderId: criteria.filters[0]?.value ?? null,
                    term: criteria.term,
                    page: criteria.page,
                    resolve,
                });
            });
        },
    };
}

function searchResult(names: string[], total = names.length) {
    return Object.assign(
        names.map((name) => ({ id: name, name })),
        { total },
    );
}

async function resolvePendingSearch(matches: (search: PendingSearch) => boolean, description: string, result: unknown[]) {
    const index = pendingSearches.findIndex(matches);
    if (index === -1) {
        throw new Error(`No pending ${description}`);
    }
    const [search] = pendingSearches.splice(index, 1);

    search.resolve(result);
    await flushPromises();
}

async function respond(entityName: EntityName, folderId: string | null, result: unknown[], page = 1) {
    await resolvePendingSearch(
        (search) => {
            return (
                search.entityName === entityName &&
                search.folderId === folderId &&
                search.term === null &&
                search.page === page
            );
        },
        `${entityName} search for folder "${folderId}" on page ${page}`,
        result,
    );
}

async function respondToTermSearch(term: string, result: unknown[], page = 1) {
    await resolvePendingSearch(
        (search) => search.entityName === 'media' && search.term === term && search.page === page,
        `media search for term "${term}" on page ${page}`,
        result,
    );
}

async function searchFor(wrapper: Wrapper, term: string) {
    wrapper.findComponent(searchStub).vm.$emit('update:modelValue', term);
    await flushPromises();
    jest.advanceTimersByTime(SEARCH_DEBOUNCE_MS);
}

async function createWrapper(initialFolderId: string | null = null): Promise<Wrapper> {
    return mount(await wrapTestComponent('sw-sidebar-media-item', { sync: true }), {
        props: { initialFolderId },
        global: {
            provide: {
                repositoryFactory: { create: createRepository },
            },
            directives: { draggable: {} },
            stubs: {
                'sw-sidebar-item': { template: '<div><slot /></div>' },
                'sw-media-breadcrumbs': true,
                'sw-media-folder-item': {
                    props: ['item'],
                    template: '<div class="sw-media-folder-item">{{ item.name }}</div>',
                },
                'sw-media-media-item': {
                    props: ['item'],
                    template: '<div class="sw-media-media-item">{{ item.name }}</div>',
                },
                'mt-search': searchStub,
                'mt-loader': true,
                'mt-button': { template: '<button @click="$emit(\'click\')"><slot /></button>' },
            },
        },
    }) as unknown as Wrapper;
}

function folderNames(wrapper: Wrapper) {
    return wrapper.findAll('.sw-media-folder-item').map((folder) => folder.text());
}

function mediaNames(wrapper: Wrapper) {
    return wrapper.findAll('.sw-media-media-item').map((media) => media.text());
}

describe('components/media/sw-sidebar-media-item', () => {
    beforeEach(() => {
        pendingSearches = [];
        jest.useFakeTimers();
    });

    afterEach(() => {
        jest.useRealTimers();
    });

    /** @characterization */
    it('should append the next page when more media are requested', async () => {
        const wrapper = await createWrapper(THEME_FOLDER_ID);
        await respond('media', THEME_FOLDER_ID, searchResult(['favicon.png'], 2));

        await wrapper.find('.sw-sidebar-media-item__load-more-button').trigger('click');
        await respond('media', THEME_FOLDER_ID, searchResult(['logo.png'], 2), 2);

        expect(mediaNames(wrapper)).toEqual(['favicon.png', 'logo.png']);
    });

    /**
     * A response that arrived after a newer request replaced the content of the current folder or search.
     * Reported for the root folders, which showed up inside the folder the parent provides after creation.
     * @regression
     * @see https://github.com/shopware/shopware/issues/24199
     */
    describe('responses arriving out of order', () => {
        /** @regression */
        it('should keep the sub folders of the current folder when the root folders arrive later', async () => {
            const wrapper = await createWrapper();
            await wrapper.setProps({ initialFolderId: THEME_FOLDER_ID });

            await respond('media_folder', THEME_FOLDER_ID, searchResult(['Icons']));
            await respond('media_folder', null, searchResult(['Product Media', 'Theme Media']));

            expect(folderNames(wrapper)).toEqual(['Icons']);
        });

        /** @regression */
        it('should keep the media of the current folder when the root media arrive later', async () => {
            const wrapper = await createWrapper();
            await wrapper.setProps({ initialFolderId: THEME_FOLDER_ID });

            await respond('media', THEME_FOLDER_ID, searchResult(['favicon.png']));
            await respond('media', null, searchResult(['root.png']));

            expect(mediaNames(wrapper)).toEqual(['favicon.png']);
        });

        /** @regression */
        it('should show the loader until the media of the current folder are loaded', async () => {
            const wrapper = await createWrapper();
            await wrapper.setProps({ initialFolderId: THEME_FOLDER_ID });

            await respond('media', null, searchResult(['root.png']));

            expect(wrapper.find('mt-loader-stub').exists()).toBe(true);
            expect(mediaNames(wrapper)).toEqual([]);

            await respond('media', THEME_FOLDER_ID, searchResult(['favicon.png']));

            expect(wrapper.find('mt-loader-stub').exists()).toBe(false);
            expect(mediaNames(wrapper)).toEqual(['favicon.png']);
        });

        /** @regression */
        it('should not append the next page of a folder that was left in the meantime', async () => {
            const wrapper = await createWrapper(THEME_FOLDER_ID);
            await respond('media', THEME_FOLDER_ID, searchResult(['favicon.png'], 2));

            await wrapper.find('.sw-sidebar-media-item__load-more-button').trigger('click');
            await wrapper.setProps({ initialFolderId: OTHER_FOLDER_ID });
            await respond('media', OTHER_FOLDER_ID, searchResult(['other.png']));
            await respond('media', THEME_FOLDER_ID, searchResult(['logo.png'], 2), 2);

            expect(mediaNames(wrapper)).toEqual(['other.png']);
        });

        /** @regression */
        it('should keep the media of the current search term when an earlier search responds later', async () => {
            const wrapper = await createWrapper(THEME_FOLDER_ID);
            await respond('media', THEME_FOLDER_ID, searchResult(['favicon.png']));

            await searchFor(wrapper, 'fav');
            await searchFor(wrapper, 'logo');
            await respondToTermSearch('logo', searchResult(['logo.png']));
            await respondToTermSearch('fav', searchResult(['favicon.png']));

            expect(mediaNames(wrapper)).toEqual(['logo.png']);
        });

        /** @regression */
        it('should not append the next page of a search term that was replaced in the meantime', async () => {
            const wrapper = await createWrapper(THEME_FOLDER_ID);
            await respond('media', THEME_FOLDER_ID, searchResult(['favicon.png']));

            await searchFor(wrapper, 'fav');
            await respondToTermSearch('fav', searchResult(['favicon.png'], 2));
            await wrapper.find('.sw-sidebar-media-item__load-more-button').trigger('click');
            await searchFor(wrapper, 'logo');
            await respondToTermSearch('logo', searchResult(['logo.png']));
            await respondToTermSearch('fav', searchResult(['favicon-large.png'], 2), 2);

            expect(mediaNames(wrapper)).toEqual(['logo.png']);
        });
    });
});
