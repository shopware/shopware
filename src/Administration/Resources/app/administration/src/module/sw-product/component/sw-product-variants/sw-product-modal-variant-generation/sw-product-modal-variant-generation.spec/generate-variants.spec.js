/**
 * @sw-package inventory
 */
import { shallowMount } from '@vue/test-utils';
import { AxiosError } from 'axios';
import { createI18n } from 'vue-i18n';
import EntityCollection from 'src/core/data/entity-collection.data';
import productSnippets from 'src/module/sw-product/snippet/en.json';

function createConfiguratorSettings(settings = []) {
    return new EntityCollection(
        'product-configurator-settings',
        '/product-configurator-settings',
        Shopware.Context.api,
        null,
        settings,
    );
}

async function createWrapper(configuratorSettings = createConfiguratorSettings(), mocks = {}) {
    return shallowMount(
        await wrapTestComponent('sw-product-modal-variant-generation', {
            sync: true,
        }),
        {
            props: {
                groups: [],
                selectedGroups: [],
                product: {
                    id: 'parent-id',
                    configuratorSettings,
                },
            },
            global: {
                mocks,
                stubs: {
                    'sw-modal': {
                        template: '<div class="sw-modal"><slot /><slot name="modal-footer" /></div>',
                    },
                    'mt-button': {
                        props: { disabled: Boolean },
                        emits: ['click'],
                        template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
                    },
                },
                provide: {
                    feature: { isActive: () => false },
                    repositoryFactory: { create: () => ({ search: () => Promise.resolve([]) }) },
                    mediaService: { getDefaultFolderId: () => Promise.resolve('folder-id') },
                    searchRankingService: {
                        getSearchFieldsByEntity: () => Promise.resolve(null),
                        buildSearchQueriesForEntity: () => null,
                        isValidTerm: () => false,
                    },
                    swProductDetailLoadAll: () => {},
                },
            },
        },
    );
}

function createVariantsGenerator(calls, saveVariants) {
    const record =
        (name, result) =>
        (...args) => {
            calls.push(name);

            return result(...args);
        };

    return {
        saveConfiguratorSettings: record('saveConfiguratorSettings', () => Promise.resolve()),
        saveVariantRestrictions: record('saveVariantRestrictions', () => Promise.resolve()),
        saveVariantListingConfig: record('saveVariantListingConfig', () => Promise.resolve()),
        saveVariants: record('saveVariants', saveVariants),
    };
}

function createBadRequestError(apiError) {
    return Object.assign(new AxiosError('Request failed with status code 400'), {
        response: { status: 400, data: { errors: [apiError] } },
    });
}

function createDuplicateNumberError() {
    return createBadRequestError({
        status: '400',
        code: 'CONTENT__DUPLICATE_PRODUCT_NUMBER',
        title: 'Bad Request',
        detail: 'Product with number "SW10000.1" already exists.',
        meta: { parameters: { number: 'SW10000.1' } },
    });
}

function createTranslateMocks() {
    const i18n = createI18n({
        legacy: false,
        locale: 'en-GB',
        missingWarn: false,
        messages: { 'en-GB': productSnippets },
    });

    return { $t: i18n.global.t };
}

function createQueueItem() {
    return {
        id: '018f1c0a6b7e7d3c9a4e5f6a7b8c9d0e',
        productNumber: 'SW10000.1',
        type: 'digital',
        downloads: [{ id: 'media-id' }],
        options: [],
    };
}

