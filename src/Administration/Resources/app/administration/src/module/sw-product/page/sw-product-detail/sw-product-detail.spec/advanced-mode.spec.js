/**
 * @sw-package inventory
 */

import { nextTick } from 'vue';
import {
    advancedModeSettings,
    createWrapper,
    registerCmsPageStoreStub,
    setupProductDetailPage,
    silenceBaselinedPageDeprecations,
} from './setup';

describe('module/sw-product/page/sw-product-detail', () => {
    let wrapper;

    let restoreConsoleError;

    beforeAll(() => {
        restoreConsoleError = silenceBaselinedPageDeprecations();
        registerCmsPageStoreStub();
    });

    beforeEach(async () => {
        wrapper = await setupProductDetailPage();
    });

    afterEach(() => {
        if (wrapper) {
            wrapper.unmount();
        }
    });

    afterAll(() => {
        restoreConsoleError();
    });

    it.deprecated('v6.8.0.0')('should show item tabs when advanced mode deactivate', async () => {
        Shopware.Store.get('swProductDetail').product = { parentId: '' };
        await wrapper.setProps({
            productId: '1234',
        });

        Shopware.Store.get('swProductDetail').advancedModeSetting = {
            value: {
                ...advancedModeSettings.value,
                advancedMode: {
                    enabled: false,
                },
            },
        };

        const tabItemClassName = [
            '.sw-product-detail__tab-variants',
            '.sw-product-detail__tab-layout',
            '.sw-product-detail__tab-seo',
            '.sw-product-detail__tab-cross-selling',
            '.sw-product-detail__tab-reviews',
        ];

        await nextTick();

        tabItemClassName.forEach((item) => {
            expect(wrapper.find(item).attributes().style).toBe('display: none;');
        });
    });

    it('should always show the correct menu, even with the defaults not matching the userConfig', async () => {
        const keys = ['general_information', 'prices', 'deliverability'];
        const mockKey = 'mock_key_without_result';
        const settings = [...keys].map((key) => {
            return {
                enabled: false,
                key,
                label: key,
                name: 'general',
            };
        });
        await flushPromises();

        settings.forEach((entry) => {
            expect(entry.enabled).toBe(!keys.includes(entry.key));
        });

        keys.forEach((key) => {
            expect(settings.some((entry) => entry.key === key)).toBe(true);
        });

        expect(settings.some((entry) => entry.key === mockKey)).toBeFalsy();
    });

    /**
     * Cards hidden while editing a product stayed hidden when creating a new one.
     * @regression
     * @see https://github.com/shopware/shopware/pull/14663
     */
    it('should reset mode settings to default when creating a new product', async () => {
        wrapper = await createWrapper(
            () => Promise.resolve([]),
            () => Promise.resolve({}),
            null,
        );

        await flushPromises();

        expect(wrapper.vm.modeSettings).toEqual([
            'general_information',
            'prices',
            'deliverability',
            'visibility_structure',
            'media',
            'labelling',
            'measurement',
            'selling_packaging',
            'properties',
            'essential_characteristics',
            'custom_fields',
        ]);
    });

    it('should load mode settings from cached user config when editing existing product', async () => {
        const mockSettings = {
            advancedMode: {
                label: 'sw-product.general.textAdvancedMode',
                enabled: true,
            },
            settings: [
                {
                    key: 'prices',
                    label: 'sw-product.detailBase.cardTitlePrices',
                    enabled: false,
                    name: 'general',
                },
            ],
        };

        Shopware.Service('userConfigService').search.mockImplementation((keys) => {
            if (keys.includes('mode.setting.advancedModeSettings')) {
                return Promise.resolve({
                    data: {
                        'mode.setting.advancedModeSettings': mockSettings,
                    },
                });
            }

            return Promise.resolve({ data: {} });
        });

        wrapper = await createWrapper(
            () => Promise.resolve([]),
            () => Promise.resolve({}),
            null,
        );

        await flushPromises();

        await wrapper.setProps({ productId: '1234' });
        await flushPromises();

        // 'prices' should be missing from modeSettings
        expect(wrapper.vm.modeSettings).toEqual([
            'general_information',
            'deliverability',
            'visibility_structure',
            'media',
            'labelling',
            'measurement',
            'selling_packaging',
            'properties',
            'essential_characteristics',
            'custom_fields',
        ]);
        expect(Shopware.Service('userConfigService').search).toHaveBeenCalledWith(['mode.setting.advancedModeSettings']);
    });
});
