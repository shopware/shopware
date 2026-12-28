/**
 * @sw-package fundamentals@discovery
 */
import { mount } from '@vue/test-utils';
import 'src/module/sw-settings/mixin/sw-settings-list.mixin';

function getSnippets() {
    const data = {
        data: {
            'account.addressCreateBtn': [
                {
                    author: 'Shopware',
                    id: null,
                    origin: 'Neue Adresse hinzufügen',
                    resetTo: 'Neue Adresse hinzufügen',
                    setId: 'a2f95068665e4498ae98a2318a7963df',
                    translationKey: 'account.addressCreateBtn',
                    value: 'Neue Adresse hinzufügen',
                },
                {
                    author: 'Shopware',
                    id: null,
                    origin: 'Add address',
                    resetTo: 'Add address',
                    setId: 'e54dba2ba96741868e6b6642504c6932',
                    translationKey: 'account.addressCreateBtn',
                    value: 'Add address',
                },
            ],
        },
    };

    const totalAmountOfSnippets = Object.keys(data.data).length;
    data.total = totalAmountOfSnippets;

    return data;
}

function getSnippetSets() {
    const data = [
        {
            baseFile: 'messages.de-DE',
            id: 'a2f95068665e4498ae98a2318a7963df',
            iso: 'de-DE',
            name: 'BASE de-DE',
        },
    ];

    data.total = data.length;

    return data;
}

