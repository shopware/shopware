/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';

const set = {
    id: '9f359a2ab0824784a608fc2a443c5904',
    customFields: {},
};

let customFields = mockCustomFieldData();

function mockCustomFieldData() {
    const _customFields = [];

    for (let i = 0; i < 10; i += 1) {
        const customField = {
            id: `id${i}`,
            name: `custom_additional_field_${i}`,
            config: {
                label: { 'en-GB': `Special field ${i}` },
                customFieldType: 'checkbox',
                customFieldPosition: i + 1,
            },
        };

        _customFields.push(customField);
    }

    return _customFields;
}

function mockCustomFieldRepository() {
    class Repository {
        constructor() {
            this._customFields = customFields;
        }

        search() {
            const response = this._customFields;
            response.total = this._customFields.length;

            response.sort((a, b) => a.config.customFieldPosition - b.config.customFieldPosition);

            return Promise.resolve(this._customFields);
        }

        save(field) {
            if (field.id === 'id1337') {
                this._customFields.push(field);
            }

            return Promise.resolve();
        }

        syncDeleted() {
            this._customFields.splice(0, 1);

            return Promise.resolve();
        }
    }

    return new Repository();
}

async function createWrapper(privileges = [], repo = mockCustomFieldRepository(), stubs = {}) {
    customFields = mockCustomFieldData();

    return mount(
        await wrapTestComponent('sw-custom-field-list', {
            sync: true,
        }),
        {
            props: {
                set: set,
            },
            global: {
                renderStubDefaultSlot: true,
                provide: {
                    repositoryFactory: {
                        create() {
                            return repo;
                        },
                    },
                    acl: {
                        can: (identifier) => {
                            if (!identifier) {
                                return true;
                            }

                            return privileges.includes(identifier);
                        },
                    },
                },
                stubs: {
                    'mt-card': true,
                    'sw-simple-search-field': {
                        template: '<div></div>',
                    },
                    'sw-container': true,
                    'sw-grid': await wrapTestComponent('sw-grid'),
                    'sw-context-button': {
                        template: '<div class="sw-context-button"><slot></slot></div>',
                    },
                    'sw-context-menu-item': {
                        template: '<div class="sw-context-menu-item"><slot></slot></div>',
                    },
                    'sw-context-menu': {
                        template: '<div><slot></slot></div>',
                    },
                    'sw-grid-column': {
                        template: '<div class="sw-grid-column"><slot></slot></div>',
                    },
                    'sw-grid-row': {
                        template: '<div class="sw-grid-row"><slot></slot></div>',
                    },
                    'sw-checkbox-field': {
                        template: '<div></div>',
                    },
                    'sw-pagination': await wrapTestComponent('sw-pagination'),
                    'sw-loader': true,
                    'sw-modal': true,
                    'sw-text-field': true,
                    'mt-number-field': true,
                    'sw-custom-field-detail': true,
                    'sw-select-field': true,
                    ...stubs,
                },
                mocks: {
                    $route: {
                        meta: {
                            $module: {
                                icon: 'regular-content',
                            },
                        },
                    },
                },
            },
        },
    );
}