describe('src/module/sw-product/component/sw-product-variants/sw-product-modal-variant-generation generateVariants', () => {
    beforeAll(() => {
        Shopware.Service().register('syncService', () => ({ httpClient: {} }));
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * Deleting variants removes the configurator settings of all options without a variant. Settings saved before the
     * variants were lost when a value was deselected while a new property was added.
     * @regression
     * @see https://github.com/shopware/shopware/issues/16252
     */
    it('should save the restrictions and listing config before the variants and the configurator settings last', async () => {
        const wrapper = await createWrapper();
        const calls = [];

        await wrapper.setData({
            showUploadModal: true,
            variantGenerationQueue: { createQueue: [createQueueItem()], deleteQueue: [] },
            variantsGenerator: createVariantsGenerator(calls, () => Promise.resolve()),
        });

        await wrapper.get('.sw-product-variant-generation__generate-action').trigger('click');
        await flushPromises();

        expect(calls).toEqual([
            'saveVariantRestrictions',
            'saveVariantListingConfig',
            'saveVariants',
            'saveConfiguratorSettings',
        ]);
        expect(wrapper.emitted('variations-finish-generate')).toHaveLength(1);
    });

    it('should save the same variants again when a failed generation is started again', async () => {
        const wrapper = await createWrapper();
        const saveVariants = jest
            .fn()
            .mockRejectedValueOnce(new Error('timeout of 30000ms exceeded'))
            .mockResolvedValueOnce();

        await wrapper.setData({
            showUploadModal: true,
            variantGenerationQueue: { createQueue: [createQueueItem()], deleteQueue: [] },
            variantsGenerator: createVariantsGenerator([], saveVariants),
        });

        const generateButton = wrapper.get('.sw-product-variant-generation__generate-action');
        await generateButton.trigger('click');
        await flushPromises();

        expect(wrapper.emitted('variations-finish-generate')).toBeUndefined();

        await generateButton.trigger('click');
        await flushPromises();

        const [firstAttempt, secondAttempt] = saveVariants.mock.calls.map(([queues]) => queues.createQueue);
        expect(secondAttempt).toEqual(firstAttempt);
        expect(firstAttempt).toEqual([
            expect.objectContaining({
                id: createQueueItem().id,
                downloads: [{ id: expect.any(String), mediaId: 'media-id' }],
            }),
        ]);
        expect(wrapper.emitted('variations-finish-generate')).toHaveLength(1);
    });

    /**
     * Adding a new property recreated all existing variants and lost their individual data.
     * @regression
     * @see https://github.com/shopware/shopware/issues/16252
     */
    it('should announce and save the existing variants extended with a new property', async () => {
        const wrapper = await createWrapper(createConfiguratorSettings(), createTranslateMocks());
        const variantsGenerator = createVariantsGenerator([], jest.fn().mockResolvedValue());
        const saveConfiguratorSettings = jest.spyOn(variantsGenerator, 'saveConfiguratorSettings');
        const saveVariants = jest.spyOn(variantsGenerator, 'saveVariants');
        const extendQueue = [{ id: 'red-variant-id', options: [{ id: 'small-id' }] }];

        await wrapper.setData({
            showUploadModal: true,
            variantGenerationQueue: { createQueue: [], deleteQueue: [], extendQueue },
            variantsGenerator,
        });

        expect(wrapper.get('.sw-product-modal-variant-generation__extend-info').text()).toBe(
            '1 existing variant will be kept and extended with the new properties.',
        );

        await wrapper.get('.sw-product-variant-generation__generate-action').trigger('click');
        await flushPromises();

        expect(saveConfiguratorSettings.mock.calls[0][1]).toEqual(extendQueue);
        expect(saveVariants.mock.calls[0][0].extendQueue).toEqual(extendQueue);
    });

    it('should send only the ids of the variant options', async () => {
        const wrapper = await createWrapper();
        const saveVariants = jest.fn().mockResolvedValue();
        const queueItem = {
            ...createQueueItem(),
            options: [{ id: 'red-id', entity: { id: 'red-id', name: 'Red', group: { id: 'color-id' } } }],
        };

        await wrapper.setData({
            showUploadModal: true,
            variantGenerationQueue: { createQueue: [queueItem], deleteQueue: [] },
            variantsGenerator: createVariantsGenerator([], saveVariants),
        });

        await wrapper.get('.sw-product-variant-generation__generate-action').trigger('click');
        await flushPromises();

        const [[queues]] = saveVariants.mock.calls;
        expect(queues.createQueue[0].options).toEqual([{ id: 'red-id' }]);
    });

    it('should save the original settings without adding them to the add only selection', async () => {
        const redSetting = { id: 'red-setting-id', optionId: 'red-id', option: { id: 'red-id', groupId: 'color-id' } };
        const greenSetting = {
            id: 'green-setting-id',
            optionId: 'green-id',
            option: { id: 'green-id', groupId: 'color-id' },
        };
        const configuratorSettings = createConfiguratorSettings([redSetting]);
        const wrapper = await createWrapper(configuratorSettings);
        const savedSettingIds = [];
        const variantsGenerator = createVariantsGenerator([], () => Promise.resolve());
        variantsGenerator.saveConfiguratorSettings = (settings) => {
            savedSettingIds.push(...settings.map((setting) => setting.id));

            return Promise.reject(new Error('Request failed'));
        };

        await wrapper.setData({ isAddOnly: true });
        configuratorSettings.add(greenSetting);
        await wrapper.setData({
            showUploadModal: true,
            variantGenerationQueue: { createQueue: [createQueueItem()], deleteQueue: [] },
            variantsGenerator,
        });

        await wrapper.get('.sw-product-variant-generation__generate-action').trigger('click');
        await flushPromises();

        expect(savedSettingIds).toEqual(['red-setting-id', 'green-setting-id']);
        expect(configuratorSettings).toHaveLength(1);
        expect(configuratorSettings.get('green-setting-id')).toBe(greenSetting);
    });

    it.each([
        {
            expected: 'translated',
            failure: 'the product number is already assigned',
            error: createDuplicateNumberError(),
            message: 'Product No. "SW10000.1" is already assigned.',
        },
        {
            expected: 'general',
            failure: 'the server returns another error',
            error: createBadRequestError({
                status: '400',
                code: 'FRAMEWORK__INVALID_FOREIGN_KEY_REFERENCE',
                title: 'Bad Request',
                detail: 'The field "optionId" on "product_option" references a missing "property_group_option" entity or version.',
            }),
            message: 'An unexpected error occurred. Please refresh the page to try again.',
        },
        {
            expected: 'general',
            failure: 'the request times out',
            error: new AxiosError('timeout of 30000ms exceeded', AxiosError.ECONNABORTED),
            message: 'An unexpected error occurred. Please refresh the page to try again.',
        },
    ])('should show the $expected error notification when $failure', async ({ error, message }) => {
        const wrapper = await createWrapper(createConfiguratorSettings(), createTranslateMocks());
        const createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');

        await wrapper.setData({
            showUploadModal: true,
            variantGenerationQueue: { createQueue: [createQueueItem()], deleteQueue: [] },
            variantsGenerator: createVariantsGenerator([], () => Promise.reject(error)),
        });

        await wrapper.get('.sw-product-variant-generation__generate-action').trigger('click');
        await flushPromises();

        expect(createNotification).toHaveBeenCalledWith(expect.objectContaining({ variant: 'error', message }));
    });
});