describe('module/sw-settings-snippet/page/sw-settings-snippet-list', () => {
    let wrapper = null;
    let routerPush;

    beforeEach(() => {
        jest.spyOn(Shopware.Service('userConfigService'), 'search').mockResolvedValue({ data: {} });
        jest.spyOn(Shopware.Service('userConfigService'), 'upsert').mockResolvedValue();
        routerPush = jest.fn(() => Promise.resolve());
    });

    afterEach(() => {
        if (wrapper) {
            wrapper.unmount();
            wrapper = null;
        }
        jest.restoreAllMocks();
    });

    const routerLinkStub = {
        name: 'router-link',
        props: ['to'],
        template: '<a><slot></slot></a>',
    };

    async function createWrapper(
        privileges = [],
        query = {},
        getCustomList = jest.fn(() => Promise.resolve(getSnippets())),
        snippetSetSearch = jest.fn((criteria) => {
            if (criteria.term) {
                return Promise.resolve([]);
            }

            return Promise.resolve(getSnippetSets());
        }),
    ) {
        wrapper = mount(
            await wrapTestComponent('sw-settings-snippet-list', {
                sync: true,
            }),
            {
                global: {
                    renderStubDefaultSlot: true,
                    provide: {
                        repositoryFactory: {
                            create: () => ({ search: snippetSetSearch }),
                        },
                        acl: {
                            can: (identifier) => {
                                if (!identifier) {
                                    return true;
                                }

                                return privileges.includes(identifier);
                            },
                        },
                        userService: {
                            getUser: () =>
                                Promise.resolve({
                                    data: { username: 'admin' },
                                }),
                        },
                        snippetSetService: {
                            getAuthors: () => {
                                return Promise.resolve({ data: [] });
                            },
                            getCustomList,
                        },
                        snippetService: {
                            save: () => Promise.resolve(),
                            delete: () => Promise.resolve(),
                            getFilter: () => Promise.resolve({ data: [] }),
                        },
                        searchRankingService: {},
                    },
                    mocks: {
                        $router: { push: routerPush },
                        $route: {
                            meta: {
                                $module: {
                                    icon: 'test',
                                },
                            },
                            query: {
                                ids: 'a2f95068665e4498ae98a2318a7963df',
                                ...query,
                            },
                        },
                    },
                    stubs: {
                        'sw-page': {
                            template: `
                    <div class="sw-page">
                        <div class="smart-bar__actions">
                            <slot name="smart-bar-actions"></slot>
                        </div>
                        <slot name="content"></slot>
                    </div>`,
                        },
                        'sw-data-grid': await wrapTestComponent('sw-data-grid'),
                        'sw-pagination': true,
                        'sw-data-grid-skeleton': true,
                        'sw-context-menu-item': await wrapTestComponent('sw-context-menu-item'),
                        'sw-context-menu': await wrapTestComponent('sw-context-menu'),
                        'sw-context-button': await wrapTestComponent('sw-context-button'),
                        'sw-data-grid-settings': true,
                        'router-link': routerLinkStub,
                        'mt-floating-ui': true,
                        'sw-search-bar': true,
                        'sw-text-field': true,
                        'sw-grid-column': true,
                        'sw-grid': true,
                        'sw-settings-snippet-sidebar': true,
                        'sw-checkbox-field': true,
                        'sw-data-grid-column-boolean': true,
                        'sw-data-grid-inline-edit': true,
                        'sw-provide': true,
                    },
                },
            },
        );

        return wrapper;
    }

    /**
     * Snippet deep links with a search term were missing the translation columns.
     * @regression
     * @see https://github.com/shopware/shopware/issues/15728
     */
    it('should display translation columns when opening a filtered view through a deep link', async () => {
        const getCustomList = jest.fn(() => Promise.resolve(getSnippets()));
        const wrapper = await createWrapper([], { term: 'account' }, getCustomList);

        await flushPromises();

        expect(getCustomList).toHaveBeenCalledWith(
            expect.any(Number),
            expect.any(Number),
            expect.objectContaining({
                term: 'account',
            }),
            expect.any(Object),
        );

        expect(wrapper.vm.columns).toEqual(
            expect.arrayContaining([
                expect.objectContaining({
                    property: 'a2f95068665e4498ae98a2318a7963df',
                }),
            ]),
        );
    });

    /**
     * Opening more than 25 snippet sets only loaded the first 25 translation columns.
     * @regression
     * @see https://github.com/shopware/shopware/issues/2216
     */
    it('should load all selected snippet sets without a limit', async () => {
        const snippetSets = Array.from({ length: 26 }, (_, index) => ({
            baseFile: `messages.set-${index}`,
            id: index === 0 ? 'a2f95068665e4498ae98a2318a7963df' : `snippet-set-${index}`,
            iso: 'en-GB',
            name: `Set ${String(index).padStart(2, '0')}`,
        }));
        const snippetSetSearch = jest.fn((criteria) => {
            return Promise.resolve(snippetSets.slice(0, criteria.limit ?? snippetSets.length));
        });
        const getCustomList = jest.fn(() =>
            Promise.resolve({
                total: 1,
                data: {
                    'account.addressCreateBtn': snippetSets.map((snippetSet) => ({
                        author: 'Shopware',
                        id: null,
                        origin: 'Add address',
                        resetTo: 'Add address',
                        setId: snippetSet.id,
                        translationKey: 'account.addressCreateBtn',
                        value: 'Add address',
                    })),
                },
            }),
        );
        const wrapper = await createWrapper([], {}, getCustomList, snippetSetSearch);

        await flushPromises();

        const headers = wrapper.findAll('.sw-data-grid__cell--header').map((header) => header.text());

        expect(headers).toContain('Set 00');
        expect(headers).toContain('Set 25');
    });

    it.each([
        [true, 'snippet.viewer'],
        [true, 'snippet.viewer, snippet.editor'],
        [true, 'snippet.viewer, snippet.editor, snippet.creator'],
        [false, 'snippet.viewer, snippet.editor, snippet.deleter'],
    ])('should have a reset button with an disabled state of %p with the roles: %s', async (state, role) => {
        const roles = role.split(', ');
        const wrapper = await createWrapper(roles);

        await flushPromises();

        const contextMenuButton = wrapper.find('.sw-data-grid__row--0 .sw-context-button__button');
        await contextMenuButton.trigger('click');

        await flushPromises();

        const resetButton = wrapper.find('.sw-settings-snippet-list__delete-action');

        if (!state) {
            // eslint-disable-next-line jest/no-conditional-expect
            expect(resetButton.classes()).not.toContain('is--disabled');

            return;
        }

        expect(resetButton.classes()).toContain('is--disabled');
    });

    it.each([
        [true, 'snippet.viewer'],
        [true, 'snippet.viewer, snippet.editor'],
        [false, 'snippet.viewer, snippet.editor, snippet.creator'],
        [true, 'snippet.viewer, snippet.editor, snippet.deleter'],
    ])('should have a disabled state of %p on the new snippet button when using role: %s', async (state, role) => {
        const roles = role.split(', ');

        const wrapper = await createWrapper(roles);
        await wrapper.setData({ isLoading: false });

        await flushPromises();

        const createSnippetButton = wrapper.findByText('button', 'sw-settings-snippet.list.buttonAdd');

        expect(createSnippetButton.attributes('disabled') !== undefined).toBe(state);
    });

    /**
     * The search of the snippet list was lost when opening a snippet and going back.
     * @regression
     * @see https://github.com/shopware/shopware/issues/23931
     */
    it('should pass the search and sorting to the snippet detail', async () => {
        const wrapper = await createWrapper(['snippet.viewer', 'snippet.editor'], {
            term: 'account',
            sortBy: 'value',
            sortDirection: 'DESC',
        });

        await flushPromises();

        await wrapper.find('.sw-data-grid__row--0 .sw-context-button__button').trigger('click');
        await flushPromises();

        const editLink = wrapper
            .findAllComponents(routerLinkStub)
            .find((link) => link.classes().includes('sw-settings-snippet-list__edit-action'));

        expect(editLink.props('to')).toEqual(
            expect.objectContaining({
                name: 'sw.settings.snippet.detail',
                query: expect.objectContaining({ term: 'account', sortBy: 'value', sortDirection: 'DESC' }),
            }),
        );
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/23931
     */
    it('should pass the search and sorting to the snippet detail from the key link', async () => {
        const wrapper = await createWrapper(['snippet.viewer'], {
            term: 'account',
            sortBy: 'value',
            sortDirection: 'DESC',
        });

        await flushPromises();

        const keyLink = wrapper.find('.sw-data-grid__row--0').findComponent(routerLinkStub);

        expect(keyLink.props('to')).toEqual(
            expect.objectContaining({
                name: 'sw.settings.snippet.detail',
                query: expect.objectContaining({ term: 'account', sortBy: 'value', sortDirection: 'DESC' }),
            }),
        );
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/23931
     */
    it('should pass the search and sorting to the snippet creation', async () => {
        const wrapper = await createWrapper(['snippet.viewer', 'snippet.editor', 'snippet.creator'], {
            term: 'account',
            sortBy: 'value',
            sortDirection: 'DESC',
        });
        await wrapper.setData({ isLoading: false });
        await flushPromises();

        await wrapper.findByText('button', 'sw-settings-snippet.list.buttonAdd').trigger('click');

        expect(routerPush).toHaveBeenCalledWith(
            expect.objectContaining({
                name: 'sw.settings.snippet.create',
                query: expect.objectContaining({ term: 'account', sortBy: 'value', sortDirection: 'DESC' }),
            }),
        );
    });

    /**
     * The search was ignored while a sidebar filter was active.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24050#pullrequestreview-6280856939
     */
    it('should search within an active stored filter', async () => {
        jest.spyOn(Shopware.Service('userConfigService'), 'search').mockResolvedValue({
            data: {
                'grid.filter.setting-snippet-list': {
                    editedSnippets: true,
                    addedSnippets: false,
                    emptySnippets: false,
                },
            },
        });
        const getCustomList = jest.fn(() => Promise.resolve(getSnippets()));
        await createWrapper([], { term: 'account' }, getCustomList);

        await flushPromises();

        expect(getCustomList).toHaveBeenLastCalledWith(
            expect.any(Number),
            expect.any(Number),
            expect.objectContaining({ edited: true, term: 'account' }),
            expect.any(Object),
        );
    });

    /** @characterization */
    it('should not add a search to an active stored filter without a term', async () => {
        jest.spyOn(Shopware.Service('userConfigService'), 'search').mockResolvedValue({
            data: {
                'grid.filter.setting-snippet-list': {
                    editedSnippets: true,
                    addedSnippets: false,
                    emptySnippets: false,
                },
            },
        });
        const getCustomList = jest.fn(() => Promise.resolve(getSnippets()));
        await createWrapper([], {}, getCustomList);

        await flushPromises();

        const [, , filter] = getCustomList.mock.calls.at(-1);
        expect(filter).toEqual(expect.objectContaining({ edited: true }));
        expect(filter).not.toHaveProperty('term');
    });
});
