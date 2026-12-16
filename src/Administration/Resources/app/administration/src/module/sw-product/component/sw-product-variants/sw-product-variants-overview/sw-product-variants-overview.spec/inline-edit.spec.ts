/**
 * @sw-package inventory
 */
import type { VueWrapper } from '@vue/test-utils';
import { copilot, mountVariantsOverview, openParentProduct } from './fixtures';

type Variant = { id: string; stock: number; productNumber: string; options: never[] };

// The variant as the server has it; every search returns a fresh copy.
let serverVariant: Variant;

// Opens the variants in the real data grid; the server has the variant with a stock of 5.
async function openVariants() {
    serverVariant = { id: 'variant-id', stock: 5, productNumber: 'SW-1', options: [] };
    const repository = {
        search: jest.fn(() => Promise.resolve(Object.assign([{ ...serverVariant }], { total: 1 }))),
        hasChanges: jest.fn(() => true),
        // The merchant's save writes only the field they edited.
        save: jest.fn(({ stock }: Variant) => {
            serverVariant = { ...serverVariant, stock };
            return Promise.resolve();
        }),
    };
    const grid = await wrapTestComponent('sw-data-grid', { sync: true });

    return {
        wrapper: await mountVariantsOverview(repository, { stubs: { 'sw-data-grid': grid, 'mt-base-field': false } }),
        repository,
    };
}

function cell(wrapper: VueWrapper, property: string) {
    return wrapper.get(`.sw-data-grid__body .sw-data-grid__cell--${property}`);
}

function stockCell(wrapper: VueWrapper) {
    return cell(wrapper, 'stock');
}

// While the variants load, the grid shows its loader instead of the rows.
function showsVariants(wrapper: VueWrapper): boolean {
    return wrapper.find('.sw-data-grid__body .sw-data-grid__cell--stock').exists();
}

async function openStockEdit(wrapper: VueWrapper): Promise<void> {
    await stockCell(wrapper).trigger('dblclick');
}

async function editStock(wrapper: VueWrapper, stock: number): Promise<void> {
    await openStockEdit(wrapper);
    const input = stockCell(wrapper).get('input');
    await input.setValue(String(stock));
    await input.trigger('change');
}

async function closeInlineEdit(wrapper: VueWrapper, action: 'save' | 'cancel'): Promise<void> {
    await wrapper.get(`.sw-data-grid__inline-edit-${action}`).trigger('click');
    await flushPromises();
}

async function appChangesVariant(change: Partial<Variant>): Promise<void> {
    serverVariant = { ...serverVariant, ...change };
    Shopware.Service('entityChangeService').publish(
        [{ entity: 'product', ids: ['variant-id'], operation: 'upsert' }],
        copilot,
    );
    await flushPromises();
}

describe('src/module/sw-product/component/sw-product-variants/sw-product-variants-overview inline edit', () => {
    beforeEach(() => {
        openParentProduct();
        Object.assign(global, { activeAclRoles: ['product.editor'] });
    });

    /** @characterization */
    it('should show the change of the app right away while no inline edit is open', async () => {
        const { wrapper } = await openVariants();

        await appChangesVariant({ stock: 3 });

        expect(stockCell(wrapper).text()).toBe('3');
    });

    /** @characterization */
    it('should keep the typed stock in the open inline edit when an app changes the variant', async () => {
        const { wrapper } = await openVariants();
        await editStock(wrapper, 7);

        await appChangesVariant({ stock: 3 });

        expect(stockCell(wrapper).get<HTMLInputElement>('input').element.value).toBe('7');
    });

    /** @characterization */
    it('should show the change of the app right away once the variants no longer show the edited variant', async () => {
        const { wrapper } = await openVariants();
        await editStock(wrapper, 7);
        serverVariant = { id: 'digital-variant-id', stock: 5, productNumber: 'SW-2', options: [] };
        await wrapper.setProps({ productType: 'digital' } as object);
        await flushPromises();

        await appChangesVariant({ stock: 3 });

        expect(stockCell(wrapper).text()).toBe('3');
    });

    /** @characterization */
    it('should show the change of the app that arrives while the variants load without the edited variant', async () => {
        const { wrapper, repository } = await openVariants();
        await editStock(wrapper, 7);
        serverVariant = { id: 'digital-variant-id', stock: 5, productNumber: 'SW-2', options: [] };
        let endLoad = () => {};
        repository.search.mockImplementationOnce(() => {
            const rows = Object.assign([{ ...serverVariant }], { total: 1 });
            return new Promise((resolve) => {
                endLoad = () => resolve(rows);
            });
        });
        await wrapper.setProps({ productType: 'digital' } as object);
        await appChangesVariant({ stock: 3 });

        endLoad();
        await flushPromises();

        expect(stockCell(wrapper).text()).toBe('3');
    });

    /** @characterization */
    it('should show the variant as the server has it after the merchant cancels the inline edit', async () => {
        const { wrapper } = await openVariants();
        await editStock(wrapper, 7);
        await appChangesVariant({ stock: 3 });

        await closeInlineEdit(wrapper, 'cancel');

        expect(stockCell(wrapper).text()).toBe('3');
    });

    /** @characterization */
    it('should show the change of the app after the merchant saves the inline edit', async () => {
        const { wrapper } = await openVariants();
        await editStock(wrapper, 7);
        await appChangesVariant({ productNumber: 'SW-1-COPILOT' });

        await closeInlineEdit(wrapper, 'save');

        expect(cell(wrapper, 'productNumber').text()).toBe('SW-1-COPILOT');
    });

    /** @characterization */
    it('should show the variant as the server has it after the merchant saves the inline edit without changes', async () => {
        const { wrapper, repository } = await openVariants();
        repository.hasChanges.mockReturnValue(false);
        await openStockEdit(wrapper);
        await appChangesVariant({ stock: 3 });

        await closeInlineEdit(wrapper, 'save');

        expect(stockCell(wrapper).text()).toBe('3');
    });

    /** @characterization */
    it('should keep showing the variants without a loader after the merchant saves the inline edit without changes', async () => {
        const { wrapper, repository } = await openVariants();
        repository.hasChanges.mockReturnValue(false);
        repository.search.mockReturnValue(new Promise<never>(() => {}));
        await openStockEdit(wrapper);

        await closeInlineEdit(wrapper, 'save');

        expect(showsVariants(wrapper)).toBe(true);
    });

    /** @characterization */
    it('should not reload the variants on a later save without changes once a cancel showed the app change', async () => {
        const { wrapper, repository } = await openVariants();
        repository.hasChanges.mockReturnValue(false);
        await openStockEdit(wrapper);
        await appChangesVariant({ stock: 3 });
        await closeInlineEdit(wrapper, 'cancel');
        repository.search.mockReturnValue(new Promise<never>(() => {}));
        await openStockEdit(wrapper);

        await closeInlineEdit(wrapper, 'save');

        expect(showsVariants(wrapper)).toBe(true);
    });
});
