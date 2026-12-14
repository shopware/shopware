/**
 * @sw-package fundamentals@after-sales
 */
import { mount } from '@vue/test-utils';
import { MtSearch } from '@shopware-ag/meteor-component-library';

Shopware.Utils.debounce = function debounce(fn) {
    return function execFunction(...args) {
        fn.apply(this, args);
    };
};

describe('module/sw-import-export/components/sw-import-export-edit-profile-modal-mapping', () => {
    let wrapper;

    function getDefaultMappingOrder() {
        return [
            {
                position: 0,
                key: 'id',
            },
            {
                position: 1,
                key: 'parentId',
            },
            {
                position: 2,
                key: 'productNumber',
            },
        ];
    }

    function getProfileMock() {
        return {
            sourceEntity: 'product',
            mapping: [
                {
                    key: 'id',
                    mappedKey: 'id',
                    position: 0,
                    id: '0363d01e226846748f318eda91ab3450',
                },
                {
                    key: 'parentId',
                    mappedKey: 'parent_id',
                    position: 1,
                    id: 'a6388d0f7f7245ecaba4a4db6e683972',
                },
                {
                    key: 'productNumber',
                    mappedKey: 'product_number',
                    position: 2,
                    id: 'a4209aad611b4a51a32f69b9a2c693ff',
                },
            ],
        };
    }

    async function createWrapper(profile) {
        return mount(
            await wrapTestComponent('sw-import-export-edit-profile-modal-mapping', {
                sync: true,
            }),
            {
                props: {
                    profile,
                },
                global: {
                    provide: {
                        validationService: {},
                    },
                    stubs: {
                        'mt-search': MtSearch,
                        'sw-data-grid': await wrapTestComponent('sw-data-grid'),
                        'sw-import-export-entity-path-select': true,
                        'sw-context-menu-item': true,
                        'sw-context-button': true,
                        'sw-text-field': await wrapTestComponent('sw-text-field'),
                        'sw-text-field-deprecated': await wrapTestComponent('sw-text-field-deprecated', { sync: true }),
                        'sw-contextual-field': await wrapTestComponent('sw-contextual-field'),
                        'sw-block-field': await wrapTestComponent('sw-block-field'),
                        'sw-base-field': await wrapTestComponent('sw-base-field'),
                        'sw-button-group': {
                            template: '<div class="sw-button-group"><slot></slot></div>',
                        },
                        'sw-field-error': true,
                        'sw-empty-state': true,
                        'router-link': true,
                        'sw-loader': true,
                        'sw-checkbox-field': true,
                        'sw-data-grid-settings': true,
                        'sw-data-grid-column-boolean': true,
                        'sw-data-grid-inline-edit': true,
                        'sw-data-grid-skeleton': true,
                        'sw-field-copyable': true,
                        'sw-inheritance-switch': true,
                        'sw-ai-copilot-badge': true,
                        'sw-help-text': true,
                        'sw-provide': { template: '<slot/>', inheritAttrs: false },
                    },
                },
            },
        );
    }

    beforeEach(async () => {
        const responses = global.repositoryFactoryMock.responses;

        responses.addResponse({
            method: 'Post',
            url: '/search/language',
            status: 200,
            response: {
                data: [],
            },
        });

        responses.addResponse({
            method: 'Post',
            url: '/search/currency',
            status: 200,
            response: {
                data: [],
            },
        });

        responses.addResponse({
            method: 'Post',
            url: '/search/custom-field-set',
            status: 200,
            response: {
                data: [],
            },
        });
    });

    it('should sort mappings by their position', async () => {
        const mappingsInCorrectOrder = getDefaultMappingOrder();

        wrapper = await createWrapper(getProfileMock());
        await flushPromises();

        const mappings = wrapper.findAll('.sw-data-grid__body .sw-data-grid__row');

        mappings.forEach((currentWrapper, index) => {
            const key = currentWrapper.find('sw-import-export-entity-path-select-stub').attributes('value');

            expect(key).toBe(mappingsInCorrectOrder[index].key);
            expect(mappingsInCorrectOrder[index].position).toBe(index);
        });
    });

    it('should swap items downwards', async () => {
        const mappingsInCorrectOrder = getDefaultMappingOrder();

        wrapper = await createWrapper(getProfileMock());
        await flushPromises();

        const mappings = wrapper.findAll('.sw-data-grid__body .sw-data-grid__row');

        mappings.forEach((currentWrapper, index) => {
            const key = currentWrapper.find('sw-import-export-entity-path-select-stub').attributes('value');

            expect(key).toBe(mappingsInCorrectOrder[index].key);
            expect(mappingsInCorrectOrder[index].position).toBe(index);
        });

        const downwardsButton = wrapper.find('.sw-data-grid__row--0 .sw-button-group .mt-button:last-of-type');

        await downwardsButton.trigger('click');

        const customMappingOrder = [
            {
                position: 1,
                key: 'id',
                mappedKey: 'id',
                id: '0363d01e226846748f318eda91ab3450',
            },
            {
                position: 0,
                key: 'parentId',
                mappedKey: 'parent_id',
                id: 'a6388d0f7f7245ecaba4a4db6e683972',
            },
            {
                position: 2,
                mappedKey: 'product_number',
                key: 'productNumber',
                id: 'a4209aad611b4a51a32f69b9a2c693ff',
            },
        ];

        const emittedMappings = wrapper.emitted('update-mapping')[0][0];

        expect(emittedMappings).toEqual(customMappingOrder);
    });

    it('should swap items upwards', async () => {
        const mappingsInCorrectOrder = getDefaultMappingOrder();

        wrapper = await createWrapper(getProfileMock());
        await flushPromises();

        const mappings = wrapper.findAll('.sw-data-grid__body .sw-data-grid__row');

        mappings.forEach((currentWrapper, index) => {
            const key = currentWrapper.find('sw-import-export-entity-path-select-stub').attributes('value');

            expect(key).toBe(mappingsInCorrectOrder[index].key);
            expect(mappingsInCorrectOrder[index].position).toBe(index);
        });

        const downwardsButton = wrapper.find('.sw-data-grid__row--2 .sw-button-group .mt-button:first-of-type');

        await downwardsButton.trigger('click');

        const customMappingOrder = [
            {
                id: '0363d01e226846748f318eda91ab3450',
                position: 0,
                key: 'id',
                mappedKey: 'id',
            },
            {
                id: 'a6388d0f7f7245ecaba4a4db6e683972',
                position: 2,
                key: 'parentId',
                mappedKey: 'parent_id',
            },
            {
                position: 1,
                id: 'a4209aad611b4a51a32f69b9a2c693ff',
                key: 'productNumber',
                mappedKey: 'product_number',
            },
        ];

        const emittedMappings = wrapper.emitted('update-mapping')[0][0];

        expect(emittedMappings).toEqual(customMappingOrder);
    });

    it.each([
        ['.sw-data-grid__row--0 .sw-button-group .mt-button:first-of-type'],
        ['.sw-data-grid__row--2 .sw-button-group .mt-button:last-of-type'],
    ])('should have a first disabled button', async (selector) => {
        const profileMock = getProfileMock();
        profileMock.systemDefault = false;

        wrapper = await createWrapper(profileMock);
        await flushPromises();

        const upwardsButton = wrapper.find(selector);

        expect(upwardsButton.attributes('disabled')).toBeDefined();
    });

    /**
     * Position buttons were not disabled at the ends when mapping positions were shifted.
     * @regression
     * @see https://github.com/shopware/shopware/pull/14859
     */
    it.each([
        ['.sw-data-grid__row--0 .sw-button-group .mt-button:first-of-type'],
        ['.sw-data-grid__row--2 .sw-button-group .mt-button:last-of-type'],
    ])('should have first and last position buttons disabled with shifted positions', async (selector) => {
        const profileMock = getProfileMock();
        profileMock.systemDefault = false;

        // shifted positions can occur when mappings are added and deleted again
        profileMock.mapping[0].position = 2;
        profileMock.mapping[1].position = 3;
        profileMock.mapping[2].position = 4;

        wrapper = await createWrapper(profileMock);
        await flushPromises();

        const upwardsButton = wrapper.find(selector);

        expect(upwardsButton.attributes('disabled')).toBeDefined();
    });

    it('should add a mapping', async () => {
        const profileMock = getProfileMock();
        profileMock.systemDefault = false;

        wrapper = await createWrapper(profileMock);
        await flushPromises();

        const amountBeforeCreation = wrapper.findAll('.sw-data-grid__body .sw-data-grid__row').length;
        expect(amountBeforeCreation).toBe(3);

        const addButton = wrapper.find('.sw-import-export-edit-profile-modal-mapping__add-action');
        await addButton.trigger('click');
        await flushPromises();

        const amountAfterCreation = wrapper.findAll('.sw-data-grid__body .sw-data-grid__row').length;
        expect(amountAfterCreation).toBe(4);
    });

    it('should have a disabled up button on newly created button', async () => {
        const profileMock = getProfileMock();
        profileMock.systemDefault = false;

        wrapper = await createWrapper(profileMock);
        await flushPromises();

        const addButton = wrapper.find('.sw-import-export-edit-profile-modal-mapping__add-action');
        await addButton.trigger('click');

        const firstMapping = wrapper.find('.sw-data-grid__row--0 .sw-button-group .mt-button:first-of-type');
        expect(firstMapping.attributes('disabled')).toBeDefined();

        // check that the up button for the second mapping is not disabled
        const secondMapping = wrapper.find('.sw-data-grid__row--1 .sw-button-group .mt-button:first-of-type');
        expect(secondMapping.attributes('disabled')).toBeUndefined();
        expect(secondMapping.classes()).not.toContain('sw-button--disabled');
    });

    it('should have disabled buttons when searching', async () => {
        wrapper = await createWrapper(getProfileMock());
        await flushPromises();

        const enabledPositionButtons = wrapper.findAll('.sw-data-grid__cell--position .mt-button:not([disabled])');

        expect(enabledPositionButtons).toHaveLength(4);
        enabledPositionButtons.forEach((button) => {
            expect(button.attributes('disabled')).toBeUndefined();
        });

        await wrapper.setData({
            searchTerm: 'search term',
        });

        const disabledPositionButtons = wrapper.findAll('.sw-data-grid__cell--position .mt-button');

        expect(disabledPositionButtons).toHaveLength(6);
        disabledPositionButtons.forEach((button) => {
            expect(button.attributes('disabled')).toBeDefined();
        });
    });

    it('should always use the direct neighbour when swapping items', async () => {
        wrapper = await createWrapper(getProfileMock());
        await flushPromises();

        const addButton = wrapper.find('.sw-import-export-edit-profile-modal-mapping__add-action');
        await addButton.trigger('click');
        await flushPromises();

        const newItemCsvInput = wrapper.find('.sw-data-grid__row--0 .sw-data-grid__cell--csvName input');
        await newItemCsvInput.setValue('custom_value');
        await flushPromises();

        // assert structure
        const orderedItems = wrapper.findAll('.sw-data-grid__row .sw-data-grid__cell--csvName input');

        const expectedOrder = [
            'custom_value',
            'id',
            'parent_id',
            'product_number',
        ];
        const actualOrder = orderedItems.map((input) => {
            return input.element.value;
        });

        expect(actualOrder).toEqual(expectedOrder);

        const downwardsButton = wrapper.find('.sw-data-grid__row--0 .sw-data-grid__cell--position button:not([disabled])');

        await downwardsButton.trigger('click');

        // assert event
        const reorderedEvent = wrapper.emitted('update-mapping')[0][0];

        // removing unnecessary data
        const actualEventData = reorderedEvent.map((mapping) => {
            delete mapping.id;

            return mapping;
        });

        const expectedEventData = [
            {
                key: '',
                mappedKey: 'custom_value',
                position: 1,
            },
            {
                key: 'id',
                mappedKey: 'id',
                position: 0,
            },
            {
                key: 'parentId',
                mappedKey: 'parent_id',
                position: 2,
            },
            {
                key: 'productNumber',
                mappedKey: 'product_number',
                position: 3,
            },
        ];

        expect(actualEventData).toEqual(expectedEventData);
    });

    /**
     * The import/export profile mapping search did not filter the mappings.
     * @regression
     * @see https://github.com/shopware/shopware/issues/12771
     */
    it('should filter mappings when searching', async () => {
        wrapper = await createWrapper(getProfileMock());
        await flushPromises();

        let visibleMappings = wrapper.findAll('.sw-data-grid__body .sw-data-grid__row');
        expect(visibleMappings).toHaveLength(3);

        const searchInput = wrapper.find('.mt-search input');
        await searchInput.setValue('product');

        visibleMappings = wrapper.findAll('.sw-data-grid__body .sw-data-grid__row');
        expect(visibleMappings).toHaveLength(1);

        const visibleKey = visibleMappings[0].find('sw-import-export-entity-path-select-stub').attributes('value');
        expect(visibleKey).toBe('productNumber');
    });

    it('should show all mappings again when clearing search', async () => {
        wrapper = await createWrapper(getProfileMock());
        await flushPromises();

        const searchInput = wrapper.find('.mt-search input');

        await searchInput.setValue('product');

        let visibleMappings = wrapper.findAll('.sw-data-grid__body .sw-data-grid__row');
        expect(visibleMappings).toHaveLength(1);

        await searchInput.setValue('');

        visibleMappings = wrapper.findAll('.sw-data-grid__body .sw-data-grid__row');
        expect(visibleMappings).toHaveLength(3);
    });

    /**
     * Moving a mapping after the search was cleared, but before the list was refreshed, dropped all other mappings.
     * @regression
     * @see https://github.com/shopware/shopware/issues/4448
     */
    it('should keep the mappings hidden by a stale search filter when moving a mapping', async () => {
        const profile = getProfileMock();
        profile.systemDefault = false;

        wrapper = await createWrapper(profile);
        await flushPromises();

        const searchInput = wrapper.find('.mt-search input');

        searchInput.element.value = 'i';
        await searchInput.trigger('input');
        await searchInput.trigger('change');

        expect(wrapper.findAll('.sw-data-grid__body .sw-data-grid__row')).toHaveLength(2);

        searchInput.element.value = '';
        await searchInput.trigger('input');

        const downwardsButton = wrapper.find('.sw-data-grid__row--0 .sw-data-grid__cell--position button:last-of-type');
        expect(downwardsButton.attributes('disabled')).toBeUndefined();

        await downwardsButton.trigger('click');

        const emittedMappings = wrapper.emitted('update-mapping')[0][0];

        expect(emittedMappings.map((mapping) => mapping.key)).toEqual(['id', 'parentId', 'productNumber']);
        expect(profile.mapping.map((mapping) => mapping.key)).toEqual(['id', 'parentId', 'productNumber']);
        expect(wrapper.findAll('.sw-data-grid__body .sw-data-grid__row')).toHaveLength(3);
    });
});
