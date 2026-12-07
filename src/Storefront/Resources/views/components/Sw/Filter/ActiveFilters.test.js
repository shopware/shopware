import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
// Import order is load-bearing: this module's side effect installs the `globalThis.ShopwareComponent`
// that the components below extend as a bare global while their own module is evaluated.
import { Shopware } from 'shopware';
import ActiveFilters from './ActiveFilters';
import FilterItem from './Item';

function listener(eventName) {
    return Shopware.on.mock.calls.find(([name]) => name === eventName)[1];
}

function createActiveFilters() {
    const el = document.createElement('div');
    el.innerHTML = '<button class="sw-active-filters__btn-reset-all is--hidden"></button>';
    document.body.append(el);

    // The `ShopwareComponent` test double does not call `init()` from its constructor.
    const component = new ActiveFilters(el);
    component.init();

    return { component, el };
}

describe('Sw:Filter:ActiveFilters', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    afterEach(() => {
        document.body.replaceChildren();
    });

    it('removes an active filter with a single click', () => {
        const { component, el } = createActiveFilters();
        listener('Filter:Change')({ paramName: 'manufacturer', value: true, label: 'Acme', option: 'acme' });
        const activeFilter = el.querySelector('.sw-active-filter__item');

        activeFilter.click();

        expect(el.querySelector('.sw-active-filter__item')).toBeNull();
        expect(Shopware.emit).toHaveBeenCalledWith('Filter:Remove', { paramName: 'manufacturer', option: 'acme' });

        Shopware.emit.mockClear();
        activeFilter.click();

        expect(Shopware.emit).not.toHaveBeenCalled();

        component.destroy();
    });

    it('reports resetting all filters with an object payload', () => {
        const { component, el } = createActiveFilters();
        listener('Filter:Init')({ paramName: 'shipping-free', value: true, label: 'Free shipping' });

        el.querySelector('.sw-active-filters__btn-reset-all').click();

        expect(Shopware.emit).toHaveBeenCalledWith('Filter:Remove', { paramName: 'shipping-free', option: undefined });
        expect(Shopware.emit).toHaveBeenCalledWith('Filter:ResetAll', {});

        component.destroy();
    });

    it('stops listening to the bus and the reset button when destroyed', () => {
        const { component, el } = createActiveFilters();
        const onFilterChange = listener('Filter:Change');
        const onFilterInit = listener('Filter:Init');

        component.destroy();
        el.querySelector('.sw-active-filters__btn-reset-all').click();

        expect(Shopware.off).toHaveBeenCalledWith('Filter:Change', onFilterChange);
        expect(Shopware.off).toHaveBeenCalledWith('Filter:Init', onFilterInit);
        expect(Shopware.emit).not.toHaveBeenCalled();
    });
});

describe('Sw:Filter:Item', () => {
    it('stops updating its badge when destroyed', () => {
        const el = document.createElement('div');
        el.innerHTML = '<div class="sw-filter"></div><span class="sw-filter-item__count is--hidden"></span>';
        const component = new FilterItem(el);
        component.init();
        const updateBadge = (content) => el.querySelector('.sw-filter').dispatchEvent(new CustomEvent('Filter:UpdateBadge', { detail: { content } }));

        updateBadge('2');
        expect(el.querySelector('.sw-filter-item__count').textContent).toBe('2');

        component.destroy();
        updateBadge('3');

        expect(el.querySelector('.sw-filter-item__count').textContent).toBe('2');
    });
});
