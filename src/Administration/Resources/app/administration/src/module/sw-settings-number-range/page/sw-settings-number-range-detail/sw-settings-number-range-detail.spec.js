/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';
import { reactive } from 'vue';
import { deprecations } from 'test/_helper_/deprecations';

async function createWrapper({
    route = { params: { id: 'id' } },
    get = null,
    getNumberRangePatternCollisions = () => Promise.resolve({ collisions: [] }),
    numberRange = {},
} = {}) {
    return mount(
        await wrapTestComponent('sw-settings-number-range-detail', {
            sync: true,
        }),
        {
            global: {
                renderStubDefaultSlot: true,
                mocks: {
                    $route: route,
                },
                provide: {
                    numberRangeService: {
                        previewPattern: () => Promise.resolve({ number: 1337 }),
                        previewPatternByNumberRangeId: () => Promise.resolve({ number: 1337 }),
                    },
                    documentV2ApiService: {
                        getNumberRangePatternCollisions,
                    },
                    repositoryFactory: {
                        create: () => ({
                            create: () => {},
                            get:
                                get ??
                                (() =>
                                    Promise.resolve({
                                        description: null,
                                        global: true,
                                        id: 'id',
                                        name: 'Delivery notes',
                                        translated: {
                                            customFields: [],
                                            description: null,
                                            name: 'Delivery notes',
                                        },
                                        translations: [],
                                        type: {
                                            typeName: 'Delivery notes',
                                            technicalName: 'document_delivery_note',
                                        },
                                        typeId: '72ea130130404f67a426332f7a8c7277',
                                        ...numberRange,
                                    })),
                            search: () => Promise.resolve([]),
                            save: () => Promise.resolve(),
                        }),
                    },
                    customFieldDataProviderService: {
                        getCustomFieldSets: () => Promise.resolve([]),
                    },
                },
                stubs: {
                    'sw-page': {
                        template: `
                    <div class="sw-page">
                        <slot name="smart-bar-actions" />
                        <slot name="content" />
                        <slot />
                    </div>`,
                    },
                    'sw-button-process': {
                        template: '<div class="sw-button-process"><slot /></div>',
                        props: ['disabled'],
                    },
                    'mt-card': {
                        template: '<div class="mt-card"><slot /></div>',
                    },
                    'mt-banner': {
                        template: '<div class="mt-banner"><slot /></div>',
                    },
                    'mt-number-field': true,
                    'sw-text-field': {
                        template: '<div class="sw-field"></div>',
                        props: ['disabled'],
                    },
                    'sw-card-view': {
                        template: '<div><slot /></div>',
                    },
                    'sw-container': true,
                    'sw-language-info': true,
                    'sw-help-text': true,
                    'sw-entity-multi-select': {
                        template: '<div class="sw-entity-multi-select-test"></div>',
                        props: ['entityCollection', 'disabled'],
                    },
                    'sw-entity-single-select': {
                        template: '<div class="sw-entity-single-select" @click="$emit(\'update:value\')"></div>',
                        props: ['disabled'],
                    },

                    'sw-skeleton': true,
                    'sw-language-switch': true,
                    'sw-custom-field-set-renderer': true,
                },
            },
        },
    );
}

