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

    // @deprecated tag:v6.8.0 - Test will be removed together with the `sw-tabs` branch of the page.
    it.deprecated('v6.8.0.0')('should show item tabs', async () => {
        await wrapper.setProps({
            productId: '1234',
        });
        const tabItemClassName = [
            '.sw-product-detail__tab-advanced-prices',
            '.sw-product-detail__tab-variants',
            '.sw-product-detail__tab-layout',
            '.sw-product-detail__tab-seo',
            '.sw-product-detail__tab-cross-selling',
            '.sw-product-detail__tab-reviews',
        ];

        await nextTick();

        tabItemClassName.forEach((item) => {
            expect(wrapper.find(item).exists()).toBe(true);
        });
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with the `sw-tabs` branch of the page.
    it.deprecated('v6.8.0.0')('should render the fallback tabs branch while the major feature flag is inactive', () => {
        const tabs = wrapper.getComponent({ name: 'sw-tabs' });

        expect(tabs.props('positionIdentifier')).toBe('sw-product-detail');
        expect(wrapper.findComponent({ name: 'mt-tabs' }).exists()).toBe(false);
    });

    it.activeFeatureFlags(['v6.8.0.0'])(
        'should render meteor route tabs when the major feature flag is active',
        async () => {
            await flushPromises();

            Shopware.Store.get('swProductDetail').product = { parentId: null };
            Shopware.Store.get('swProductDetail').advancedModeSetting = advancedModeSettings;

            await nextTick();

            const tabs = wrapper.getComponent({ name: 'mt-tabs' });
            const items = tabs.props('items');

            expect(tabs.props('positionIdentifier')).toBe('sw-product-detail');
            expect(tabs.props('defaultItem')).toBe('sw.product.detail.base');
            expect(items.map(({ label, name }) => ({ label, name }))).toEqual([
                {
                    label: 'sw-product.detail.tabGeneral',
                    name: 'sw.product.detail.base',
                },
                {
                    label: 'sw-product.detail.tabSpecifications',
                    name: 'sw.product.detail.specifications',
                },
                {
                    label: 'sw-product.detail.tabAdvancedPrices',
                    name: 'sw.product.detail.prices',
                },
                {
                    label: 'sw-product.detail.tabVariation',
                    name: 'sw.product.detail.variants',
                },
                {
                    label: 'sw-product.detail.tabLayout',
                    name: 'sw.product.detail.layout',
                },
                {
                    label: 'sw-product.detail.tabSeo',
                    name: 'sw.product.detail.seo',
                },
                {
                    label: 'sw-product.detail.tabCrossSelling',
                    name: 'sw.product.detail.crossSelling',
                },
                {
                    label: 'sw-product.detail.tabReviews',
                    name: 'sw.product.detail.reviews',
                },
            ]);
            expect(wrapper.findComponent({ name: 'sw-tabs' }).exists()).toBe(false);
            expect(wrapper.find('.sw-product-detail__tab-general').exists()).toBe(false);
        },
    );

    it.activeFeatureFlags(['v6.8.0.0'])('should show the layout meteor tab for variant products', async () => {
        await flushPromises();

        Shopware.Store.get('swProductDetail').product = { parentId: 'parent-id' };
        Shopware.Store.get('swProductDetail').advancedModeSetting = advancedModeSettings;

        await nextTick();

        const tabNames = wrapper
            .getComponent({ name: 'mt-tabs' })
            .props('items')
            .map((item) => item.name);

        expect(tabNames).toContain('sw.product.detail.prices');
        expect(tabNames).toContain('sw.product.detail.layout');
        expect(tabNames).toContain('sw.product.detail.seo');
        expect(tabNames).not.toContain('sw.product.detail.variants');
    });

    it.activeFeatureFlags(['v6.8.0.0'])('should navigate when a meteor route tab is selected', async () => {
        const routerPush = jest.fn();

        wrapper.unmount();
        wrapper = await createWrapper(undefined, undefined, '1234', { routerPush });
        await flushPromises();

        Shopware.Store.get('swProductDetail').product = { parentId: null };
        Shopware.Store.get('swProductDetail').advancedModeSetting = advancedModeSettings;

        await nextTick();

        const pricesTab = wrapper
            .getComponent({ name: 'mt-tabs' })
            .props('items')
            .find((item) => item.name === 'sw.product.detail.prices');

        pricesTab.onClick();

        expect(routerPush).toHaveBeenCalledWith({
            name: 'sw.product.detail.prices',
            params: { id: '1234' },
        });
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with the `sw-tabs` branch of the page.
    it.deprecated('v6.8.0.0')('should show Advance mode setting on the variant product page', async () => {
        await flushPromises();
        Shopware.Store.get('swProductDetail').product = {
            ...Shopware.Store.get('swProductDetail').product,
            parentId: 'parent-id',
        };

        await wrapper.setProps({
            productId: '1234',
        });

        const contextButton = wrapper.find('.sw-product-settings-mode');
        expect(contextButton.exists()).toBeFalsy();

        const visibleTabItem = [
            '.sw-product-detail__tab-layout',
            '.sw-product-detail__tab-seo',
            '.sw-product-detail__tab-cross-selling',
            '.sw-product-detail__tab-reviews',
        ];

        const invisibleTabItem = ['.sw-product-detail__tab-variants'];

        visibleTabItem.forEach((item) => {
            expect(wrapper.find(item).attributes().style).toBeFalsy();
        });

        invisibleTabItem.forEach((item) => {
            expect(wrapper.find(item).attributes().style).toBe('display: none;');
        });
    });
});
