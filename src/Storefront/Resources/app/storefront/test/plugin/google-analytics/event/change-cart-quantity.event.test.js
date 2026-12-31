import SessionStorage from 'src/helper/storage/session-storage.helper';
import NativeEventEmitter from 'src/helper/emitter.helper';
import ChangeCartQuantityEvent from 'src/plugin/google-analytics/events/change-cart-quantity.event';

const lineItem = ({ id = 'line-1', productId = 'product-1', sku = 'SW1', quantity, price = 10 }) => `
    <span class="hidden-line-item"
        data-id="${productId}"
        data-line-item-id="${id}"
        data-sku="${sku}"
        data-name="Test Product"
        data-quantity="${quantity}"
        data-price="${price}"
        data-brand="Test Brand"
        data-category-1="Category 1">
    </span>
`;

const cart = (...items) => `
    <form class="line-item-quantity-container" data-line-item-id="line-1"></form>
    <form class="line-item-quantity-container" data-line-item-id="line-2"></form>
    <form class="remove-form"></form>
    <div class="hidden-line-items-information" data-currency="EUR">${items.map(lineItem).join('')}</div>
`;

describe('plugin/google-analytics/events/change-cart-quantity.event', () => {
    let documentListeners;

    const loadPage = (html, { active = true } = {}) => {
        documentListeners.forEach(listener => document.removeEventListener('submit', listener));
        documentListeners = [];
        document.body.innerHTML = html;

        const event = new ChangeCartQuantityEvent();
        event.active = active;
        event.execute();

        return event;
    };

    const submit = selector => document.querySelector(selector).dispatchEvent(new Event('submit', { bubbles: true }));

    const reported = () => window.gtag.mock.calls.map(([, name, { value, items }]) => {
        return [name, items[0].item_id, items[0].quantity, value];
    });

    beforeEach(() => {
        documentListeners = [];
        const addEventListener = document.addEventListener.bind(document);
        jest.spyOn(document, 'addEventListener').mockImplementation((type, listener, options) => {
            if (type === 'submit') {
                documentListeners.push(listener);
            }
            addEventListener(type, listener, options);
        });

        SessionStorage.clear();
        window.gtag = jest.fn();
        window.PluginManager = { getPluginInstances: jest.fn(() => []) };
    });

    afterEach(() => {
        documentListeners.forEach(listener => document.removeEventListener('submit', listener));
        document.body.innerHTML = '';
        jest.restoreAllMocks();
    });

    test('supports every page', () => {
        expect(new ChangeCartQuantityEvent().supports()).toBe(true);
    });

    describe('form submit with page reload', () => {
        test('reports the added quantity as add_to_cart after the reload', () => {
            loadPage(cart({ quantity: 1 }));
            submit('[data-line-item-id="line-1"]');
            expect(window.gtag).not.toHaveBeenCalled();

            loadPage(cart({ quantity: 5, price: 9.5 }));

            expect(window.gtag).toHaveBeenCalledTimes(1);
            expect(window.gtag).toHaveBeenCalledWith('event', 'add_to_cart', {
                currency: 'EUR',
                value: 38,
                items: [{
                    item_id: 'SW1',
                    item_name: 'Test Product',
                    quantity: 4,
                    price: 9.5,
                    item_brand: 'Test Brand',
                    item_category: 'Category 1',
                }],
            });
        });

        test('reports the removed quantity as remove_from_cart after the reload', () => {
            loadPage(cart({ quantity: 5 }));
            submit('[data-line-item-id="line-1"]');
            loadPage(cart({ quantity: 2 }));

            expect(reported()).toEqual([['remove_from_cart', 'SW1', 3, 30]]);
        });

        test('reports a change once', () => {
            loadPage(cart({ quantity: 1 }));
            submit('[data-line-item-id="line-1"]');
            loadPage(cart({ quantity: 5 }));
            loadPage(cart({ quantity: 5 }));

            expect(window.gtag).toHaveBeenCalledTimes(1);
        });

        test('reports nothing when the server keeps the quantity', () => {
            loadPage(cart({ quantity: 5 }));
            submit('[data-line-item-id="line-1"]');
            loadPage(cart({ quantity: 5 }));

            expect(window.gtag).not.toHaveBeenCalled();
        });

        test('reports every line item submitted before the page reloads', () => {
            loadPage(cart({ quantity: 1 }, { id: 'line-2', sku: 'SW2', quantity: 4 }));
            submit('[data-line-item-id="line-1"]');
            submit('[data-line-item-id="line-2"]');
            loadPage(cart({ quantity: 2 }, { id: 'line-2', sku: 'SW2', quantity: 1 }));

            expect(reported()).toEqual([
                ['add_to_cart', 'SW1', 1, 10],
                ['remove_from_cart', 'SW2', 3, 30],
            ]);
        });

        test('ignores a line item the shopper did not change', () => {
            loadPage(cart({ quantity: 1 }, { id: 'line-2', sku: 'SW2', quantity: 1 }));
            submit('[data-line-item-id="line-1"]');
            loadPage(cart({ quantity: 2 }, { id: 'line-2', sku: 'SW2', quantity: 3 }));

            expect(reported()).toEqual([['add_to_cart', 'SW1', 1, 10]]);
        });

        test('ignores other forms and line items that are not a product', () => {
            loadPage(cart({ quantity: 1 }));
            submit('.remove-form');
            submit('[data-line-item-id="line-2"]');
            loadPage(cart({ quantity: 5 }));

            expect(window.gtag).not.toHaveBeenCalled();
        });

        test('leaves a line item that is gone to the remove button', () => {
            loadPage(cart({ quantity: 1 }));
            submit('[data-line-item-id="line-1"]');
            loadPage(cart());

            expect(window.gtag).not.toHaveBeenCalled();
        });

        test('forgets a change when the next page has no cart', () => {
            loadPage(cart({ quantity: 1 }));
            submit('[data-line-item-id="line-1"]');
            loadPage('');
            loadPage(cart({ quantity: 5 }));

            expect(window.gtag).not.toHaveBeenCalled();
        });

        test('ignores a stored value it cannot read', () => {
            SessionStorage.setItem('swGaPendingQuantityChanges', '{');

            expect(() => loadPage(cart({ quantity: 1 }))).not.toThrow();
            expect(window.gtag).not.toHaveBeenCalled();
        });

        test('reports nothing without consent', () => {
            loadPage(cart({ quantity: 1 })).disable();
            submit('[data-line-item-id="line-1"]');
            loadPage(cart({ quantity: 5 }));

            submit('[data-line-item-id="line-1"]');
            loadPage(cart({ quantity: 6 }), { active: false });

            expect(window.gtag).not.toHaveBeenCalled();
        });
    });

    describe('off-canvas cart', () => {
        let emitter;
        let form;

        const request = (requestForm = form) => emitter.publish('beforeFireRequest', { form: requestForm });
        const respond = (...items) => emitter.publish('offCanvasOpened', { response: cart(...items) });

        beforeEach(() => {
            const el = document.createElement('div');
            emitter = new NativeEventEmitter(el);
            window.PluginManager.getPluginInstances.mockImplementation(name => {
                return name === 'OffCanvasCart' ? [{ el, $emitter: emitter }] : [];
            });

            form = document.createElement('form');
            form.dataset.lineItemId = 'line-1';
        });

        test('reports the difference of each change', () => {
            loadPage('');
            respond({ quantity: 1 });
            request();
            respond({ quantity: 5 });
            request();
            respond({ quantity: 2 });

            expect(reported()).toEqual([
                ['add_to_cart', 'SW1', 4, 40],
                ['remove_from_cart', 'SW1', 3, 30],
            ]);
        });

        test('leaves a product added from the page to its own add_to_cart', () => {
            loadPage('');
            respond({ quantity: 1 });
            request();
            respond({ quantity: 2 });
            window.gtag.mockClear();

            respond({ quantity: 3 });

            expect(window.gtag).not.toHaveBeenCalled();
        });

        test('leaves a product added after a failed change to its own add_to_cart', () => {
            loadPage('<form data-add-to-cart="true"></form>');
            respond({ quantity: 1 });
            request();

            submit('[data-add-to-cart]');
            respond({ quantity: 2 });

            expect(window.gtag).not.toHaveBeenCalled();
        });

        test('ignores requests that change no quantity', () => {
            loadPage('');
            respond({ quantity: 1 });
            request(document.createElement('form'));
            respond({ quantity: 2 });
            emitter.publish('beforeFireRequest');
            respond({ quantity: 3 });

            expect(window.gtag).not.toHaveBeenCalled();
        });

        test('compares a change on the page behind with the newer off-canvas cart', () => {
            loadPage(cart({ quantity: 1 }));
            respond({ quantity: 1 });
            request();
            respond({ quantity: 5 });
            window.gtag.mockClear();

            submit('[data-line-item-id="line-1"]');
            loadPage(cart({ quantity: 2 }));

            expect(reported()).toEqual([['remove_from_cart', 'SW1', 3, 30]]);
        });

        test('reports a change on the next page when the shopper leaves before the response', () => {
            loadPage('');
            respond({ quantity: 1 });
            request();
            loadPage(cart({ quantity: 5 }));

            expect(reported()).toEqual([['add_to_cart', 'SW1', 4, 40]]);
        });

        test('reports only changes made with consent', () => {
            const event = loadPage('');
            respond({ quantity: 1 });
            request();
            event.disable();
            respond({ quantity: 5 });
            request();
            event.enable();
            respond({ quantity: 6 });
            expect(window.gtag).not.toHaveBeenCalled();

            request();
            respond({ quantity: 8 });

            expect(reported()).toEqual([['add_to_cart', 'SW1', 2, 20]]);
        });
    });
});