describe('src/module/sw-settings-number-range/page/sw-settings-number-range-detail', () => {
    beforeEach(async () => {
        global.activeAclRoles = [];
    });

    /**
     * The type-based preview showed wrong numbers when several ranges shared a type.
     * @regression
     * @see https://github.com/shopware/shopware/issues/10333
     */
    it('should call numberRangeService.previewPatternByNumberRangeId when number range state fields are visible', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const previewPatternMock = jest.fn(() => Promise.resolve({ number: 42 }));
        wrapper.vm.numberRangeService.previewPatternByNumberRangeId = previewPatternMock;

        await wrapper.setData({
            numberRange: {
                id: 'number-range-id',
                pattern: 'A{n}',
                start: 10,
            },
        });

        await wrapper.vm.getPreview();

        expect(previewPatternMock).toHaveBeenCalledWith('number-range-id', 'A{n}', 10);
    });

    it('should not call numberRangeService.previewPatternByNumberRangeId when number range state fields are hidden', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const previewPatternMock = jest.fn(() => Promise.resolve({ number: 42 }));
        wrapper.vm.numberRangeService.previewPatternByNumberRangeId = previewPatternMock;

        await wrapper.setData({
            numberRange: {
                isLoading: true,
            },
        });
        await wrapper.vm.getPreview();

        expect(previewPatternMock).not.toHaveBeenCalled();
    });

    /**
     * The type-based preview showed a wrong current number when several ranges shared a type.
     * @regression
     * @see https://github.com/shopware/shopware/issues/10333
     */
    it('should call numberRangeService.previewPatternByNumberRangeId when getting current state', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const previewPatternMock = jest.fn(() => Promise.resolve({ number: 42 }));
        wrapper.vm.numberRangeService.previewPatternByNumberRangeId = previewPatternMock;

        await wrapper.setData({
            numberRange: {
                id: 'number-range-id',
                start: 1,
            },
        });

        await wrapper.vm.getState();

        expect(previewPatternMock).toHaveBeenCalledWith('number-range-id', '{n}', 0);
        expect(wrapper.vm.state).toBe(41);
    });

    it('should not call numberRangeService.previewPatternByNumberRangeId when getting hidden state', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const previewPatternMock = jest.fn(() => Promise.resolve({ number: 42 }));
        wrapper.vm.numberRangeService.previewPatternByNumberRangeId = previewPatternMock;

        await wrapper.setData({
            numberRange: {
                isLoading: true,
            },
        });
        await wrapper.vm.getState();

        expect(previewPatternMock).not.toHaveBeenCalled();
    });

    it('should not be able to save the number range', async () => {
        const wrapper = await createWrapper();

        const saveButton = wrapper.findComponent('.sw-settings-number-range-detail__save-action');

        expect(saveButton.props('disabled')).toBe(true);
        expect(wrapper.vm.tooltipSave).toStrictEqual({
            message: 'sw-privileges.tooltip.warning',
            disabled: false,
            showOnDisabledElements: true,
        });
    });

    it('should be able to save the number range', async () => {
        global.activeAclRoles = ['number_ranges.editor'];

        const wrapper = await createWrapper();

        await wrapper.setData({
            isLoading: false,
        });

        await flushPromises();

        const saveButton = wrapper.findComponent('.sw-settings-number-range-detail__save-action');

        expect(saveButton.props('disabled')).toBe(false);
        expect(wrapper.vm.tooltipSave).toStrictEqual({
            message: 'CTRL + S',
            appearance: 'light',
        });
    });

    it('should be able to edit the number range', async () => {
        global.activeAclRoles = ['number_ranges.editor'];

        const wrapper = await createWrapper();

        await wrapper.setData({ isLoading: false });
        await flushPromises();

        const alwaysDisabledElements = [
            'sw-settings-number-range.detail.labelCurrentNumber',
            'sw-settings-number-range.detail.labelPreview',
            'sw-settings-number-range.detail.labelSuffix',
            'sw-settings-number-range.detail.labelPrefix',
        ];

        const elements = wrapper.findAllComponents('.sw-field');

        elements.forEach((el) => {
            const isAlwaysDisabled = alwaysDisabledElements.includes(el.attributes('label'));

            expect(el.props('disabled')).toBe(isAlwaysDisabled);
        });

        const numberRangeType = wrapper.findComponent('#numberRangeTypes');
        expect(numberRangeType.props('disabled')).toBe(true);
    });

    it('should not be able to edit the number range', async () => {
        const wrapper = await createWrapper();

        await wrapper.setData({ isLoading: false });
        await flushPromises();

        const elements = wrapper.findAllComponents('.sw-field');
        elements.forEach((el) => expect(el.props('disabled')).toBe(true));

        const numberRangeType = wrapper.findComponent('#numberRangeTypes');
        expect(numberRangeType.props('disabled')).toBe(true);
    });

    it('should warn about a colliding pattern on load and hide the warning while the pattern is edited', async () => {
        global.activeAclRoles = ['number_ranges.editor'];
        const getNumberRangePatternCollisions = jest.fn(() =>
            Promise.resolve({ collisions: [{ id: 'other-id', name: 'Invoices (Shop B)' }] }),
        );
        const wrapper = await createWrapper({ getNumberRangePatternCollisions, numberRange: { pattern: 'INV{n}' } });
        await flushPromises();

        expect(getNumberRangePatternCollisions).toHaveBeenCalledWith('72ea130130404f67a426332f7a8c7277', 'INV{n}', 'id');
        expect(wrapper.find('.sw-settings-number-range-detail__pattern-collision-warning').text()).toContain(
            'sw-settings-number-range.detail.patternCollisionWarning',
        );

        await wrapper.find('input[name="sw-field--prefix"]').setValue('INV-B-');
        await flushPromises();

        expect(getNumberRangePatternCollisions).toHaveBeenCalledTimes(1);
        expect(wrapper.find('.sw-settings-number-range-detail__pattern-collision-warning').exists()).toBe(false);
    });

    it('should look for collisions again after saving', async () => {
        global.activeAclRoles = ['number_ranges.editor'];
        const getNumberRangePatternCollisions = jest
            .fn()
            .mockResolvedValueOnce({ collisions: [{ id: 'other-id', name: 'Invoices (Shop B)' }] })
            .mockResolvedValue({ collisions: [] });
        const wrapper = await createWrapper({ getNumberRangePatternCollisions, numberRange: { pattern: 'INV{n}' } });
        await flushPromises();

        expect(wrapper.find('.sw-settings-number-range-detail__pattern-collision-warning').exists()).toBe(true);

        await wrapper.find('.sw-settings-number-range-detail__save-action').trigger('click');
        await flushPromises();

        expect(getNumberRangePatternCollisions).toHaveBeenCalledTimes(2);
        expect(wrapper.find('.sw-settings-number-range-detail__pattern-collision-warning').exists()).toBe(false);
    });

    it('should not look for collisions while the pattern is still unset', async () => {
        const getNumberRangePatternCollisions = jest.fn(() => Promise.resolve({ collisions: [] }));
        await createWrapper({ getNumberRangePatternCollisions });
        await flushPromises();

        expect(getNumberRangePatternCollisions).not.toHaveBeenCalled();
    });

    it('should finish loading without a warning when the collision check fails', async () => {
        const debugErrorSpy = jest.spyOn(Shopware.Utils.debug, 'error').mockImplementation(() => {});
        const wrapper = await createWrapper({
            getNumberRangePatternCollisions: () => Promise.reject(new Error('Network error')),
            numberRange: { pattern: 'INV{n}' },
        });
        await flushPromises();

        expect(wrapper.find('sw-skeleton-stub').exists()).toBe(false);
        expect(wrapper.find('.sw-settings-number-range-detail__pattern-collision-warning').exists()).toBe(false);
        expect(debugErrorSpy).toHaveBeenCalled();

        debugErrorSpy.mockRestore();
    });

    it('should load the new number range when the route id changes', async () => {
        const route = reactive({ params: { id: 'first-id' } });
        const get = jest.fn((id) =>
            Promise.resolve({
                id,
                name: id,
                pattern: '{n}',
                global: false,
                type: { global: false },
                translated: { name: id },
            }),
        );
        const wrapper = await createWrapper({ route, get });
        await flushPromises();

        const nameValue = () => wrapper.find('input[name="sw-field--numberRange-name"]').element.value;

        expect(get).toHaveBeenLastCalledWith('first-id', expect.anything(), expect.anything());
        expect(nameValue()).toBe('first-id');

        route.params.id = 'second-id';
        await flushPromises();

        expect(get).toHaveBeenCalledTimes(2);
        expect(get).toHaveBeenLastCalledWith('second-id', expect.anything(), expect.anything());
        expect(nameValue()).toBe('second-id');
    });

    it('should drop the pattern parts of the previous number range when the route id changes', async () => {
        const route = reactive({ params: { id: 'first-id' } });
        const patterns = { 'first-id': '{date}{n}', 'second-id': '' };
        const get = jest.fn((id) =>
            Promise.resolve({
                id,
                name: id,
                pattern: patterns[id],
                global: false,
                type: { global: false },
                translated: { name: id },
            }),
        );
        global.activeAclRoles = ['number_ranges.editor'];
        const wrapper = await createWrapper({ route, get });
        await flushPromises();

        const prefixField = () => wrapper.find('input[name="sw-field--prefix"]');
        const suffixField = () => wrapper.find('input[name="sw-field--suffix"]');
        const patternField = () => wrapper.find('input[name="sw-field--numberRange-pattern"]');

        expect(patternField().exists()).toBe(true);
        expect(prefixField().attributes('disabled')).toBeDefined();
        await wrapper.setData({ prefix: 'OLD-', suffix: '-OLD' });
        expect(prefixField().element.value).toBe('OLD-');
        expect(suffixField().element.value).toBe('-OLD');

        route.params.id = 'second-id';
        await flushPromises();

        expect(get).toHaveBeenLastCalledWith('second-id', expect.anything(), expect.anything());
        expect(wrapper.find('input[name="sw-field--numberRange-name"]').element.value).toBe('second-id');
        expect(patternField().exists()).toBe(false);
        expect(prefixField().attributes('disabled')).toBeUndefined();
        expect(suffixField().attributes('disabled')).toBeUndefined();
        expect(prefixField().element.value).toBe('');
        expect(suffixField().element.value).toBe('');
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('shows the sales channels of the loaded number range', async () => {
        const salesChannel = { id: 'sales-channel-id', name: 'Storefront' };
        const wrapper = await createWrapper({
            numberRange: {
                global: false,
                numberRangeSalesChannels: [{ salesChannelId: salesChannel.id, salesChannel }],
            },
        });
        await flushPromises();

        const salesChannelSelect = wrapper.getComponent('.sw-entity-multi-select-test');
        expect([...salesChannelSelect.props('entityCollection').getIds()]).toEqual([salesChannel.id]);
    });

    describe('core use of the deprecated loadSalesChannels() member', () => {
        afterEach(() => {
            Shopware.Component.getOverrideRegistry().delete('sw-settings-number-range-detail');
        });

        /**
         * @deprecated tag:v6.8.0 - Test will be removed together with `loadSalesChannels()`.
         * @characterization
         */
        it.deprecated('v6.8.0.0')('runs an override of loadSalesChannels() on load and after the type changed', async () => {
            const loadSalesChannels = jest.fn();
            Shopware.Feature.silence('V6_8_0_0', () =>
                Shopware.Component.override('sw-settings-number-range-detail', {
                    methods: {
                        loadSalesChannels() {
                            loadSalesChannels();
                            return this.$super('loadSalesChannels');
                        },
                    },
                }),
            );

            const wrapper = await createWrapper();
            await flushPromises();

            expect(loadSalesChannels).toHaveBeenCalledTimes(1);

            await wrapper.get('#numberRangeTypes').trigger('click');

            expect(loadSalesChannels).toHaveBeenCalledTimes(2);
            expect(deprecations).not.toHaveTriggered('sw-settings-number-range-detail.loadSalesChannels() is deprecated');
        });

        /**
         * @deprecated tag:v6.8.0 - Test will be removed together with `loadSalesChannels()`.
         * @characterization
         */
        it.deprecated('v6.8.0.0')('waits for an asynchronous override of loadSalesChannels() while loading', async () => {
            let resolveSalesChannels;
            Shopware.Feature.silence('V6_8_0_0', () =>
                Shopware.Component.override('sw-settings-number-range-detail', {
                    methods: {
                        loadSalesChannels() {
                            return new Promise((resolve) => {
                                resolveSalesChannels = resolve;
                            });
                        },
                    },
                }),
            );

            const wrapper = await createWrapper();
            await flushPromises();

            expect(wrapper.find('sw-skeleton-stub').exists()).toBe(true);

            resolveSalesChannels();
            await flushPromises();

            expect(wrapper.find('sw-skeleton-stub').exists()).toBe(false);
        });
    });
});