describe('src/module/sw-settings-custom-field/component/sw-custom-field-list/sw-custom-field-list', () => {
    it('should store api error', async () => {
        const repoMock = {
            search: jest.fn(() => Promise.resolve(mockCustomFieldRepository().search())),
            save: jest.fn(() =>
                Promise.reject({
                    response: {
                        data: {
                            errors: [
                                {
                                    code: 'SOME_ERROR_CODE',
                                    detail: 'Some error happened',
                                },
                            ],
                        },
                    },
                }),
            ),
        };

        const wrapper = await createWrapper(['custom_field.editor'], repoMock);
        await flushPromises();

        wrapper.vm.createNotificationError = jest.fn();

        await wrapper.find('.sw-custom-field-list__edit-action').trigger('click');
        await flushPromises();

        expect(wrapper.find('sw-custom-field-detail-stub').exists()).toBe(true);
        await wrapper.getComponent('sw-custom-field-detail-stub').vm.$emit('custom-field-edit-save', customFields[0]);
        await flushPromises();

        expect(repoMock.save).toHaveBeenCalledTimes(1);
        expect(wrapper.vm.createNotificationError).toHaveBeenNthCalledWith(1, { message: 'Some error happened' });

        const errors = Shopware.Store.get('error').getAllApiErrors();
        expect(errors).toHaveLength(1);

        const error = errors[0]?.id0?.name?.error;
        expect(error).toBeInstanceOf(Shopware.Classes.ShopwareError);
        expect(error.code).toBe('SOME_ERROR_CODE');
        expect(error.selfLink).toBe('custom_field.id0.name.error');
    });

    it('should always have a pagination', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const pagination = wrapper.find('.sw-pagination');
        expect(pagination.exists()).toBe(true);
    });

    it('should have one page initially', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const paginationButtons = wrapper.findAll('.sw-pagination__list-button');
        expect(paginationButtons).toHaveLength(1);
    });

    it('should create new custom field', async () => {
        const wrapper = await createWrapper();

        const newCustomField = {
            id: 'id1337',
            name: 'new_field',
            config: {
                label: { 'en-GB': 'New' },
                customFieldType: 'text',
                customFieldPosition: 0,
            },
        };
        await flushPromises();

        await wrapper.vm.onSaveCustomField(newCustomField);
        await flushPromises();

        // Should have two pagination buttons after add
        const paginationButtons = wrapper.findAll('.sw-pagination__list-button');
        expect(paginationButtons).toHaveLength(2);

        // Should be in grid on correct position
        const expectedRow = wrapper.findAll('.sw-grid .sw-grid__body .sw-grid-row')[0];
        expect(expectedRow.find('.sw-grid-column[data-index="label"]').text()).toBe('New');
    });

    it('should delete custom field', async () => {
        const wrapper = await createWrapper();
        const invalidateCaches = jest.spyOn(Shopware.Service('cacheService'), 'invalidateCaches');

        const deleteCustomField = {
            id: 'id0',
            name: 'custom_additional_field_1',
            config: {
                label: { 'en-GB': 'Special field 1' },
                customFieldType: 'checkbox',
                customFieldPosition: 0,
            },
        };

        await flushPromises();

        await wrapper.setData({
            deleteCustomField: deleteCustomField,
        });

        await flushPromises();

        await wrapper.vm.onDeleteCustomField();
        await flushPromises();

        const rows = wrapper.findAll('.sw-grid .sw-grid__body .sw-grid-row');
        expect(rows).toHaveLength(9);

        const expectedRow = rows.at(0);
        expect(expectedRow.find('.sw-grid-column[data-index="label"]').text()).toBe('Special field 1');
        expect(invalidateCaches).toHaveBeenCalledWith({
            cacheKey: ['custom-field-sets'],
        });
    });

    it('should sort custom fields by position', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const customFieldPositionCells = wrapper.findAll('.sw-grid-column[data-index="position"]');
        const [
            first,
            second,
            third,
            fourth,
        ] = customFieldPositionCells;

        expect(first.text()).toBe('1');
        expect(second.text()).toBe('2');
        expect(third.text()).toBe('3');
        expect(fourth.text()).toBe('4');
    });

    it('should not be able to edit', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const editMenuItem = wrapper.find('.sw-custom-field-list__edit-action');
        expect(editMenuItem.attributes().disabled).toBeTruthy();
    });

    it('should be able to edit', async () => {
        const wrapper = await createWrapper(['custom_field.editor']);
        await flushPromises();

        const editMenuItem = wrapper.find('.sw-custom-field-list__edit-action');
        expect(editMenuItem.attributes().disabled).toBeFalsy();
    });

    it('should load the custom fields of the new set when the set id changes', async () => {
        const repo = mockCustomFieldRepository();
        const searchSpy = jest.spyOn(repo, 'search');
        const wrapper = await createWrapper([], repo);
        await flushPromises();
        searchSpy.mockClear();

        await wrapper.setProps({ set: { id: 'other-set-id', customFields: {} } });
        await flushPromises();

        expect(searchSpy).toHaveBeenCalledTimes(1);
        expect(searchSpy.mock.calls[0][0].filters).toEqual([
            expect.objectContaining({ field: 'customFieldSetId', value: 'other-set-id' }),
        ]);
    });

    it('should drop the selection, search, paging and modals of the previous set when the set id changes', async () => {
        const repo = mockCustomFieldRepository();
        const searchSpy = jest.spyOn(repo, 'search');
        const wrapper = await createWrapper(['custom_field.editor', 'custom_field.deleter'], repo);
        await flushPromises();

        await wrapper.find('.sw-grid__header input[type="checkbox"]').setValue(true);
        await wrapper.setData({
            term: 'old term',
            page: 2,
            currentCustomField: { id: 'old-field' },
            deleteCustomField: [{ id: 'old-field' }],
        });
        expect(wrapper.findAll('.sw-grid-row.is--selected').length).toBeGreaterThan(0);
        expect(wrapper.find('.sw-custom-field-list__delete-button').attributes('disabled')).toBeUndefined();
        expect(wrapper.find('.sw-custom-field-list__toolbar [delay="500"]').attributes('value')).toBe('old term');
        expect(wrapper.find('sw-custom-field-detail-stub').exists()).toBe(true);
        expect(wrapper.find('sw-modal-stub').exists()).toBe(true);

        await wrapper.setProps({ set: { id: 'other-set-id', customFields: {} } });
        await flushPromises();

        expect(wrapper.findAll('.sw-grid-row.is--selected')).toHaveLength(0);
        expect(wrapper.find('.sw-custom-field-list__delete-button').attributes('disabled')).toBeDefined();
        expect(wrapper.find('.sw-custom-field-list__toolbar [delay="500"]').attributes('value')).toBe('');
        expect(searchSpy).toHaveBeenLastCalledWith(expect.objectContaining({ page: 1, term: null }));
        expect(searchSpy.mock.lastCall[0].filters).toEqual([
            expect.objectContaining({ field: 'customFieldSetId', value: 'other-set-id' }),
        ]);
        expect(wrapper.find('sw-custom-field-detail-stub').exists()).toBe(false);
        expect(wrapper.find('sw-modal-stub').exists()).toBe(false);
    });

    it('should not reload the custom fields when the page reloads the same set after saving', async () => {
        const repo = mockCustomFieldRepository();
        const searchSpy = jest.spyOn(repo, 'search');
        const wrapper = await createWrapper([], repo);
        await flushPromises();
        searchSpy.mockClear();

        await wrapper.setProps({ set: { ...set } });
        await flushPromises();

        expect(searchSpy).not.toHaveBeenCalled();
    });

    it('should treat a custom field name as taken when an id is found', async () => {
        const repoMock = {
            search: jest.fn(() => Promise.resolve(mockCustomFieldRepository().search())),
            searchIds: jest.fn(() => Promise.resolve({ total: 1, data: ['id1'] })),
        };

        const wrapper = await createWrapper(['custom_field.editor'], repoMock, {
            'sw-custom-field-detail': {
                inject: ['SwCustomFieldListIsCustomFieldNameUnique'],
                data() {
                    return { isUnique: null };
                },
                created() {
                    this.SwCustomFieldListIsCustomFieldNameUnique({ name: 'custom_additional_field_1' }).then((isUnique) => {
                        this.isUnique = isUnique;
                    });
                },
                template: '<div class="sw-custom-field-detail-unique-check" :data-unique="String(isUnique)"></div>',
            },
        });
        await flushPromises();

        await wrapper.find('.sw-custom-field-list__edit-action').trigger('click');
        await flushPromises();

        expect(repoMock.searchIds).toHaveBeenCalledTimes(1);
        expect(wrapper.find('.sw-custom-field-detail-unique-check').attributes('data-unique')).toBe('false');
    });

    describe('search', () => {
        const session = Shopware.Store.get('session');
        let previousLocale;
        let previousFallbackLocale;

        beforeEach(() => {
            previousLocale = session.currentLocale;
            previousFallbackLocale = Shopware.Context.app.fallbackLocale;
            session.setAdminLocaleState({ locales: ['de-DE', 'en-GB'], locale: 'de-DE', languageId: '' });
            Shopware.Context.app.fallbackLocale = 'en-GB';
        });

        afterEach(() => {
            session.setAdminLocaleState({ locales: [previousLocale], locale: previousLocale, languageId: '' });
            Shopware.Context.app.fallbackLocale = previousFallbackLocale;
        });

        async function searchFor(term, { page = 1 } = {}) {
            const repoMock = {
                search: jest.fn(() => Promise.resolve(Object.assign(mockCustomFieldData(), { total: 30 }))),
            };
            const wrapper = await createWrapper([], repoMock, {
                'sw-simple-search-field': {
                    template: '<div class="sw-simple-search-field"></div>',
                    props: ['value'],
                    emits: ['update:value', 'search-term-change'],
                },
            });
            await flushPromises();

            if (page > 1) {
                await wrapper.findComponent('.sw-pagination').vm.$emit('page-change', { page, limit: 10 });
                await flushPromises();
            }
            repoMock.search.mockClear();

            const searchField = wrapper.findComponent('.sw-simple-search-field');
            await searchField.vm.$emit('update:value', term);
            await searchField.vm.$emit('search-term-change', term);
            await flushPromises();

            expect(repoMock.search).toHaveBeenCalledTimes(1);

            return repoMock.search.mock.calls[0][0];
        }

        it('should search the name, the type and the label of the current and the fallback locale', async () => {
            const criteria = await searchFor('  Special field  ');

            expect(criteria.term).toBeNull();
            expect(criteria.filters).toEqual([
                { type: 'equals', field: 'customFieldSetId', value: set.id },
                {
                    type: 'multi',
                    operator: 'OR',
                    queries: [
                        { type: 'contains', field: 'name', value: 'Special field' },
                        { type: 'contains', field: 'type', value: 'Special field' },
                        { type: 'contains', field: 'config.label.de-DE', value: 'Special field' },
                        { type: 'contains', field: 'config.label.en-GB', value: 'Special field' },
                    ],
                },
            ]);
            expect(criteria.sortings).toEqual([
                expect.objectContaining({ field: 'config.customFieldPosition', order: 'ASC' }),
            ]);
        });

        it('should add no search filter for a blank term', async () => {
            const criteria = await searchFor('   ');

            expect(criteria.term).toBeNull();
            expect(criteria.filters).toEqual([{ type: 'equals', field: 'customFieldSetId', value: set.id }]);
        });

        it('should start a new search on the first page', async () => {
            const criteria = await searchFor('Special field', { page: 3 });

            expect(criteria.page).toBe(1);
            expect(criteria.limit).toBe(10);
        });
    });
});
