/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';

function publishedIds(): unknown {
    return Shopware.ExtensionAPI.getPublishedDataSets().find((dataSet) => dataSet.id === 'sw-nexus-selection__ids')?.data;
}

async function createWrapper(selectedIds: string[]) {
    return mount(await wrapTestComponent('sw-nexus-selection', { sync: true }), {
        props: { selectedIds },
    });
}

describe('module/sw-nexus/component/sw-nexus-selection', () => {
    let wrapper: Awaited<ReturnType<typeof createWrapper>> | undefined;

    beforeEach(() => {
        jest.useFakeTimers();
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = undefined;
        jest.useRealTimers();
    });

    /** @characterization */
    it('should render nothing', async () => {
        wrapper = await createWrapper(['product-1']);

        expect(wrapper.html()).toBe('');
    });

    /** @characterization */
    it('should publish the selected ids and keep them in sync', async () => {
        wrapper = await createWrapper(['product-1']);
        jest.runOnlyPendingTimers();

        expect(publishedIds()).toEqual(['product-1']);

        await wrapper.setProps({ selectedIds: ['product-1', 'product-2'] } as Record<string, unknown>);
        jest.runOnlyPendingTimers();

        expect(publishedIds()).toEqual(['product-1', 'product-2']);
    });

    /** @characterization */
    it('should stop publishing once the list is left', async () => {
        wrapper = await createWrapper(['product-1']);
        jest.runOnlyPendingTimers();

        wrapper.unmount();
        wrapper = undefined;

        expect(publishedIds()).toBeUndefined();
    });
});
