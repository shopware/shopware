import { afterEach, describe, expect, it, vi } from 'vitest';
// Import order is load-bearing: this module's side effect installs the `globalThis.ShopwareComponent`
// that the component below extends as a bare global while its own module is evaluated.
import { Shopware } from 'shopware';
import { mount } from 'shopware-test-utils';
import FilterSorting from './Sorting';

function createSorting() {
    const el = document.createElement('select');
    el.innerHTML = '<option value="name-asc" selected></option><option value="price-desc"></option>';
    document.body.append(el);

    const component = mount(FilterSorting, el, { elementId: 'listing' });

    return { component, el };
}

function select(el, value) {
    el.value = value;
    el.dispatchEvent(new Event('change', { bubbles: true }));
}

describe('Sw:Product:Sorting', () => {
    afterEach(() => {
        vi.clearAllMocks();
        document.body.replaceChildren();
    });

    it('reports the selected sorting together with its listing', () => {
        const { component, el } = createSorting();

        select(el, 'price-desc');

        expect(Shopware.emit).toHaveBeenCalledWith('FilterSorting:Change', { elementId: 'listing', sorting: 'price-desc' });

        component.destroy();
    });

    it('stops reporting the sorting when destroyed', () => {
        const { component, el } = createSorting();

        component.destroy();
        select(el, 'price-desc');

        expect(Shopware.emit).not.toHaveBeenCalled();
    });
});
