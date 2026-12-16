/**
 * @sw-package inventory
 */
import { shallowMount } from '@vue/test-utils';

function publishedData(id: string) {
    return Shopware.ExtensionAPI.getPublishedDataSets().find((dataSet) => dataSet.id === id)?.data;
}

async function createWrapper() {
    const component = await wrapTestComponent('sw-product-list', { sync: true });

    return shallowMount(component, {
        global: {
            stubs: {
                'sw-page': { template: '<div><slot name="smart-bar-actions" /></div>' },
                'sw-button-group': { template: '<div><slot /></div>' },
                'sw-context-button': { template: '<div><slot /></div>' },
                'sw-nexus-selection': await wrapTestComponent('sw-nexus-selection', { sync: true }),
            },
            mocks: { $route: { name: 'sw.product.index', query: {} } },
            provide: {
                repositoryFactory: {},
                numberRangeService: {},
                searchRankingService: {},
                filterFactory: {},
            },
        },
    });
}

describe('module/sw-product/page/sw-product-list Nexus entry points', () => {
    let wrapper: ReturnType<typeof shallowMount>;

    beforeEach(() => {
        jest.useFakeTimers();
    });

    afterEach(() => {
        wrapper?.unmount();
        jest.useRealTimers();
    });

    /** @characterization */
    it('should place the low-stock alert and PIM sync entry points in the add product menu', async () => {
        wrapper = await createWrapper();

        const entryPoints = wrapper.findAll('sw-nexus-entry-point');

        expect(entryPoints.map((entryPoint) => entryPoint.attributes('entry-point'))).toEqual([
            'low-stock-alert',
            'pim-sync',
        ]);
        entryPoints.forEach((entryPoint) => {
            expect(entryPoint.attributes('variant')).toBe('context-menu-item');
            expect(entryPoint.attributes('required-privilege')).toBe('product.editor');
        });
    });

    /** @characterization */
    it('should publish the ids of the selected products', async () => {
        wrapper = await createWrapper();
        jest.runOnlyPendingTimers();

        expect(publishedData('sw-nexus-selection__ids')).toEqual([]);

        await wrapper.setData({
            selection: {
                'product-1': { id: 'product-1' },
                'product-2': { id: 'product-2' },
            },
        });
        jest.runOnlyPendingTimers();

        expect(publishedData('sw-nexus-selection__ids')).toEqual(['product-1', 'product-2']);
    });
});
