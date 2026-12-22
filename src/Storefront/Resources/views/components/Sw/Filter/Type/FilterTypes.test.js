import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
// Import order is load-bearing: this module's side effect installs the `globalThis.ShopwareComponent`
// that the components below extend as a bare global while their own module is evaluated.
import { Shopware, ShopwareComponent as ShopwareComponentDouble } from 'shopware';
import { mount } from 'shopware-test-utils';
import BooleanFilter from './BooleanFilter';
import MultiSelectFilter from './MultiSelectFilter';
import RangeFilter from './RangeFilter';
import RatingFilter from './RatingFilter';
// Imported after the components, so they still extend the test double; only its `debounce()` is used.
import ShopwareComponent from 'src/component-system/component';

const filters = {
    BooleanFilter: {
        component: BooleanFilter,
        markup: '<input type="checkbox" class="sw-boolean-filter__input" id="shipping-free" name="shipping-free"><label for="shipping-free">Free shipping</label>',
        change: (el) => {
            const input = el.querySelector('input');
            input.checked = true;
            input.dispatchEvent(new Event('change'));
        },
    },
    MultiSelectFilter: {
        component: MultiSelectFilter,
        markup: `
            <input class="sw-multi-select-filter__search">
            <div class="sw-multi-select-filter__list-item">
                <input type="checkbox" class="sw-multi-select-filter__list-item-checkbox" id="acme" name="manufacturer" value="acme">
                <label for="acme">Acme</label>
            </div>
        `,
        change: (el) => {
            const input = el.querySelector('.sw-multi-select-filter__list-item-checkbox');
            input.checked = true;
            input.dispatchEvent(new Event('change'));
        },
    },
    RangeFilter: {
        component: RangeFilter,
        markup: '<input class="sw-range-filter__min-input" name="min-price"><input class="sw-range-filter__max-input" name="max-price">',
        change: (el) => {
            const input = el.querySelector('.sw-range-filter__min-input');
            input.value = '10';
            input.dispatchEvent(new Event('input'));
        },
    },
    RatingFilter: {
        component: RatingFilter,
        markup: '<input type="radio" name="rating" value="4">',
        change: (el) => {
            const input = el.querySelector('input');
            input.checked = true;
            input.dispatchEvent(new Event('change'));
        },
    },
};

function createFilter(name) {
    const { component: Component, markup } = filters[name];
    const el = document.createElement('div');
    el.innerHTML = markup;
    document.body.append(el);

    const component = mount(Component, el);

    return { component, el };
}

function filterChanges() {
    return Shopware.emit.mock.calls.filter(([eventName]) => eventName === 'Filter:Change');
}

describe('Sw:Filter:Type', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        vi.useFakeTimers();
        window.location.search = '';
        // The test double's `debounce()` calls at once; the real one keeps the delay of the range filter.
        vi.spyOn(ShopwareComponentDouble.prototype, 'debounce').mockImplementation(ShopwareComponent.prototype.debounce);
    });

    afterEach(() => {
        vi.restoreAllMocks();
        vi.useRealTimers();
        document.body.replaceChildren();
    });

    it.each(Object.keys(filters))('%s stops listening to its controls and the bus when destroyed', (name) => {
        const { component, el } = createFilter(name);
        const registered = Shopware.on.mock.calls.filter(([eventName]) => eventName.startsWith('Filter:Remove:'));

        filters[name].change(el);
        vi.runAllTimers();
        expect(filterChanges()).toHaveLength(1);

        component.destroy();
        filters[name].change(el);
        vi.runAllTimers();

        expect(filterChanges()).toHaveLength(1);
        expect(registered.length).toBeGreaterThan(0);
        registered.forEach(([eventName, callback]) => {
            expect(Shopware.off).toHaveBeenCalledWith(eventName, callback);
        });
    });

    it('reports a range once the customer stopped typing', () => {
        const { component, el } = createFilter('RangeFilter');

        filters.RangeFilter.change(el);
        vi.advanceTimersByTime(399);

        expect(filterChanges()).toHaveLength(0);

        vi.advanceTimersByTime(1);

        expect(filterChanges()).toHaveLength(1);
        component.destroy();
    });

    it('reports a search in the options of a multi-select filter together with the filter', () => {
        const { component, el } = createFilter('MultiSelectFilter');
        const search = el.querySelector('.sw-multi-select-filter__search');

        search.value = 'ac';
        search.dispatchEvent(new Event('input'));

        expect(Shopware.emitInterception).toHaveBeenCalledWith('MultiSelectFilter:PreSearch', { paramName: 'manufacturer', searchTerm: 'ac' });
        expect(Shopware.emit).toHaveBeenCalledWith('MultiSelectFilter:Search', { paramName: 'manufacturer', searchTerm: 'ac' });

        component.destroy();
    });
});
