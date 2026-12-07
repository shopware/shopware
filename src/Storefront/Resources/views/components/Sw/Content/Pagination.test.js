import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
// Import order is load-bearing: this module's side effect installs the `globalThis.ShopwareComponent`
// that the component below extends as a bare global while its own module is evaluated.
import { Shopware } from 'shopware';
import Pagination from './Pagination';

function createPagination(options = {}) {
    const el = document.createElement('nav');
    el.innerHTML = `
        <ul>
            <li class="page-item page-1 active"><a href="#" data-page="1">1</a></li>
            <li class="page-item page-2"><a href="#" data-page="2"><span>2</span></a></li>
        </ul>
    `;
    document.body.append(el);

    // The `ShopwareComponent` test double does not call `init()` from its constructor.
    const component = new Pagination(el, { elementId: 'listing', scope: 'product', ...options });
    component.init();

    return { component, el };
}

describe('Sw:Content:Pagination', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    afterEach(() => {
        document.body.replaceChildren();
        Shopware.emitInterception.mockImplementation((_eventName, payload) => payload);
    });

    it('reports the selected page together with the element it belongs to', () => {
        const { component, el } = createPagination();

        const notPrevented = el.querySelector('[data-page="2"] span').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));

        expect(notPrevented).toBe(false);
        expect(Shopware.emitInterception).toHaveBeenCalledWith('Pagination:PreChange', { elementId: 'listing', scope: 'product', page: 2 });
        expect(Shopware.emit).toHaveBeenCalledWith('Pagination:Change', { elementId: 'listing', scope: 'product', page: 2 });
        expect(el.querySelector('.page-2').classList.contains('active')).toBe(true);
        expect(el.querySelector('.page-1').classList.contains('active')).toBe(false);

        component.destroy();
    });

    it('lets an interceptor change the page', () => {
        const { component, el } = createPagination();
        Shopware.emitInterception.mockImplementationOnce((_eventName, payload) => ({ ...payload, page: 1 }));

        el.querySelector('[data-page="2"]').click();

        expect(Shopware.emit).toHaveBeenCalledWith('Pagination:Change', { elementId: 'listing', scope: 'product', page: 1 });

        component.destroy();
    });

    it('follows the link when configured to use it', () => {
        const { component, el } = createPagination({ useHref: true });

        const notPrevented = el.querySelector('[data-page="2"]').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));

        expect(notPrevented).toBe(true);

        component.destroy();
    });

    it('stops reporting pages when destroyed', () => {
        const { component, el } = createPagination();

        component.destroy();
        el.querySelector('[data-page="2"]').click();

        expect(Shopware.emit).not.toHaveBeenCalled();
    });
});
