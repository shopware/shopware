import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Shopware } from 'shopware';
import BuyButton from './BuyButton';

const formMarkup = `
    <form id="product-buy-form-1" action="/checkout/line-item/add" data-component="Sw:Product:BuyButton">
        <input type="hidden" name="redirectTo" value="frontend.detail.page">
        <input type="hidden" name="lineItems[1][id]" value="1">
        <input type="hidden" name="lineItems[1][quantity]" value="2" data-quantity-fallback="true">
        <button type="submit">Add to cart</button>
    </form>
`;

const selectorMarkup = '<input type="number" name="lineItems[1][quantity]" value="5" form="product-buy-form-1">';

function createComponent() {
    // The `shopware` test mock does not read `data-component-options`.
    const component = new BuyButton(document.getElementById('product-buy-form-1'), { productId: '1' });
    component.init();

    return component;
}

function fallback() {
    return document.querySelector('[data-quantity-fallback="true"]');
}

function submit() {
    document.getElementById('product-buy-form-1').dispatchEvent(new Event('submit', { cancelable: true }));
}

function listener(eventName) {
    return Shopware.on.mock.calls.find(([name]) => name === eventName)[1];
}

describe('Sw:Product:BuyButton', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        window.PluginManager = { callPluginMethod: vi.fn() };
    });

    afterEach(() => {
        vi.restoreAllMocks();
        document.body.innerHTML = '';
    });

    it('keeps the minimum purchase fallback when no quantity selector is linked', () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();

        expect(fallback().disabled).toBe(false);
        component.destroy();
    });

    it('disables the fallback when a quantity selector before the form is linked to it', () => {
        document.body.innerHTML = selectorMarkup + formMarkup;
        const component = createComponent();

        expect(fallback().disabled).toBe(true);
        component.destroy();
    });

    it('disables the fallback when a quantity selector after the form is linked to it', () => {
        document.body.innerHTML = formMarkup + selectorMarkup;
        const component = createComponent();

        expect(fallback().disabled).toBe(true);
        component.destroy();
    });

    it('opens the off-canvas cart on submit and stops after destroy', () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();
        const form = document.getElementById('product-buy-form-1');

        form.dispatchEvent(new Event('submit', { cancelable: true }));
        expect(window.PluginManager.callPluginMethod).toHaveBeenCalledTimes(1);

        component.destroy();
        form.dispatchEvent(new Event('submit', { cancelable: true }));
        expect(window.PluginManager.callPluginMethod).toHaveBeenCalledTimes(1);
    });

    it('passes the product and its form to the pre-submit interception', () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();

        submit();

        expect(Shopware.emitCancelableInterception).toHaveBeenCalledWith('BuyButton:PreSubmit', expect.objectContaining({
            productId: '1',
            form: document.getElementById('product-buy-form-1'),
            requestUrl: '/checkout/line-item/add',
        }));
        component.destroy();
    });

    it('stops the submit when an interceptor cancels it', () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();
        Shopware.emitInterception.mockImplementationOnce((_eventName, payload) => ({ ...payload, cancel: true }));
        // A listener that throws submits nothing either, so the test also has to see that nothing was thrown.
        const errors = [];
        const onError = (event) => {
            errors.push(event.error);
            event.preventDefault();
        };
        window.addEventListener('error', onError);

        submit();

        window.removeEventListener('error', onError);
        expect(errors).toEqual([]);
        expect(Shopware.emit).not.toHaveBeenCalledWith('BuyButton:Submit', expect.anything());
        expect(window.PluginManager.callPluginMethod).not.toHaveBeenCalled();
        component.destroy();
    });

    it('reports the submit together with the product and its request', () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();
        const formData = new FormData();
        Shopware.serializeForm.mockReturnValueOnce(formData);

        submit();

        expect(Shopware.emit).toHaveBeenCalledWith('BuyButton:Submit', {
            productId: '1',
            form: document.getElementById('product-buy-form-1'),
            requestUrl: '/checkout/line-item/add',
            formData,
        });
        expect(window.PluginManager.callPluginMethod).toHaveBeenCalledWith('OffCanvasCart', 'openOffCanvas', '/checkout/line-item/add', formData);
        component.destroy();
    });

    it('waits for the pre-submit tasks and sends what they changed', async () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();
        const formData = new FormData();
        Shopware.serializeForm.mockReturnValueOnce(formData);
        let finishTask;
        Shopware.emitInterception.mockImplementationOnce((_eventName, payload) => {
            payload.tasks.push(new Promise((resolve) => {
                finishTask = resolve;
            }).then(() => {
                payload.formData.set('configurationId', 'c1');
            }));

            return payload;
        });

        submit();
        // A second click while the tasks run must not add the product twice.
        submit();
        await Promise.resolve();

        expect(window.PluginManager.callPluginMethod).not.toHaveBeenCalled();

        finishTask();

        await vi.waitFor(() => expect(window.PluginManager.callPluginMethod).toHaveBeenCalledOnce());
        expect(formData.get('configurationId')).toBe('c1');
        expect(Shopware.emitInterception).toHaveBeenCalledOnce();
        component.destroy();
    });

    it('does not add the product when a pre-submit task fails', async () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();
        const error = vi.spyOn(console, 'error').mockImplementation(() => {});
        Shopware.emitInterception.mockImplementationOnce((_eventName, payload) => {
            payload.tasks.push(Promise.reject(new Error('configuration invalid')));

            return payload;
        });

        submit();

        await vi.waitFor(() => expect(error).toHaveBeenCalled());
        expect(Shopware.emit).not.toHaveBeenCalledWith('BuyButton:Submit', expect.anything());
        expect(window.PluginManager.callPluginMethod).not.toHaveBeenCalled();

        submit();

        expect(window.PluginManager.callPluginMethod).toHaveBeenCalledOnce();
        component.destroy();
    });

    it('hides and blocks the buy action of its product while it is disabled', () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();
        const form = document.getElementById('product-buy-form-1');

        listener('BuyButton:Disable')({ productId: '1' });
        submit();

        expect(form.classList.contains('d-none')).toBe(true);
        expect(window.PluginManager.callPluginMethod).not.toHaveBeenCalled();

        listener('BuyButton:Enable')({ productId: '1' });
        submit();

        expect(form.classList.contains('d-none')).toBe(false);
        expect(window.PluginManager.callPluginMethod).toHaveBeenCalledTimes(1);
        component.destroy();
    });

    it('ignores disabling another product', () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();

        listener('BuyButton:Disable')({ productId: '2' });
        submit();

        expect(document.getElementById('product-buy-form-1').classList.contains('d-none')).toBe(false);
        expect(window.PluginManager.callPluginMethod).toHaveBeenCalledTimes(1);
        component.destroy();
    });

    it('stops listening to the product events after destroy', () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();
        const onDisable = listener('BuyButton:Disable');
        const onEnable = listener('BuyButton:Enable');

        component.destroy();

        expect(Shopware.off).toHaveBeenCalledWith('BuyButton:Disable', onDisable);
        expect(Shopware.off).toHaveBeenCalledWith('BuyButton:Enable', onEnable);
    });
});
