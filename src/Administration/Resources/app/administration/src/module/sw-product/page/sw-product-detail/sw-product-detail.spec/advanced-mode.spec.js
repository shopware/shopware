/**
 * @sw-package inventory
 */

import { nextTick } from 'vue';
import { deprecations } from 'test/_helper_/deprecations';
import { createWrapper, registerCmsPageStoreStub, setupProductDetailPage, silenceBaselinedPageDeprecations } from './setup';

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

    /**
     * The advanced mode switch is gone, so a stored advanced mode setting that is off must not hide anything.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14272
     * @deprecated tag:v6.8.0 - Test will be removed together with the `advancedModeSetting` store state.
     */
    it.deprecated('v6.8.0.0')('shows all tabs although the stored advanced mode setting is off', async () => {
        Shopware.Store.get('swProductDetail').product = { parentId: '' };
        await wrapper.setProps({
            productId: '1234',
        });

        Shopware.Store.get('swProductDetail').advancedModeSetting = {
            value: { advancedMode: { enabled: false } },
        };
        await nextTick();

        [
            '.sw-product-detail__tab-advanced-prices',
            '.sw-product-detail__tab-variants',
            '.sw-product-detail__tab-layout',
            '.sw-product-detail__tab-seo',
            '.sw-product-detail__tab-cross-selling',
            '.sw-product-detail__tab-reviews',
        ].forEach((item) => {
            expect(wrapper.get(item).attributes().style).toBeFalsy();
        });
    });

    /**
     * @characterization
     * @deprecated tag:v6.9.0 - Test will be removed together with `modeSettings`.
     */
    it.deprecated('v6.9.0.0')('reports `modeSettings` as deprecated', () => {
        // eslint-disable-next-line sw-test-rules/no-vm-access -- reading the deprecated computed directly is what reports it
        expect(wrapper.vm.modeSettings).toEqual(Shopware.Store.get('swProductDetail').modeSettings);

        expect(deprecations).toHaveTriggered(
            'sw-product-detail.modeSettings is deprecated. Will be removed without replacement.',
        );
    });

    /**
     * @characterization
     * @deprecated tag:v6.8.0 - Test will be removed together with `showModeSetting` and `advanceModeEnabled`.
     */
    it.deprecated('v6.8.0.0')('reports `showModeSetting` and `advanceModeEnabled` as deprecated', () => {
        /* eslint-disable sw-test-rules/no-vm-access -- reading the deprecated computeds directly is what reports them */
        expect(wrapper.vm.showModeSetting).toBe(true);
        expect(wrapper.vm.advanceModeEnabled).toBe(true);
        /* eslint-enable sw-test-rules/no-vm-access */

        expect(deprecations).toHaveTriggered(
            'sw-product-detail.showModeSetting is deprecated. Will be removed without replacement.',
        );
        expect(deprecations).toHaveTriggered(
            'sw-product-detail.advanceModeEnabled is deprecated. Will be removed without replacement.',
        );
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
     * @deprecated tag:v6.8.0 - Test will be removed together with `initAdvancedModeSettings()` and the `modeSettings` store state.
     */
    it.deprecated('v6.8.0.0')('should reset mode settings to default when creating a new product', async () => {
        wrapper = await createWrapper(
            () => Promise.resolve([]),
            () => Promise.resolve({}),
            null,
        );

        await flushPromises();

        expect(Shopware.Store.get('swProductDetail').modeSettings).toEqual([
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

    /**
     * @characterization
     * @deprecated tag:v6.8.0 - Test will be removed together with `getAdvancedModeSetting()` and the `modeSettings` store state.
     */
    it.deprecated('v6.8.0.0')(
        'should load mode settings from cached user config when editing existing product',
        async () => {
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
            expect(Shopware.Store.get('swProductDetail').modeSettings).toEqual([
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
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('loads no advanced mode user config when a product opens', async () => {
        await wrapper.setProps({ productId: '1234' });
        await flushPromises();

        expect(Shopware.Service('userConfigService').search).not.toHaveBeenCalledWith(['mode.setting.advancedModeSettings']);
    });

    describe('core use of the deprecated advanced mode members', () => {
        const advancedModeMessages = [
            'sw-product-detail.initAdvancedModeSettings() is deprecated.',
            'sw-product-detail.createUserModeSetting() is deprecated.',
            'sw-product-detail.getAdvancedModeDefaultSetting() is deprecated.',
            'sw-product-detail.getAdvancedModeSetting() is deprecated.',
            'sw-product-detail.changeModeSettings() is deprecated.',
            'sw-product-detail.advancedModeSetting is deprecated.',
            'sw-product-detail.getModeSettingGeneralTab is deprecated.',
            'sw-product-detail.getModeSettingSpecificationsTab is deprecated.',
        ];

        afterEach(() => {
            Shopware.Component.getOverrideRegistry().delete('sw-product-detail');
        });

        /**
         * @characterization
         * @deprecated tag:v6.8.0 - Test will be removed together with the advanced mode members.
         */
        it.deprecated('v6.8.0.0')('runs overrides of the advanced mode members without reporting them', async () => {
            Shopware.Feature.silence('V6_8_0_0', () => {
                Shopware.Component.override('sw-product-detail', {
                    computed: {
                        getModeSettingGeneralTab() {
                            return [{ key: 'override_card', label: 'override', enabled: true, name: 'general' }];
                        },
                    },
                    methods: {
                        createUserModeSetting() {
                            return { key: 'mode.setting.advancedModeSettings', userId: 'override-user' };
                        },
                    },
                });
            });
            Shopware.Service('userConfigService').search.mockResolvedValue({
                data: { 'mode.setting.advancedModeSettings': { advancedMode: { enabled: true }, settings: [] } },
            });

            wrapper.unmount();
            wrapper = await createWrapper();
            await flushPromises();

            const store = Shopware.Store.get('swProductDetail');
            expect(store.advancedModeSetting.userId).toBe('override-user');
            expect(store.modeSettings).toContain('override_card');
            advancedModeMessages.forEach((message) => {
                expect(deprecations).not.toHaveTriggered(message);
            });
        });

        /**
         * @characterization
         * @deprecated tag:v6.8.0 - Test will be removed together with `showModeSetting`.
         */
        it.deprecated('v6.8.0.0')('hides the tabs that an override of `showModeSetting` hides', async () => {
            Shopware.Feature.silence('V6_8_0_0', () => {
                Shopware.Component.override('sw-product-detail', {
                    computed: {
                        showModeSetting() {
                            return false;
                        },
                    },
                });
            });

            wrapper.unmount();
            wrapper = await createWrapper();
            await flushPromises();

            [
                '.sw-product-detail__tab-advanced-prices',
                '.sw-product-detail__tab-variants',
                '.sw-product-detail__tab-layout',
                '.sw-product-detail__tab-seo',
                '.sw-product-detail__tab-cross-selling',
                '.sw-product-detail__tab-reviews',
            ].forEach((item) => {
                expect(wrapper.get(item).attributes().style).toBe('display: none;');
            });
            expect(wrapper.get('.sw-product-detail__tab-general').attributes().style).toBeFalsy();
        });
    });
});
